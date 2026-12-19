<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Flowpack\NodeTemplates\Domain\ErrorHandling\ProcessingErrors;
use Flowpack\NodeTemplates\Domain\NodeCreation\ReferencesProcessor;
use Flowpack\NodeTemplates\Domain\NodeCreation\TransientNode;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Service\PropertyNormalizer;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A successful batch names the documents (pages) it changed in `documentNodeIds`, so the chat can
 * tell the Neos UI whether the page the editor looks at has to be reloaded. It also hands the
 * controller the node addresses of the changed pages that still exist, in the workspace and
 * dimensions written in, for the review link (`reviewPath`).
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
    public function aBatchRefusedBeforeAnyWriteNamesNoPages(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => '00000000-0000-0000-0000-000000000000', 'properties' => ['text' => 'missing']],
        ]);

        $this->assertFalse($result->isSuccess());
        $this->assertSame([], $result->getDocumentNodeIds());
        $json = $result->jsonSerialize();
        $this->assertSame(0, $json['appliedPatchCount']);
        $this->assertSame([], $json['results']);
        $this->assertSame([], $json['documentNodeIds']);
        $this->assertFalse($json['executionStarted']);
    }

    /**
     * The first patch writes to page A. The second passes validation and fails while it is executed,
     * forced through the property normalizer of the service. The content repository has no rollback,
     * so the write to page A stays, and the failure names it.
     */
    #[Test]
    public function aBatchThatFailsAfterItsFirstWriteNamesWhatItWrote(): void
    {
        $service = $this->objectManager->get(NodePatchService::class);
        $this->replaceDependency($service, 'propertyNormalizer', new class extends PropertyNormalizer {
            private int $calls = 0;

            public function normalizeProperties(array $properties, NodeType $nodeType): array
            {
                if (++$this->calls > 1) {
                    throw new \RuntimeException('Normalizing failed');
                }

                return parent::normalizeProperties($properties, $nodeType);
            }
        });

        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']],
        ], $service);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertFalse($result->isRollbackPerformed());
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertStringContainsString('Normalizing failed', $result->getError()->getMessage());
        $this->assertSame(1, $result->getAppliedPatchCount());
        $this->assertSame([['index' => 0, 'operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier]], $result->getResults());
        $this->assertSame([$this->pageAIdentifier], $result->getDocumentNodeIds());
        $json = $result->jsonSerialize();
        $this->assertSame(1, $json['appliedPatchCount']);
        $this->assertSame([$this->pageAIdentifier], $json['documentNodeIds']);
        $this->assertTrue($json['executionStarted']);
        $this->assertSame(
            'changed',
            $this->subgraph($this->currentUserWorkspace)->findNodeById(NodeAggregateId::fromString($this->pageATextIdentifier))?->getProperty('text'),
            'The first patch was written'
        );
    }

    /**
     * A PHP error, not an exception, in the second patch after the first one wrote: the batch still
     * answers with its failure body, so the editor's page is reloaded.
     */
    #[Test]
    public function aBatchThatHitsAPhpErrorAfterItsFirstWriteNamesWhatItWrote(): void
    {
        $service = $this->objectManager->get(NodePatchService::class);
        $this->replaceDependency($service, 'propertyNormalizer', new class extends PropertyNormalizer {
            private int $calls = 0;

            public function normalizeProperties(array $properties, NodeType $nodeType): array
            {
                if (++$this->calls > 1) {
                    throw new \TypeError('Normalizing failed');
                }

                return parent::normalizeProperties($properties, $nodeType);
            }
        });

        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']],
        ], $service);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertSame('updateNode', $result->getError()->getOperation());
        $this->assertStringContainsString('Normalizing failed', $result->getError()->getMessage());
        $json = $result->jsonSerialize();
        $this->assertSame(1, $json['appliedPatchCount']);
        $this->assertSame([$this->pageAIdentifier], $json['documentNodeIds']);
        $this->assertTrue($json['executionStarted']);
    }

    /**
     * The node is created, then its references are refused by the content repository: the failing
     * first patch wrote part of its change, so the failure names its page and that execution started.
     */
    #[Test]
    public function aCreateThatFailsAfterTheNodeWasCreatedNamesItsPage(): void
    {
        $service = $this->serviceWhoseReferencesTheContentRepositoryRefuses();

        $result = $this->applyPatches([
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->pageAMainIdentifier, 'nodeType' => self::TEXT_NODE_TYPE, 'position' => 'into', 'properties' => ['text' => 'new']],
        ], $service);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(2, count($this->subgraph($this->currentUserWorkspace)->findChildNodes(NodeAggregateId::fromString($this->pageAMainIdentifier), FindChildNodesFilter::create())), 'The node was created');
        $json = $result->jsonSerialize();
        $this->assertSame(0, $json['appliedPatchCount']);
        $this->assertSame([$this->pageAIdentifier], $json['documentNodeIds']);
        $this->assertTrue($json['executionStarted']);
    }

    /**
     * The properties are written, then the references are refused by the content repository.
     */
    #[Test]
    public function anUpdateThatFailsAfterThePropertiesWereWrittenNamesItsPage(): void
    {
        $service = $this->serviceWhoseReferencesTheContentRepositoryRefuses();

        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']],
        ], $service);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(
            'changed',
            $this->subgraph($this->currentUserWorkspace)->findNodeById(NodeAggregateId::fromString($this->pageATextIdentifier))?->getProperty('text'),
            'The properties were written'
        );
        $json = $result->jsonSerialize();
        $this->assertSame(0, $json['appliedPatchCount']);
        $this->assertSame([$this->pageAIdentifier], $json['documentNodeIds']);
        $this->assertTrue($json['executionStarted']);
    }

    /**
     * The service is no singleton, so the test keeps one instance for both batches.
     */
    #[Test]
    public function aServiceThatAppliesASecondBatchNamesOnlyThePagesOfThatBatch(): void
    {
        $service = $this->objectManager->get(NodePatchService::class);
        $first = $this->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']]],
            $service
        );
        $this->assertSame([$this->pageAIdentifier], $first->getDocumentNodeIds(), json_encode($first));

        $second = $this->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']]],
            $service
        );

        $this->assertTrue($second->isSuccess(), json_encode($second));
        $this->assertSame([$this->pageBIdentifier], $second->getDocumentNodeIds());
    }

    #[Test]
    public function theReviewDocumentsAreTheChangedPagesInTheWorkspaceWrittenIn(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->reviewAddress($this->pageAIdentifier), $this->reviewAddress($this->pageBIdentifier)], $result->getReviewDocuments());
        $this->assertArrayNotHasKey('reviewDocuments', $result->jsonSerialize());
    }

    /**
     * The workspace review publishes the pages below a moved page with it, so the link names only
     * the moved page; documentNodeIds still names every page below it.
     */
    #[Test]
    public function aMovedPageIsReviewedWithoutThePagesBelowIt(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->childIdentifier, 'targetNodeId' => $this->pageBIdentifier, 'position' => 'into'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->reviewAddress($this->childIdentifier)], $result->getReviewDocuments());
        $this->assertSame([$this->childIdentifier, $this->grandchildIdentifier], $result->jsonSerialize()['documentNodeIds']);
    }

    #[Test]
    public function aPageBelowAMovedPageThatTheBatchAlsoChangedIsReviewed(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->childIdentifier, 'targetNodeId' => $this->pageBIdentifier, 'position' => 'into'],
            ['operation' => 'updateNode', 'nodeId' => $this->grandchildIdentifier, 'properties' => ['title' => 'Renamed']],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->reviewAddress($this->childIdentifier), $this->reviewAddress($this->grandchildIdentifier)], $result->getReviewDocuments());
        $this->assertSame([$this->childIdentifier, $this->grandchildIdentifier], $result->getDocumentNodeIds());
    }

    #[Test]
    public function movingAPageWithMorePagesBelowItThanALinkCanCarryIsStillReviewed(): void
    {
        $patches = [];
        for ($i = 0; $i <= NodePatchService::MAX_REVIEW_DOCUMENTS; $i++) {
            $patches[] = ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->childIdentifier, 'nodeType' => self::PAGE_NODE_TYPE, 'position' => 'into', 'properties' => ['title' => 'New ' . $i, 'uriPathSegment' => 'new-' . $i]];
        }
        $created = $this->applyPatches($patches);
        $this->assertTrue($created->isSuccess(), json_encode($created));

        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->childIdentifier, 'targetNodeId' => $this->pageBIdentifier, 'position' => 'into'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->reviewAddress($this->childIdentifier)], $result->getReviewDocuments());
        $documentNodeIds = $result->jsonSerialize()['documentNodeIds'];
        $this->assertCount(NodePatchService::MAX_REVIEW_DOCUMENTS + 3, $documentNodeIds, 'The moved page, the grandchild and the created pages');
        $this->assertSame($this->childIdentifier, $documentNodeIds[0]);
        $this->assertContains($this->grandchildIdentifier, $documentNodeIds);
    }

    /**
     * A failure answer has no review link; its documentNodeIds still names the pages below a moved page.
     */
    #[Test]
    public function aBatchThatFailsAfterAMoveNamesThePagesBelowTheMovedPage(): void
    {
        $service = $this->objectManager->get(NodePatchService::class);
        $this->replaceDependency($service, 'propertyNormalizer', new class extends PropertyNormalizer {
            public function normalizeProperties(array $properties, NodeType $nodeType): array
            {
                throw new \RuntimeException('Normalizing failed');
            }
        });

        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->childIdentifier, 'targetNodeId' => $this->pageBIdentifier, 'position' => 'into'],
            ['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']],
        ], $service);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertSame([$this->childIdentifier, $this->grandchildIdentifier], $result->jsonSerialize()['documentNodeIds']);
        $this->assertSame([], $result->getReviewDocuments());
    }

    #[Test]
    public function deletedPagesAreNotReviewed(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']],
            ['operation' => 'deleteNode', 'nodeId' => $this->pageAIdentifier],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->reviewAddress($this->pageBIdentifier)], $result->getReviewDocuments());
        $this->assertSame([$this->pageBIdentifier, $this->pageAIdentifier, $this->childIdentifier, $this->grandchildIdentifier], $result->getDocumentNodeIds());

        $onlyDeleted = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->pageBIdentifier],
        ]);
        $this->assertSame([], $onlyDeleted->getReviewDocuments(), json_encode($onlyDeleted));
    }

    #[Test]
    public function moreChangedPagesThanALinkCanCarryAreNotReviewed(): void
    {
        $patches = [];
        for ($i = 0; $i <= NodePatchService::MAX_REVIEW_DOCUMENTS; $i++) {
            $patches[] = ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->pageBIdentifier, 'nodeType' => self::PAGE_NODE_TYPE, 'position' => 'into', 'properties' => ['title' => 'New ' . $i, 'uriPathSegment' => 'new-' . $i]];
        }

        $result = $this->applyPatches($patches);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertCount(NodePatchService::MAX_REVIEW_DOCUMENTS + 1, $result->getDocumentNodeIds());
        $this->assertSame([], $result->getReviewDocuments());
    }

    #[Test]
    public function aFailedBatchHasNoReviewDocuments(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => '00000000-0000-0000-0000-000000000000', 'properties' => ['text' => 'missing']],
        ]);

        $this->assertFalse($result->isSuccess());
        $this->assertSame([], $result->getReviewDocuments());
    }

    /**
     * Every patch gets a reference its node type does not declare; the content repository refuses it
     * only when it handles the references command, after the node or its properties were written.
     */
    private function serviceWhoseReferencesTheContentRepositoryRefuses(): NodePatchService
    {
        $service = $this->objectManager->get(NodePatchService::class);
        $pageBIdentifier = $this->pageBIdentifier;
        $this->replaceDependency($service, 'referencesProcessor', new class ($pageBIdentifier) extends ReferencesProcessor {
            public function __construct(private readonly string $target)
            {
            }

            public function processAndValidateReferences(TransientNode $node, ProcessingErrors $processingErrors): array
            {
                return ['undeclaredReference' => NodeAggregateIds::fromArray([$this->target])];
            }
        });

        return $service;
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

    private function reviewAddress(string $documentNodeId): string
    {
        $language = $this->primaryLanguage();

        return NodeAddress::create(
            $this->contentRepository->id,
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->dimensionSpacePoint($language),
            NodeAggregateId::fromString($documentNodeId)
        )->toJson();
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     */
    private function applyPatches(array $patches, ?NodePatchService $service = null): PatchResult
    {
        $language = $this->primaryLanguage();

        return ($service ?? $this->objectManager->get(NodePatchService::class))->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            $language === null ? [] : [$this->languageDimensionId()->value => [$language]]
        );
    }
}
