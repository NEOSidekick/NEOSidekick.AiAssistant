<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Some nodes are fixed in the Neos UI: it offers neither "delete", "cut" nor "hide" for a site node
 * and for a node created automatically with its parent (`childNodes:` of the parent's node type), and
 * it offers no position next to a site node. The content repository refuses to move or remove an
 * auto-created node and to hide one, but lets a site node be moved, deleted and hidden, and lets a node
 * of a site type be created next to a site node, where it belongs to no site.
 *
 * The site `example` has the page `fixed` with the auto-created nodes `main` and `intro` and one text
 * in `main`; the site `other` has the page `other-page`. The site node `no-hidden-option` has no
 * "hidden" option in the inspector.
 */
class NodePatchServiceFixedNodesTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const PAGE_WITH_INTRO_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:PageWithIntro';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';
    private const SITE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:HomePage';

    protected array $siteHosts = ['example.com', 'other.com'];

    /**
     * @var array<string, NodeAggregateId> node aggregate ids by name
     */
    private array $ids = [];

    protected function setUpContentInLive(): void
    {
        $this->ids['sites'] = $this->sitesNodeAggregateId;
        $this->ids['site'] = $this->getNodeByPath('/sites/example')->aggregateId;
        $this->ids['other-site'] = $this->getNodeByPath('/sites/other')->aggregateId;

        $this->ids['page'] = $this->createNode($this->ids['site'], 'fixed', self::PAGE_WITH_INTRO_NODE_TYPE, ['title' => 'Fixed', 'uriPathSegment' => 'fixed']);
        $this->ids['main'] = $this->subgraph()->findNodeByPath(NodeName::fromString('main'), $this->ids['page'])->aggregateId;
        $this->ids['intro'] = $this->subgraph()->findNodeByPath(NodeName::fromString('intro'), $this->ids['page'])->aggregateId;
        $this->ids['text'] = $this->createNode($this->ids['main'], 'fixed-text', self::TEXT_NODE_TYPE, ['text' => 'text']);
        $this->ids['other-page'] = $this->createNode($this->ids['other-site'], 'other-page', self::PAGE_NODE_TYPE, ['title' => 'Other page', 'uriPathSegment' => 'other-page']);
        $this->ids['no-hidden-option'] = $this->createNode($this->ids['sites'], 'no-hidden-option', 'NEOSidekick.AiAssistant.Testing:HomePageWithoutHiddenOption', ['title' => 'No hidden option']);
    }

    #[Test]
    public function aSiteNodeIsNotDeleted(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['site']->value]]);

        $this->assertRefused($result, 'deleteNode', 'is a site node');
        $this->assertNotNull($this->getNode('site'));
        $this->assertNotNull($this->getNode('page'), 'The pages of the site are still there');
    }

    #[Test]
    public function aSiteNodeIsNotMoved(): void
    {
        $result = $this->applyPatches([$this->movePatch('site', 'other-site', 'after')]);

        $this->assertRefused($result, 'moveNode', 'is a site node');
        $this->assertSame(['site', 'other-site', 'no-hidden-option'], $this->childNamesOfSites());
    }

    #[Test]
    public function anAutoCreatedNodeIsNotDeleted(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['intro']->value]]);

        $this->assertRefused($result, 'deleteNode', 'is an auto-created child node');
        $this->assertNotNull($this->getNode('intro'));
    }

    #[Test]
    public function anAutoCreatedCollectionIsNotDeleted(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['main']->value]]);

        $this->assertRefused($result, 'deleteNode', 'is an auto-created child node');
        $this->assertNotNull($this->getNode('text'), 'The content of the collection is still there');
    }

    #[Test]
    public function anAutoCreatedNodeIsNotMoved(): void
    {
        $result = $this->applyPatches([$this->movePatch('intro', 'main', 'into')]);

        $this->assertRefused($result, 'moveNode', 'is an auto-created child node');
        $this->assertTrue($this->subgraph($this->currentUserWorkspace)->findParentNode($this->ids['intro'])->aggregateId->equals($this->ids['page']));
    }

    /**
     * The page is created in the same batch, so its `intro` is only known as `$page/intro`.
     */
    #[Test]
    public function anAutoCreatedNodeOfAPageCreatedInTheSameBatchIsNotDeleted(): void
    {
        $result = $this->applyPatches([
            $this->createPagePatch($this->ids['site'], 'into', self::PAGE_WITH_INTRO_NODE_TYPE, 'page'),
            ['operation' => 'deleteNode', 'nodeId' => '$page/intro'],
        ]);

        $this->assertRefused($result, 'deleteNode', 'is an auto-created child node');
        $this->assertCount(1, $this->childPagesOf('site'), 'The page of the refused batch was not created');
    }

    /**
     * A node next to a site node would lie outside of every site. The node type of the sites root allows
     * only site node types, so this is a node of such a type: a site node without a site.
     */
    #[Test]
    public function nothingIsCreatedNextToASiteNode(): void
    {
        $result = $this->applyPatches([$this->createPagePatch($this->ids['site'], 'after', self::SITE_NODE_TYPE)]);

        $this->assertRefused($result, 'createNode', 'outside of every site');
        $this->assertSame(['site', 'other-site', 'no-hidden-option'], $this->childNamesOfSites());
    }

    #[Test]
    public function nothingIsMovedNextToASiteNode(): void
    {
        $result = $this->applyPatches([$this->movePatch('page', 'other-site', 'before')]);

        $this->assertRefused($result, 'moveNode', 'outside of every site');
        $this->assertTrue($this->subgraph($this->currentUserWorkspace)->findParentNode($this->ids['page'])->aggregateId->equals($this->ids['site']));
    }

    #[Test]
    public function anAutoCreatedCollectionIsNotHidden(): void
    {
        $result = $this->applyPatches([$this->hidePatch($this->ids['main']->value, true)]);

        $this->assertRefused($result, 'updateNode', 'cannot be hidden');
        $this->assertFalse($this->isHidden('main'));
    }

    #[Test]
    public function anAutoCreatedCollectionOfAPageCreatedInTheSameBatchIsNotHidden(): void
    {
        $result = $this->applyPatches([
            $this->createPagePatch($this->ids['site'], 'into', self::PAGE_NODE_TYPE, 'page'),
            $this->hidePatch('$page/main', true),
        ]);

        $this->assertRefused($result, 'updateNode', 'cannot be hidden');
    }

    /**
     * The Neos UI disables its "hide" button for a site node. What is left is the checkbox in the
     * inspector, which this site node type does not have.
     */
    #[Test]
    public function aSiteNodeWithoutTheHiddenOptionInTheInspectorIsNotHidden(): void
    {
        $result = $this->applyPatches([$this->hidePatch($this->ids['no-hidden-option']->value, true)]);

        $this->assertRefused($result, 'updateNode', 'cannot be hidden');
        $this->assertFalse($this->isHidden('no-hidden-option'));
    }

    #[Test]
    public function theNodeAboveTheSiteNodesIsNotHidden(): void
    {
        $result = $this->applyPatches([$this->hidePatch($this->ids['sites']->value, true)]);

        $this->assertRefused($result, 'updateNode', 'cannot be hidden');
        $this->assertFalse($this->isHidden('sites'));
    }

    /**
     * A site node of a type with the checkbox in the inspector can be hidden. Showing a node again is
     * never refused.
     */
    #[Test]
    public function aSiteNodeWithTheHiddenOptionIsHiddenAndOneWithoutItIsShownAgain(): void
    {
        $this->disableNode($this->getNode('no-hidden-option'), $this->currentUserWorkspace);

        $result = $this->applyPatches([
            $this->hidePatch($this->ids['site']->value, true),
            $this->hidePatch($this->ids['no-hidden-option']->value, false),
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertTrue($this->isHidden('site'));
        $this->assertFalse($this->isHidden('no-hidden-option'));
    }

    /**
     * The rules fix the nodes themselves, not what the editor does with their content or around them.
     */
    #[Test]
    public function contentOfAnAutoCreatedCollectionIsDeletedAndAPageIsMovedIntoAnotherSiteNode(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->ids['text']->value],
            $this->createPagePatch($this->ids['intro'], 'after', self::PAGE_NODE_TYPE),
            $this->movePatch('page', 'other-site', 'into'),
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertNull($this->getNode('text'));
        $this->assertTrue($this->subgraph($this->currentUserWorkspace)->findParentNode($this->ids['page'])->aggregateId->equals($this->ids['other-site']));
        $this->assertCount(1, $this->childPagesOf('page'));
    }

    /**
     * @return array<string, string>
     */
    private function movePatch(string $nodeName, string $targetNodeName, string $position): array
    {
        return [
            'operation' => 'moveNode',
            'nodeId' => $this->ids[$nodeName]->value,
            'targetNodeId' => $this->ids[$targetNodeName]->value,
            'position' => $position,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createPagePatch(NodeAggregateId $anchor, string $position, string $nodeType, ?string $ref = null): array
    {
        return [
            'operation' => 'createNode',
            'positionRelativeToNodeId' => $anchor->value,
            'position' => $position,
            'nodeType' => $nodeType,
            'properties' => ['title' => 'New page'],
            ...($ref === null ? [] : ['ref' => $ref]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function hidePatch(string $anchor, bool $hidden): array
    {
        return ['operation' => 'updateNode', 'nodeId' => $anchor, 'properties' => ['_hidden' => $hidden]];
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
     * These rules are judged before the batch is executed, so a refusal writes nothing.
     */
    private function assertRefused(PatchResult $result, string $operation, string $messagePart): void
    {
        $this->assertFalse($result->isSuccess(), 'Batch should be refused: ' . json_encode($result));
        $this->assertSame($operation, $result->getError()->getOperation());
        $this->assertStringContainsString($messagePart, $result->getError()->getMessage());
        $this->assertFalse($result->isRollbackPerformed());
    }

    private function getNode(string $nodeName): ?Node
    {
        return $this->subgraph($this->currentUserWorkspace)->findNodeById($this->ids[$nodeName]);
    }

    private function isHidden(string $nodeName): bool
    {
        return $this->getNode($nodeName)->tags->withoutInherited()->contain(NeosSubtreeTag::disabled());
    }

    /**
     * @return array<int, string>
     */
    private function childNamesOfSites(): array
    {
        $namesById = array_flip(array_map(static fn (NodeAggregateId $id): string => $id->value, $this->ids));

        return array_map(
            static fn (Node $node): string => $namesById[$node->aggregateId->value] ?? $node->aggregateId->value,
            iterator_to_array($this->subgraph($this->currentUserWorkspace)->findChildNodes($this->ids['sites'], FindChildNodesFilter::create()))
        );
    }

    /**
     * @return array<int, Node>
     */
    private function childPagesOf(string $nodeName): array
    {
        return iterator_to_array($this->subgraph($this->currentUserWorkspace)->findChildNodes(
            $this->ids[$nodeName],
            FindChildNodesFilter::create(nodeTypes: 'Neos.Neos:Document')
        ));
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createNode(NodeAggregateId $parentId, string $name, string $nodeType, array $properties): NodeAggregateId
    {
        $nodeId = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $nodeId,
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint()),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray($properties)
        )->withNodeName(NodeName::fromString($name)));

        return $nodeId;
    }
}
