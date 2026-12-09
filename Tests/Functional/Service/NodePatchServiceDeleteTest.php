<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Neos\Domain\Service\WorkspacePublishingService;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use Neos\Neos\PendingChangesProjection\Change;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * deleteNode removes a node like "Delete" in the Neos UI (Neos\Neos\Ui\Domain\Model\Changes\Remove): it
 * tags the node `removed` in the requested dimension and its specializations. The node stays in the
 * workspace until the removal is published, so the editor publishes or discards it with its page.
 */
class NodePatchServiceDeleteTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';

    protected array $siteHosts = ['example.com'];

    /**
     * @var array<string, NodeAggregateId> node aggregate ids by name
     */
    private array $ids = [];

    protected function setUpContentInLive(): void
    {
        $siteId = $this->getNodeByPath('/sites/example')->aggregateId;
        $this->ids['page'] = $this->createNode($siteId, self::PAGE_NODE_TYPE, ['title' => 'Page', 'uriPathSegment' => 'page'], 'page');
        $this->ids['main'] = $this->subgraph()->findNodeByPath(NodeName::fromString('main'), $this->ids['page'])->aggregateId;
        $this->ids['text'] = $this->createNode($this->ids['main'], self::TEXT_NODE_TYPE, ['text' => 'text']);
        $this->ids['child'] = $this->createNode($this->ids['page'], self::PAGE_NODE_TYPE, ['title' => 'Child', 'uriPathSegment' => 'child'], 'child');
    }

    #[Test]
    public function aDeletedNodeIsTaggedRemovedAndListedAsDeletedChange(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['text']->value]]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertNull($this->subgraph($this->currentUserWorkspace)->findNodeById($this->ids['text']));
        $this->assertTrue($this->findStoredNode('text')->tags->withoutInherited()->contain(NeosSubtreeTag::removed()));
        $this->assertTrue($this->findChange('text')?->deleted, 'The pending changes of the workspace list the node as deleted');
    }

    #[Test]
    public function aDeletedPageTakesThePagesBelowItAlong(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['page']->value]]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertTrue($this->findStoredNode('page')->tags->withoutInherited()->contain(NeosSubtreeTag::removed()));
        $this->assertTrue($this->findStoredNode('child')->tags->onlyInherited()->contain(NeosSubtreeTag::removed()));
        $this->assertTrue($this->findStoredNode('text')->tags->onlyInherited()->contain(NeosSubtreeTag::removed()));
    }

    /**
     * "Publish page" in the Neos UI publishes the changes whose closest page is the given one.
     */
    #[Test]
    public function aDeletionIsPublishedWithThePageItWasOn(): void
    {
        $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['text']->value]]);

        $publishingResult = $this->objectManager->get(WorkspacePublishingService::class)->publishChangesInDocument(
            $this->contentRepository->id,
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->ids['page']
        );

        $this->assertSame(1, $publishingResult->numberOfPublishedChanges);
        $this->assertNull($this->subgraph($this->currentGroupWorkspace)->findNodeById($this->ids['text']));
    }

    #[Test]
    public function aDeletionIsDiscardedWithThePageItWasOn(): void
    {
        $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['text']->value]]);

        $discardingResult = $this->objectManager->get(WorkspacePublishingService::class)->discardChangesInDocument(
            $this->contentRepository->id,
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->ids['page']
        );

        $this->assertSame(1, $discardingResult->numberOfDiscardedChanges);
        $this->assertSame('text', $this->subgraph($this->currentUserWorkspace)->findNodeById($this->ids['text'])?->getProperty('text'));
    }

    #[Test]
    public function aNodeDeletedBeforeIsNotFound(): void
    {
        $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['text']->value]]);

        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['text']->value]]);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(0, $result->getError()->getPatchIndex());
        $this->assertStringContainsString('does not exist', $result->getError()->getMessage());
    }

    /**
     * The node as stored in the user workspace, whatever its subtree tags.
     */
    private function findStoredNode(string $nodeName): Node
    {
        $node = $this->contentRepository->getContentGraph(WorkspaceName::fromString($this->currentUserWorkspace))
            ->getSubgraph($this->dimensionSpacePoint(), VisibilityConstraints::createEmpty())
            ->findNodeById($this->ids[$nodeName]);
        $this->assertNotNull($node, $nodeName . ' should still be stored in the user workspace');

        return $node;
    }

    private function findChange(string $nodeName): ?Change
    {
        $changes = $this->objectManager->get(WorkspacePublishingService::class)
            ->pendingWorkspaceChanges($this->contentRepository->id, WorkspaceName::fromString($this->currentUserWorkspace));
        foreach ($changes as $change) {
            if ($change->nodeAggregateId->equals($this->ids[$nodeName])) {
                return $change;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createNode(NodeAggregateId $parentId, string $nodeType, array $properties, ?string $nodeName = null): NodeAggregateId
    {
        $nodeAggregateId = NodeAggregateId::create();
        $command = CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $nodeAggregateId,
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint()),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray($properties)
        );
        $this->contentRepository->handle($nodeName === null ? $command : $command->withNodeName(NodeName::fromString($nodeName)));

        return $nodeAggregateId;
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
}
