<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Service\NodeTreeExtractor;
use NEOSidekick\AiAssistant\Service\NodeVisibility;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Patches applied in a specialization (e.g. de_CH, which falls back to de) must not reach into the
 * generalization: the properties of a fallback node are stored in the generalization, and a page is
 * moved in every dimension. Such a batch is refused, naming every such node at once. Hiding, deleting
 * and moving content stay within the requested dimension and are applied.
 *
 * Content of the page, as seen in the specialization:
 *
 * - `text-fallback`      exists in the generalization only (shown through the fallback)
 * - `text-variant`       has its own variant in the specialization next to the one in the generalization
 * - `text-special-only`  exists in the specialization only
 * - `container-variant`  has its own variant in the specialization; its child `text-inner` exists in
 *                        the generalization only
 *
 * Below the site, next to this page and `other-page`: `page-fallback` exists in the generalization only,
 * `page-variant` has its own variant in the specialization.
 *
 * Uses the distribution's language specialization pair (e.g. Neos.Demo: en_US → en_UK); skips when the
 * hosting distribution configures none.
 */
class NodePatchServiceDimensionFallbackTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';
    private const CONTAINER_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Container';

    protected array $siteHosts = ['example.com'];

    private ?string $generalization = null;
    private ?string $specialization = null;

    /**
     * @var array<string, NodeAggregateId> node aggregate ids by node name
     */
    private array $ids = [];

    protected function setUpContentInLive(): void
    {
        [$this->generalization, $this->specialization] = $this->findSpecializationPair();
        if ($this->generalization === null) {
            $this->markTestSkipped('This test needs a language dimension with a specialization (fallback) pair.');
        }

        $site = $this->getNodeByPath('/sites/example');
        if (!$site->originDimensionSpacePoint->toDimensionSpacePoint()->equals($this->dimensionSpacePoint($this->generalization))) {
            $this->createLanguageVariant($site, $this->generalization);
        }

        $pageId = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, $this->generalization, ['title' => 'Patch', 'uriPathSegment' => 'patch-page']);
        $otherPageId = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, $this->generalization, ['title' => 'Other', 'uriPathSegment' => 'other-page']);
        $this->ids['other-page'] = $otherPageId;
        $this->ids['page-fallback'] = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, $this->generalization, ['title' => 'Fallback', 'uriPathSegment' => 'page-fallback']);
        $this->ids['page-variant'] = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, $this->generalization, ['title' => 'Variant', 'uriPathSegment' => 'page-variant']);
        $generalSubgraph = $this->subgraph('live', $this->generalization);
        $this->createLanguageVariant($generalSubgraph->findNodeById($this->ids['page-variant']), $this->specialization);
        $mainId = $generalSubgraph->findNodeByPath(NodeName::fromString('main'), $pageId)->aggregateId;

        $this->ids += [
            'main' => $mainId,
            'other-main' => $generalSubgraph->findNodeByPath(NodeName::fromString('main'), $otherPageId)->aggregateId,
            'text-fallback' => $this->createNode($mainId, self::TEXT_NODE_TYPE, $this->generalization, ['text' => 'general only']),
            'text-variant' => $this->createNode($mainId, self::TEXT_NODE_TYPE, $this->generalization, ['text' => 'general']),
            'container-variant' => $this->createNode($mainId, self::CONTAINER_NODE_TYPE, $this->generalization),
        ];
        $this->ids['text-inner'] = $this->createNode($this->ids['container-variant'], self::TEXT_NODE_TYPE, $this->generalization, ['text' => 'general inner']);

        $this->createLanguageVariant($generalSubgraph->findNodeById($this->ids['text-variant']), $this->specialization);
        $this->setNodeProperties($this->subgraph('live', $this->specialization)->findNodeById($this->ids['text-variant']), ['text' => 'special']);
        $this->createLanguageVariant($generalSubgraph->findNodeById($this->ids['container-variant']), $this->specialization);
        $this->ids['text-special-only'] = $this->createNode($mainId, self::TEXT_NODE_TYPE, $this->specialization, ['text' => 'special only']);
    }

    #[Test]
    public function fallbackNodesCannotBeUpdatedAndFallbackPagesNotMovedAndAreNamedTogether(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->ids['text-variant']->value, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => $this->ids['text-fallback']->value, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => $this->ids['text-fallback']->value, 'properties' => ['text' => 'changed again']],
            ['operation' => 'moveNode', 'nodeId' => $this->ids['page-fallback']->value, 'targetNodeId' => $this->ids['other-page']->value, 'position' => 'into'],
        ]);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertFalse($result->isRollbackPerformed(), 'Refused before anything is written');
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $fallbackReason = sprintf(
            ' is a dimension fallback shown from %s: updating its properties or moving it here would change it there as well. '
            . 'To give it its own content in %s, the editor must create the variant in the Neos UI first',
            $this->dimensionSpacePoint($this->generalization)->toJson(),
            $this->dimensionSpacePoint($this->specialization)->toJson()
        );
        $this->assertSame(
            'Not applied, because these changes would affect other content dimensions: '
            . '"' . $this->ids['text-fallback']->value . '"' . $fallbackReason . '; '
            . '"' . $this->ids['page-fallback']->value . '"' . $fallbackReason . '. Resend the batch without them.',
            $result->getError()->getMessage()
        );

        $this->assertSame('special', $this->findNode('text-variant', $this->specialization)->getProperty('text'));
        $this->assertSame('general only', $this->findNode('text-fallback', $this->generalization)->getProperty('text'));
    }

    #[Test]
    public function aFallbackNodeIsHiddenAndDeletedInTheRequestedDimensionOnly(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->ids['text-fallback']->value, 'properties' => ['_hidden' => true]],
            ['operation' => 'deleteNode', 'nodeId' => $this->ids['text-inner']->value],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertTrue($this->findNode('text-fallback', $this->specialization)->tags->contain(NeosSubtreeTag::disabled()));
        $this->assertFalse($this->findNode('text-fallback', $this->generalization)->tags->contain(NeosSubtreeTag::disabled()));
        $this->assertNull($this->findNode('text-inner', $this->specialization));
        $this->assertNotNull($this->findNode('text-inner', $this->generalization));
        $this->assertTrue($this->findStoredNode('text-inner', $this->specialization)->tags->withoutInherited()->contain(NeosSubtreeTag::removed()));
        $this->assertFalse($this->findStoredNode('text-inner', $this->generalization)->tags->contain(NeosSubtreeTag::removed()));

        $this->publishUserWorkspaceToLive();
        $this->assertNull($this->findNode('text-inner', $this->specialization, 'live'));
        $this->assertSame('general inner', $this->findNode('text-inner', $this->generalization, 'live')->getProperty('text'));
    }

    /**
     * Unlike on Neos 8, the removed variant takes the node out of the specialization for good: the
     * content of the generalization does not show again after publishing.
     */
    #[Test]
    public function aDeletedVariantDoesNotLetTheGeneralizationShowAgainOncePublished(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->ids['text-variant']->value],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertNull($this->findNode('text-variant', $this->specialization));

        $this->publishUserWorkspaceToLive();
        $this->assertNull($this->findNode('text-variant', $this->specialization, 'live'));
        $this->assertSame('general', $this->findNode('text-variant', $this->generalization, 'live')->getProperty('text'));
    }

    #[Test]
    public function aHiddenVariantDoesNotLetTheGeneralizationShowThrough(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->ids['text-variant']->value, 'properties' => ['_hidden' => true]],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertTrue($this->findNode('text-variant', $this->specialization)->tags->contain(NeosSubtreeTag::disabled()));
        $tree = $this->objectManager->get(NodeTreeExtractor::class)->extract(
            $this->ids['main']->value,
            $this->currentUserWorkspace,
            [$this->languageDimensionId()->value => [$this->specialization, $this->generalization]]
        );
        $hiddenNodeIds = [];
        foreach ($this->collectTreeNodes($tree['rootNode']) as $treeNode) {
            if (array_key_exists('_hidden', $treeNode['properties'])) {
                $this->assertTrue($treeNode['properties']['_hidden']);
                $hiddenNodeIds[] = $treeNode['id'];
            }
        }
        $this->assertSame([$this->ids['text-variant']->value], $hiddenNodeIds, 'Reading the content back reports exactly the hidden element as hidden');
        $this->assertNull($this->visitorSubgraph($this->specialization)->findNodeById($this->ids['text-variant']));
        $generalNode = $this->visitorSubgraph($this->generalization)->findNodeById($this->ids['text-variant']);
        $this->assertNotNull($generalNode, 'The node of the generalization stays visible');
        $this->assertSame('general', $generalNode->getProperty('text'));
    }

    #[Test]
    public function hidingRequiresABooleanValue(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->ids['text-variant']->value, 'properties' => ['_hidden' => 'yes']],
        ]);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame('Property "_hidden" must be true or false.', $result->getError()->getMessage());
    }

    #[Test]
    public function aNodeThatExistsOnlyInTheRequestedDimensionCanBeDeleted(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->ids['text-special-only']->value],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertNull($this->findNode('text-special-only', $this->specialization));
    }

    /**
     * Content is moved with the strategy `scatter`, like in the Neos UI. Unlike on Neos 8, the children of
     * a moved node stay inside it in every dimension: a child is related to its parent node aggregate,
     * not to a path.
     */
    #[Test]
    public function contentIsMovedToAnotherParentInTheRequestedDimensionOnly(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->ids['container-variant']->value, 'targetNodeId' => $this->ids['other-main']->value, 'position' => 'into'],
            ['operation' => 'moveNode', 'nodeId' => $this->ids['text-fallback']->value, 'targetNodeId' => $this->ids['other-main']->value, 'position' => 'into'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $specialSubgraph = $this->subgraph($this->currentUserWorkspace, $this->specialization);
        $generalSubgraph = $this->subgraph($this->currentUserWorkspace, $this->generalization);
        foreach (['container-variant', 'text-fallback'] as $nodeName) {
            $this->assertTrue($specialSubgraph->findParentNode($this->ids[$nodeName])->aggregateId->equals($this->ids['other-main']), $nodeName . ' moved in the specialization');
            $this->assertTrue($generalSubgraph->findParentNode($this->ids[$nodeName])->aggregateId->equals($this->ids['main']), $nodeName . ' stayed in the generalization');
        }
        foreach ([$specialSubgraph, $generalSubgraph] as $subgraph) {
            $this->assertTrue($subgraph->findParentNode($this->ids['text-inner'])->aggregateId->equals($this->ids['container-variant']));
        }
        foreach (['text-fallback', 'text-inner'] as $nodeName) {
            $this->assertTrue(
                $specialSubgraph->findNodeById($this->ids[$nodeName])->originDimensionSpacePoint->toDimensionSpacePoint()->equals($this->dimensionSpacePoint($this->generalization)),
                'No variant of ' . $nodeName . ' was created'
            );
        }
    }

    #[Test]
    public function contentIsReorderedInTheRequestedDimensionOnly(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->ids['container-variant']->value, 'targetNodeId' => $this->ids['text-fallback']->value, 'position' => 'before'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame(
            ['container-variant', 'text-fallback', 'text-variant', 'text-special-only'],
            $this->childNamesOfMain($this->specialization)
        );
        $this->assertSame(['text-fallback', 'text-variant', 'container-variant'], $this->childNamesOfMain($this->generalization));
        $this->assertTrue($this->subgraph($this->currentUserWorkspace, $this->specialization)->findParentNode($this->ids['text-inner'])->aggregateId->equals($this->ids['container-variant']));
    }

    /**
     * Pages are moved with the strategy `gatherAll`, like in the Neos UI.
     */
    #[Test]
    public function aPageIsMovedInEveryDimension(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->ids['page-variant']->value, 'targetNodeId' => $this->ids['other-page']->value, 'position' => 'into'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        foreach ([$this->specialization, $this->generalization] as $language) {
            $this->assertTrue(
                $this->subgraph($this->currentUserWorkspace, $language)->findParentNode($this->ids['page-variant'])->aggregateId->equals($this->ids['other-page']),
                $language
            );
        }
    }

    /**
     * Why moving a fallback page is refused: the move takes the page along in the dimension it is
     * shown from.
     */
    #[Test]
    public function withoutTheGuardMovingAFallbackPageAlsoMovesItInTheDimensionItIsShownFrom(): void
    {
        $this->contentRepository->handle(MoveNodeAggregate::create(
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->dimensionSpacePoint($this->specialization),
            $this->ids['page-fallback'],
            RelationDistributionStrategy::STRATEGY_GATHER_ALL,
            $this->ids['other-page']
        ));

        $this->assertTrue(
            $this->subgraph($this->currentUserWorkspace, $this->generalization)->findParentNode($this->ids['page-fallback'])->aggregateId->equals($this->ids['other-page']),
            'The page was moved in the generalization'
        );
    }

    /**
     * @return array<int, string>
     */
    private function childNamesOfMain(string $language): array
    {
        $names = array_flip(array_map(static fn(NodeAggregateId $id): string => $id->value, $this->ids));
        $childNames = [];
        foreach ($this->subgraph($this->currentUserWorkspace, $language)->findChildNodes($this->ids['main'], FindChildNodesFilter::create()) as $childNode) {
            $childNames[] = $names[$childNode->aggregateId->value];
        }

        return $childNames;
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     */
    private function applyPatches(array $patches): PatchResult
    {
        return $this->objectManager->get(NodePatchService::class)->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            [$this->languageDimensionId()->value => [$this->specialization, $this->generalization]]
        );
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, array<string, mixed>> the node and all its descendants
     */
    private function collectTreeNodes(array $node): array
    {
        $nodes = [$node];
        foreach ($node['children'] ?? [] as $child) {
            foreach (isset($child['nodes']) ? $child['nodes'] : [$child] as $childNode) {
                if (is_array($childNode) && isset($childNode['id'])) {
                    $nodes = array_merge($nodes, $this->collectTreeNodes($childNode));
                }
            }
        }

        return $nodes;
    }

    private function findNode(string $nodeName, string $language, ?string $workspace = null): ?Node
    {
        return $this->subgraph($workspace ?? $this->currentUserWorkspace, $language)->findNodeById($this->ids[$nodeName]);
    }

    /**
     * The node as stored in the user workspace, whatever its subtree tags.
     */
    private function findStoredNode(string $nodeName, string $language): ?Node
    {
        return $this->contentRepository
            ->getContentGraph(WorkspaceName::fromString($this->currentUserWorkspace))
            ->getSubgraph($this->dimensionSpacePoint($language), VisibilityConstraints::createEmpty())
            ->findNodeById($this->ids[$nodeName]);
    }

    private function visitorSubgraph(string $language): ContentSubgraphInterface
    {
        return $this->contentRepository
            ->getContentGraph(WorkspaceName::fromString($this->currentUserWorkspace))
            ->getSubgraph($this->dimensionSpacePoint($language), NodeVisibility::excludeDisabledAndRemoved());
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createNode(NodeAggregateId $parentId, string $nodeType, string $language, array $properties = []): NodeAggregateId
    {
        $nodeId = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $nodeId,
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint($language)),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray($properties)
        ));

        return $nodeId;
    }

    /**
     * @return array{0: ?string, 1: ?string} [generalization, specialization] language values
     */
    private function findSpecializationPair(): array
    {
        $dimensionId = $this->languageDimensionId();
        if ($dimensionId === null) {
            return [null, null];
        }
        $dimension = $this->contentRepository->getContentDimensionSource()->getDimension($dimensionId);
        foreach ($dimension->values as $value) {
            $generalization = $dimension->getGeneralization($value);
            if ($generalization !== null && $generalization->specializationDepth->value === 0) {
                return [$generalization->value, $value->value];
            }
        }

        return [null, null];
    }
}
