<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * apply-patches only writes select-box values the Neos inspector offers the editor (ADR 0004).
 * The content repository itself stores any value, so the plugin checks them before the batch runs.
 *
 * The node type `NEOSidekick.AiAssistant.Testing:SelectBoxes` has static, data-source and editor-only
 * select boxes; the data source is `CategoriesTestDataSource`.
 */
class NodePatchServiceSelectBoxTest extends FunctionalTestCase
{
    private const NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:SelectBoxes';

    protected array $siteHosts = ['example.com'];

    /**
     * Off while the base class builds the content, which an unauthenticated test may not write; on for
     * the tests, because data sources need the editor's privilege `Neos.Neos:Backend.DataSource`.
     */
    protected $testableSecurityEnabled = false;

    private bool $roleAssigned = false;

    private NodeAggregateId $nodeId;

    private NodeAggregateId $collectionId;

    public function setUp(): void
    {
        $this->testableSecurityEnabled = false;
        parent::setUp();
        $this->assignCollaboratorRoleToEditors();
        $this->roleAssigned = true;
        $this->testableSecurityEnabled = true;
        $this->setupSecurity();
        $this->authenticateRoles(['Neos.Neos:Editor']);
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
        $page = $this->createPageWithImageNodes($this->getNodeByPath('/sites/example'), 'select-page', 'Select page', []);
        $this->collectionId = $this->subgraph()->findNodeByPath(NodeName::fromString('main'), $page->aggregateId)->aggregateId;
        $this->nodeId = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $this->nodeId,
            NodeTypeName::fromString(self::NODE_TYPE),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint()),
            $this->collectionId,
            initialPropertyValues: PropertyValuesToWrite::fromArray(['layout' => 'removed-option', 'ratio' => 3.0])
        )->withNodeName(NodeName::fromString('teaser')));
    }

    #[Test]
    public function offeredValuesAreWritten(): void
    {
        $result = $this->applyPatches([$this->update(['layout' => 'wide', 'columns' => 3, 'ratio' => 2, 'category' => 'cat-teaser'])]);

        self::assertTrue($result->isSuccess(), json_encode($result));
        $node = $this->getNode();
        self::assertSame('wide', $node->getProperty('layout'));
        self::assertSame(3, $node->getProperty('columns'));
        // JSON sends 2.0 as 2; the content repository stores it as JSON without the fraction and reads it back as int
        self::assertContains($node->getProperty('ratio'), [2, 2.0]);
        self::assertSame('cat-teaser', $node->getProperty('category'));
    }

    #[Test]
    public function anEmptyStringClearsANumericSelectBoxThatAllowsIt(): void
    {
        $this->applyPatches([$this->update(['columns' => 3])]);

        $result = $this->applyPatches([$this->update(['columns' => ''])]);

        self::assertTrue($result->isSuccess(), json_encode($result));
        self::assertNull($this->getNode()->getProperty('columns'));
    }

    #[Test]
    public function aLabelIsRefusedWithTheAllowedValues(): void
    {
        $result = $this->applyPatches([$this->update(['layout' => 'Wide'])]);

        self::assertFalse($result->isSuccess());
        self::assertSame('SELECT_VALUE_NOT_ALLOWED', $result->getError()->getCode());
        self::assertStringContainsString('"wide", "narrow"', $result->getError()->getMessage());
        self::assertSame('SELECT_VALUE_NOT_ALLOWED', json_decode(json_encode($result, JSON_THROW_ON_ERROR), true)['error']['code'] ?? null);
        self::assertSame('removed-option', $this->getNode()->getProperty('layout'));
    }

    #[Test]
    public function theCurrentValueDoesNotBlockOtherChanges(): void
    {
        $result = $this->applyPatches([$this->update(['layout' => 'removed-option', 'ratio' => 3, 'title' => 'New title'])]);

        self::assertTrue($result->isSuccess(), json_encode($result));
        self::assertSame('New title', $this->getNode()->getProperty('title'));
    }

    #[Test]
    public function aDataSourceValueOfAnotherNodeIsRefused(): void
    {
        $result = $this->applyPatches([$this->update(['category' => 'cat-other'])]);

        self::assertFalse($result->isSuccess());
        self::assertSame('SELECT_VALUE_NOT_ALLOWED', $result->getError()->getCode());
    }

    #[Test]
    public function editorOnlySelectBoxesAreRefused(): void
    {
        $result = $this->applyPatches([$this->update(['feed' => 'anything'])]);

        self::assertFalse($result->isSuccess());
        self::assertSame('SELECT_EDITOR_ONLY', $result->getError()->getCode());
    }

    #[Test]
    public function aNewNodeIsCheckedWithItsParentAndMayKeepItsDefault(): void
    {
        $result = $this->applyPatches([[
            'operation' => 'createNode',
            'positionRelativeToNodeId' => $this->collectionId->value,
            'position' => 'into',
            'nodeType' => self::NODE_TYPE,
            'properties' => ['layout' => 'legacy', 'category' => 'cat-main'],
        ]]);
        self::assertTrue($result->isSuccess(), json_encode($result));

        $result = $this->applyPatches([[
            'operation' => 'createNode',
            'positionRelativeToNodeId' => $this->collectionId->value,
            'position' => 'into',
            'nodeType' => self::NODE_TYPE,
            'properties' => ['category' => 'cat-teaser'],
        ]]);
        self::assertFalse($result->isSuccess());
        self::assertSame('SELECT_VALUE_NOT_ALLOWED', $result->getError()->getCode());
    }

    #[Test]
    public function aNodeCreatedInTheBatchIsCheckedWithItsNearestStoredAncestor(): void
    {
        $result = $this->applyPatches([
            [
                'operation' => 'createNode',
                'ref' => 'first',
                'positionRelativeToNodeId' => $this->collectionId->value,
                'position' => 'into',
                'nodeType' => self::NODE_TYPE,
            ],
            ['operation' => 'updateNode', 'nodeId' => '$first', 'properties' => ['category' => 'cat-main']],
        ]);

        self::assertTrue($result->isSuccess(), json_encode($result));
    }

    /**
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private function update(array $properties): array
    {
        return ['operation' => 'updateNode', 'nodeId' => $this->nodeId->value, 'properties' => $properties];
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

    private function getNode(): Node
    {
        $node = $this->subgraph($this->currentUserWorkspace)->findNodeById($this->nodeId);
        self::assertInstanceOf(Node::class, $node);

        return $node;
    }
}
