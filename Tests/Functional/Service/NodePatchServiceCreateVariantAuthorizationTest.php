<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Neos\Domain\Model\WorkspaceRole;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignment;
use Neos\Neos\Domain\Model\WorkspaceRoleSubject;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A new variant needs the edit right on the variant. When it handles CreateNodeVariant, the content
 * repository only checks the edit right on the node in the dimension it is varied from; the variant
 * takes over the subtree tags of its parent in the target dimension. createVariant checks both
 * before anything is written.
 *
 * Nobody may edit nodes tagged `locked` (Configuration/Testing/Policy.yaml). Both languages are
 * independent of each other:
 *
 * - `section` exists in both languages and is locked in the target language only; `page` below it
 *   exists in the source language only.
 * - `locked-page` exists in the source language only and is locked there.
 * - `free-page` exists in the source language only.
 */
class NodePatchServiceCreateVariantAuthorizationTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';

    protected array $siteHosts = ['example.com'];

    /**
     * Off while the base class builds the content, which an unauthenticated test may not write; on for the tests.
     */
    protected $testableSecurityEnabled = false;

    private bool $roleAssigned = false;

    private string $sourceLanguage;
    private string $targetLanguage;

    /**
     * @var array<string, NodeAggregateId> node aggregate ids by node name
     */
    private array $ids = [];

    public function setUp(): void
    {
        $this->testableSecurityEnabled = false;
        parent::setUp();
        $this->createWorkspaceRoleTables();
        $this->objectManager->get(WorkspaceService::class)->assignWorkspaceRole(
            $this->contentRepository->id,
            WorkspaceName::fromString($this->currentUserWorkspace),
            WorkspaceRoleAssignment::createForGroup('Neos.Neos:Editor', WorkspaceRole::COLLABORATOR)
        );
        $this->roleAssigned = true;
        $this->testableSecurityEnabled = true;
        $this->setupSecurity();
        $this->authenticateRoles(['Neos.Neos:Editor']);
    }

    public function tearDown(): void
    {
        if ($this->roleAssigned) {
            $this->securityContext->withoutAuthorizationChecks(function (): void {
                $this->objectManager->get(WorkspaceService::class)->unassignWorkspaceRole(
                    $this->contentRepository->id,
                    WorkspaceName::fromString($this->currentUserWorkspace),
                    WorkspaceRoleSubject::createForGroup('Neos.Neos:Editor')
                );
            });
        }
        parent::tearDown();
    }

    protected function setUpContentInLive(): void
    {
        $this->sourceLanguage = $this->primaryLanguage() ?? '';
        $this->targetLanguage = $this->secondaryLanguage();

        $site = $this->getNodeByPath('/sites/example');
        $this->createLanguageVariant($site, $this->targetLanguage);

        $this->ids['section'] = $this->createPage($site->aggregateId, 'section');
        $this->createLanguageVariant($this->subgraph('live', $this->sourceLanguage)->findNodeById($this->ids['section']), $this->targetLanguage);
        $this->lock('section', $this->targetLanguage);
        $this->ids['page'] = $this->createPage($this->ids['section'], 'page');
        $this->ids['locked-page'] = $this->createPage($site->aggregateId, 'locked-page');
        $this->lock('locked-page', $this->sourceLanguage);
        $this->ids['free-page'] = $this->createPage($site->aggregateId, 'free-page');
    }

    #[Test]
    public function theContentRepositoryLetsTheEditorCreateAVariantHeCouldNotEdit(): void
    {
        $this->contentRepository->handle(CreateNodeVariant::create(
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->ids['page'],
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint($this->sourceLanguage)),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint($this->targetLanguage))
        ));

        $variant = $this->subgraph($this->currentUserWorkspace, $this->targetLanguage)->findNodeById($this->ids['page']);
        $this->assertNotNull($variant);
        $this->assertTrue($variant->tags->contain(SubtreeTag::fromString('locked')), 'The variant inherits the tag of its parent');
        $this->assertFalse(
            $this->objectManager->get(ContentRepositoryAuthorizationService::class)->getNodePermissions($variant, $this->securityContext->getRoles())->edit,
            'The editor cannot edit the variant'
        );
    }

    #[Test]
    public function aVariantTheEditorCouldNotEditIsRefusedBeforeAnythingIsWritten(): void
    {
        $result = $this->createVariant('page');

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertStringContainsString('The editor could not edit the variant of node "' . $this->ids['page']->value . '"', $result->getError()->getMessage());
        $this->assertNull($this->subgraph($this->currentUserWorkspace, $this->targetLanguage)->findNodeById($this->ids['page']));
    }

    #[Test]
    public function theContentRepositoryRefusesAVariantOfANodeTheEditorMayNotEdit(): void
    {
        $this->expectException(AccessDenied::class);

        $this->contentRepository->handle(CreateNodeVariant::create(
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->ids['locked-page'],
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint($this->sourceLanguage)),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint($this->targetLanguage))
        ));
    }

    #[Test]
    public function aVariantOfANodeTheEditorMayNotEditIsRefused(): void
    {
        $result = $this->createVariant('locked-page');

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertStringContainsString('The editor may not edit node "' . $this->ids['locked-page']->value . '"', $result->getError()->getMessage());
        $this->assertNull($this->subgraph($this->currentUserWorkspace, $this->targetLanguage)->findNodeById($this->ids['locked-page']));
    }

    #[Test]
    public function theEditorCreatesAVariantHeCanEdit(): void
    {
        $result = $this->createVariant('free-page');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertNotNull($this->subgraph($this->currentUserWorkspace, $this->targetLanguage)->findNodeById($this->ids['free-page']));
    }

    private function createVariant(string $nodeName): PatchResult
    {
        $dimensionName = $this->languageDimensionId()->value;

        return $this->objectManager->get(NodePatchService::class)->applyPatches(
            [['operation' => 'createVariant', 'nodeId' => $this->ids[$nodeName]->value, 'copyContent' => true]],
            $this->currentUserWorkspace,
            [$dimensionName => [$this->targetLanguage]],
            false,
            [$dimensionName => [$this->sourceLanguage]]
        );
    }

    private function createPage(NodeAggregateId $parentId, string $name): NodeAggregateId
    {
        $nodeId = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $nodeId,
            NodeTypeName::fromString(self::PAGE_NODE_TYPE),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint($this->sourceLanguage)),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray(['title' => $name, 'uriPathSegment' => $name])
        ));

        return $nodeId;
    }

    /**
     * The workspace roles are stored in tables that Neos creates by Doctrine migrations, which the testable
     * persistence does not run; the definitions are those of the migrations Version20240425223900 and
     * Version20241212000000 of Neos.Neos.
     */
    private function createWorkspaceRoleTables(): void
    {
        $connection = $this->objectManager->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS neos_neos_workspace_metadata (content_repository_id VARCHAR(16) NOT NULL, '
            . 'workspace_name VARCHAR(255) NOT NULL, title VARCHAR(255) NOT NULL, description LONGTEXT NOT NULL, '
            . 'classification VARCHAR(255) NOT NULL, owner_user_id VARCHAR(255) DEFAULT NULL, '
            . 'UNIQUE INDEX owner (content_repository_id, owner_user_id), PRIMARY KEY(content_repository_id, workspace_name))'
        );
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS neos_neos_workspace_role (content_repository_id VARCHAR(16) NOT NULL, '
            . 'workspace_name VARCHAR(255) NOT NULL, subject_type VARCHAR(20) NOT NULL, subject VARCHAR(255) NOT NULL, '
            . 'role VARCHAR(20) NOT NULL, PRIMARY KEY(content_repository_id, workspace_name, subject_type, subject))'
        );
    }

    private function lock(string $nodeName, string $language): void
    {
        $this->contentRepository->handle(TagSubtree::create(
            WorkspaceName::forLive(),
            $this->ids[$nodeName],
            $this->dimensionSpacePoint($language),
            NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
            SubtreeTag::fromString('locked')
        ));
    }
}
