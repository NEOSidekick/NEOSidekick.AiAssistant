<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A successful batch names the documents (pages) it changed in `documentNodeIds`, so the chat can
 * tell the Neos UI whether the page the editor looks at has to be reloaded.
 */
class NodePatchServiceDocumentNodeIdsTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';

    protected array $siteHosts = ['example.com'];

    private string $pageAIdentifier;
    private string $pageAMainIdentifier;
    private string $pageATextIdentifier;
    private string $pageBIdentifier;
    private string $pageBMainIdentifier;
    private string $childIdentifier;
    private string $grandchildIdentifier;

    protected function setUpContentInLive(): void
    {
        $site = $this->getNodeByPath('/sites/example');
        $this->assertNotNull($site);

        $pageAId = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, ['title' => 'Page A', 'uriPathSegment' => 'page-a'], 'page-a');
        $pageAMainId = $this->mainOf($pageAId);
        $pageATextId = $this->createNode($pageAMainId, self::TEXT_NODE_TYPE, ['text' => 'on page A']);
        $pageBId = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, ['title' => 'Page B', 'uriPathSegment' => 'page-b'], 'page-b');

        $this->pageAIdentifier = $pageAId->value;
        $this->pageAMainIdentifier = $pageAMainId->value;
        $this->pageATextIdentifier = $pageATextId->value;
        $this->pageBIdentifier = $pageBId->value;
        $this->pageBMainIdentifier = $this->mainOf($pageBId)->value;
        $childId = $this->createNode($pageAId, self::PAGE_NODE_TYPE, ['title' => 'Child of A', 'uriPathSegment' => 'child'], 'child');
        $this->childIdentifier = $childId->value;
        $this->grandchildIdentifier = $this->createNode($childId, self::PAGE_NODE_TYPE, ['title' => 'Grandchild of A', 'uriPathSegment' => 'grandchild'], 'grandchild')->value;
    }

    #[Test]
    public function contentChangesNameTheirPageOnceInOrder(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->pageBMainIdentifier, 'nodeType' => self::TEXT_NODE_TYPE, 'position' => 'into', 'properties' => ['text' => 'new']],
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->pageAMainIdentifier, 'nodeType' => self::TEXT_NODE_TYPE, 'position' => 'into', 'properties' => ['text' => 'new on A']],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageAIdentifier, $this->pageBIdentifier], $result->getDocumentNodeIds());
        $this->assertSame([$this->pageAIdentifier, $this->pageBIdentifier], $result->jsonSerialize()['documentNodeIds']);
    }

    #[Test]
    public function aPagePropertyChangeNamesThePageItself(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageBIdentifier], $result->getDocumentNodeIds());
    }

    #[Test]
    public function aMoveNamesThePageTheNodeLeftAndThePageItMovedTo(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->pageATextIdentifier, 'targetNodeId' => $this->pageBMainIdentifier, 'position' => 'into'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageAIdentifier, $this->pageBIdentifier], $result->getDocumentNodeIds());
    }

    #[Test]
    public function aDeleteNamesThePageTheNodeWasOn(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->pageATextIdentifier],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageAIdentifier], $result->getDocumentNodeIds());
    }

    #[Test]
    public function deletingAPageNamesItAndEveryPageBelowIt(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->pageAIdentifier],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageAIdentifier, $this->childIdentifier, $this->grandchildIdentifier], $result->getDocumentNodeIds());
    }

    #[Test]
    public function movingAPageNamesItAndEveryPageBelowIt(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->childIdentifier, 'targetNodeId' => $this->pageBIdentifier, 'position' => 'into'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->childIdentifier, $this->grandchildIdentifier], $result->getDocumentNodeIds());
    }

    #[Test]
    public function aFailedBatchNamesNoPages(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => '00000000-0000-0000-0000-000000000000', 'properties' => ['text' => 'missing']],
        ]);

        $this->assertFalse($result->isSuccess());
        $this->assertSame([], $result->getDocumentNodeIds());
        $this->assertArrayNotHasKey('documentNodeIds', $result->jsonSerialize());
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

    private function mainOf(NodeAggregateId $pageId): NodeAggregateId
    {
        $main = $this->subgraph()->findNodeByPath(NodeName::fromString('main'), $pageId);
        $this->assertNotNull($main, 'Tethered "main" child was not created');

        return $main->aggregateId;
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
