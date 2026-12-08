<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The agent must never be able to do more than the editor it acts for can do in the Neos UI.
 *
 * The content repository checks a MoveNodeAggregate against the edit right on the moved node only
 * (ContentRepositoryAuthProvider), also for a reorder. The new parent is not checked, although the
 * moved node takes over its subtree tags, and creating a node there needs the edit right on it.
 * moveNode needs the edit right on both, and refuses before anything is written. A page the editor
 * may not read (ReadNodePrivilege) is not found at all, like in the Neos UI.
 *
 * Sites are no boundary: where the editor has the rights, a node may be moved into another site.
 * createVariant is covered by NodePatchServiceCreateVariantAuthorizationTest.
 *
 * Nobody but the unrestricted testing editor may edit nodes tagged `locked` or read nodes tagged
 * `secret` (Configuration/Testing/Policy.yaml). The site `example` has the pages `rights-open`,
 * `rights-locked` (tagged `locked`), each with two texts in `main`, and `rights-secret` (tagged
 * `secret`) with one; the site `other` has the page `rights-other-site`.
 */
class NodePatchServiceEditorRightsTest extends FunctionalTestCase
{
    private const RESTRICTED_EDITOR = 'Neos.Neos:Editor';
    private const UNRESTRICTED_EDITOR = 'NEOSidekick.AiAssistant:TestingUnrestrictedEditor';
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';
    private const CONTAINER_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Container';

    protected array $siteHosts = ['example.com', 'other.com'];

    /**
     * Off while the base class builds the content, which an unauthenticated test may not write; on for the tests.
     */
    protected $testableSecurityEnabled = false;

    private bool $roleAssigned = false;

    /**
     * @var array<string, NodeAggregateId> node aggregate ids by name
     */
    private array $ids = [];

    public function setUp(): void
    {
        $this->testableSecurityEnabled = false;
        parent::setUp();
        $this->assignCollaboratorRoleToEditors();
        $this->roleAssigned = true;
        $this->testableSecurityEnabled = true;
        $this->setupSecurity();
    }

    public function tearDown(): void
    {
        if ($this->roleAssigned) {
            $this->unassignCollaboratorRoleFromEditors();
        }
        parent::tearDown();
    }

    protected function setUpContentInLive(): void
    {
        $exampleSiteId = $this->getNodeByPath('/sites/example')->aggregateId;
        $this->ids['example'] = $exampleSiteId;
        foreach (['rights-open' => 2, 'rights-locked' => 2, 'rights-secret' => 1] as $pageName => $textCount) {
            $this->createPage($exampleSiteId, $pageName);
            for ($i = 1; $i <= $textCount; $i++) {
                // Node names are unique across the pages, so a text can be moved into any of them
                $this->createText($pageName, $pageName . '-text-' . $i);
                $this->ids[$pageName . '/text-' . $i] = $this->ids[$pageName . '-text-' . $i];
            }
        }
        $this->createPage($this->getNodeByPath('/sites/other')->aggregateId, 'rights-other-site');

        $this->tag('rights-locked', 'locked');
        $this->tag('rights-secret', 'secret');
    }

    #[Test]
    public function theContentRepositoryRefusesToReorderANodeTheEditorMayNotEdit(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);
        $this->expectException(AccessDenied::class);

        $this->contentRepository->handle(MoveNodeAggregate::create(
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->dimensionSpacePoint(),
            $this->ids['rights-locked/text-2'],
            RelationDistributionStrategy::STRATEGY_SCATTER,
            null,
            null,
            $this->ids['rights-locked/text-1']
        ));
    }

    #[Test]
    public function theContentRepositoryLetsTheEditorMoveANodeIntoAParentHeMayNotEdit(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $this->contentRepository->handle(MoveNodeAggregate::create(
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->dimensionSpacePoint(),
            $this->ids['rights-open/text-1'],
            RelationDistributionStrategy::STRATEGY_SCATTER,
            $this->ids['rights-locked/main']
        ));

        $this->assertParent('rights-locked/main', 'rights-open/text-1');
        $this->assertFalse(
            $this->objectManager->get(ContentRepositoryAuthorizationService::class)
                ->getNodePermissions($this->getNode('rights-open/text-1'), $this->securityContext->getRoles())->edit,
            'The editor cannot edit the moved node anymore'
        );
    }

    #[Test]
    public function aNodeTheEditorMayNotEditIsNotMoved(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-locked/text-1', 'rights-open/main');

        $this->assertRefused($result, 'moveNode', 'may not edit node "' . $this->ids['rights-locked/text-1']->value . '"');
        $this->assertParent('rights-locked/main', 'rights-locked/text-1');
    }

    /**
     * A node the editor may not edit lies inside a parent the editor may not edit, so this is also the
     * case of a reorder in such a parent.
     */
    #[Test]
    public function aNodeTheEditorMayNotEditIsNotReordered(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-locked/text-2', 'rights-locked/text-1', 'before');

        $this->assertRefused($result, 'moveNode', 'may not edit node "' . $this->ids['rights-locked/text-2']->value . '"');
        $this->assertSame(
            [$this->ids['rights-locked/text-1']->value, $this->ids['rights-locked/text-2']->value],
            $this->getChildIds('rights-locked/main')
        );
    }

    #[Test]
    public function aPageTheEditorMayNotEditIsNotMoved(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-locked', 'rights-open');

        $this->assertRefused($result, 'moveNode', 'may not edit node "' . $this->ids['rights-locked']->value . '"');
        $this->assertParent('example', 'rights-locked');
    }

    #[Test]
    public function aNodeIsNotMovedIntoAParentTheEditorMayNotEdit(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-open/text-1', 'rights-locked/main');

        $this->assertRefused($result, 'moveNode', 'may not edit node "' . $this->ids['rights-locked/main']->value . '"');
        $this->assertParent('rights-open/main', 'rights-open/text-1');
    }

    #[Test]
    public function aNodeIsNotMovedNextToANodeInAParentTheEditorMayNotEdit(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-open/text-1', 'rights-locked/text-1', 'after');

        $this->assertRefused($result, 'moveNode', 'may not edit node "' . $this->ids['rights-locked/main']->value . '"');
        $this->assertParent('rights-open/main', 'rights-open/text-1');
    }

    #[Test]
    public function aNodeIsNotMovedOutOfAPageHiddenFromTheEditor(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-secret/text-1', 'rights-open/main');

        $this->assertRefused($result, 'moveNode', 'does not exist');
        $this->assertParent('rights-secret/main', 'rights-secret/text-1');
    }

    #[Test]
    public function aNodeIsNotMovedIntoAPageHiddenFromTheEditor(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-open/text-1', 'rights-secret/main');

        $this->assertRefused($result, 'moveNode', 'does not exist');
        $this->assertParent('rights-open/main', 'rights-open/text-1');
    }

    #[Test]
    public function aRefusedMoveRefusesTheWholeBatchBeforeAnythingIsWritten(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->ids['rights-open/text-1']->value, 'properties' => ['text' => 'changed']],
            $this->movePatch('rights-open/text-2', 'rights-locked/main'),
        ]);

        $this->assertRefused($result, 'moveNode', 'may not edit');
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertSame('rights-open-text-1', $this->getNode('rights-open/text-1')->getProperty('text'));
    }

    /**
     * The content repository checks the moved node only, which the batch has just created where the
     * editor may edit it.
     */
    #[Test]
    public function aNodeTheBatchCreatesIsNotMovedIntoAParentTheEditorMayNotEdit(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->applyPatches([
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->ids['rights-open/main']->value, 'position' => 'into', 'nodeType' => self::TEXT_NODE_TYPE, 'properties' => ['text' => 'new'], 'ref' => 'text'],
            ['operation' => 'moveNode', 'nodeId' => '$text', 'targetNodeId' => $this->ids['rights-locked/main']->value, 'position' => 'into'],
        ]);

        $this->assertRefused($result, 'moveNode', 'may not edit node "' . $this->ids['rights-locked/main']->value . '"');
        $this->assertCount(2, $this->getChildIds('rights-open/main'), 'The text of the refused batch was not created');
        $this->assertCount(2, $this->getChildIds('rights-locked/main'));
    }

    #[Test]
    public function aNodeTheEditorMayNotEditIsNotMovedIntoAParentTheBatchCreates(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->applyPatches([
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->ids['rights-open/main']->value, 'position' => 'into', 'nodeType' => self::CONTAINER_NODE_TYPE, 'properties' => [], 'ref' => 'box'],
            ['operation' => 'moveNode', 'nodeId' => $this->ids['rights-locked/text-1']->value, 'targetNodeId' => '$box', 'position' => 'into'],
        ]);

        $this->assertRefused($result, 'moveNode', 'may not edit node "' . $this->ids['rights-locked/text-1']->value . '"');
        $this->assertCount(2, $this->getChildIds('rights-open/main'), 'The container of the refused batch was not created');
        $this->assertParent('rights-locked/main', 'rights-locked/text-1');
    }

    #[Test]
    public function aNodeIsMovedIntoAnotherSiteWhereTheEditorHasTheRights(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-open/text-1', 'rights-other-site/main');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertParent('rights-other-site/main', 'rights-open/text-1');
    }

    #[Test]
    public function anEditorWithTheRightsMovesNodesOutOfAndIntoTheProtectedPages(): void
    {
        $this->authenticateRoles([self::UNRESTRICTED_EDITOR]);

        $result = $this->applyPatches([
            $this->movePatch('rights-locked/text-1', 'rights-open/main'),
            $this->movePatch('rights-secret/text-1', 'rights-locked/main'),
            $this->movePatch('rights-open/text-1', 'rights-secret/main'),
            $this->movePatch('rights-locked/text-2', 'rights-secret/text-1', 'before'),
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertParent('rights-open/main', 'rights-locked/text-1');
        $this->assertParent('rights-locked/main', 'rights-secret/text-1');
        $this->assertParent('rights-secret/main', 'rights-open/text-1');
        $this->assertSame(
            [$this->ids['rights-locked/text-2']->value, $this->ids['rights-secret/text-1']->value],
            $this->getChildIds('rights-locked/main')
        );
    }

    private function move(string $nodeName, string $targetNodeName, string $position = 'into'): PatchResult
    {
        return $this->applyPatches([$this->movePatch($nodeName, $targetNodeName, $position)]);
    }

    /**
     * @return array<string, string>
     */
    private function movePatch(string $nodeName, string $targetNodeName, string $position = 'into'): array
    {
        return [
            'operation' => 'moveNode',
            'nodeId' => $this->ids[$nodeName]->value,
            'targetNodeId' => $this->ids[$targetNodeName]->value,
            'position' => $position,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     */
    private function applyPatches(array $patches): PatchResult
    {
        $language = $this->primaryLanguage();

        return $this->objectManager->get(NodePatchService::class)->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            $language === null ? [] : [$this->languageDimensionId()->value => [$language]]
        );
    }

    /**
     * A refusal names the missing right and is given in the validation pre-pass, so nothing of the batch is written.
     */
    private function assertRefused(PatchResult $result, string $operation, string $messagePart): void
    {
        $this->assertFalse($result->isSuccess(), 'Batch should be refused: ' . json_encode($result));
        $this->assertSame($operation, $result->getError()->getOperation());
        $this->assertStringContainsString($messagePart, $result->getError()->getMessage());
        $this->assertFalse($result->isRollbackPerformed());
    }

    private function assertParent(string $expectedParentName, string $nodeName): void
    {
        $this->assertTrue(
            $this->workspaceSubgraph()->findParentNode($this->ids[$nodeName])?->aggregateId->equals($this->ids[$expectedParentName]),
            sprintf('%s should lie in %s', $nodeName, $expectedParentName)
        );
    }

    /**
     * @return array<int, string>
     */
    private function getChildIds(string $nodeName): array
    {
        return array_map(
            static fn (Node $node): string => $node->aggregateId->value,
            iterator_to_array($this->workspaceSubgraph()->findChildNodes($this->ids[$nodeName], FindChildNodesFilter::create()))
        );
    }

    private function getNode(string $nodeName): Node
    {
        return $this->workspaceSubgraph()->findNodeById($this->ids[$nodeName]);
    }

    /**
     * The user workspace as stored, independent of what the authenticated test role may read.
     */
    private function workspaceSubgraph(): ContentSubgraphInterface
    {
        $subgraph = null;
        $this->securityContext->withoutAuthorizationChecks(function () use (&$subgraph): void {
            $subgraph = $this->subgraph($this->currentUserWorkspace);
        });

        return $subgraph;
    }

    private function createPage(NodeAggregateId $parentId, string $name): void
    {
        $this->ids[$name] = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $this->ids[$name],
            NodeTypeName::fromString(self::PAGE_NODE_TYPE),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint()),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray(['title' => $name, 'uriPathSegment' => $name])
        )->withNodeName(NodeName::fromString($name)));
        $this->ids[$name . '/main'] = $this->subgraph()->findNodeByPath(NodeName::fromString('main'), $this->ids[$name])->aggregateId;
    }

    private function createText(string $pageName, string $name): void
    {
        $this->ids[$name] = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $this->ids[$name],
            NodeTypeName::fromString(self::TEXT_NODE_TYPE),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint()),
            $this->ids[$pageName . '/main'],
            initialPropertyValues: PropertyValuesToWrite::fromArray(['text' => $name])
        )->withNodeName(NodeName::fromString($name)));
    }

    private function tag(string $nodeName, string $tag): void
    {
        $this->contentRepository->handle(TagSubtree::create(
            WorkspaceName::forLive(),
            $this->ids[$nodeName],
            $this->dimensionSpacePoint(),
            NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
            SubtreeTag::fromString($tag)
        ));
    }
}
