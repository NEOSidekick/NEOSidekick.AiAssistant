<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Flowpack\NodeTemplates\Domain\ErrorHandling\ProcessingErrors;
use Flowpack\NodeTemplates\Domain\NodeCreation\PropertiesProcessor;
use Flowpack\NodeTemplates\Domain\NodeCreation\ReferencesProcessor;
use Flowpack\NodeTemplates\Domain\NodeCreation\TransientNode;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeCreation\Dto\NodeAggregateIdsByNodePaths;
use Neos\ContentRepository\Core\Feature\NodeDisabling\Command\DisableNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeDisabling\Command\EnableNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Command\SetNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesForName;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSucceedingSiblingNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Media\Domain\Model\Asset;
use Neos\Media\Domain\Model\Image;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use NEOSidekick\AiAssistant\Dto\Patch\AbstractPatch;
use NEOSidekick\AiAssistant\Dto\Patch\CreatedNodeInfo;
use NEOSidekick\AiAssistant\Dto\Patch\CreateNodePatch;
use NEOSidekick\AiAssistant\Dto\Patch\CreateVariantPatch;
use NEOSidekick\AiAssistant\Dto\Patch\DeleteNodePatch;
use NEOSidekick\AiAssistant\Dto\Patch\MoveNodePatch;
use NEOSidekick\AiAssistant\Dto\Patch\PatchError;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Dto\Patch\RefAnchor;
use NEOSidekick\AiAssistant\Dto\Patch\UpdateNodePatch;
use NEOSidekick\AiAssistant\Exception\InvalidContentDimensionsException;
use NEOSidekick\AiAssistant\Exception\PatchFailedException;

/**
 * Service for applying patches to the content repository.
 *
 * Patches are pre-validated (PatchValidator) and then applied as content
 * repository commands. Since the Neos 9 content repository is event-sourced,
 * there is no database-transaction based rollback anymore: patches that were
 * already applied when a later patch fails stay applied, and dry-run mode
 * performs validation only.
 *
 * A createNode patch may declare a batch-local `ref`; later patches of the same batch address
 * the created node as `$<ref>` and its tethered child nodes as `$<ref>/<childName>`.
 */
class NodePatchService
{
    /**
     * More pages to review than this get no review link: the link would exceed what web servers
     * accept as a request line. Pages listed only because they are below a moved or deleted page
     * do not count.
     */
    public const MAX_REVIEW_DOCUMENTS = 20;

    #[\Neos\Flow\Annotations\Inject]
    protected \NEOSidekick\AiAssistant\Service\ContentRepositoryProvider $contentRepositoryProvider;
    /**
     * @Flow\Inject
     * @var PatchValidator
     */
    protected $patchValidator;

    /**
     * @Flow\Inject
     * @var PropertyNormalizer
     */
    protected $propertyNormalizer;

    /**
     * @Flow\Inject
     * @var PropertiesProcessor
     */
    protected $propertiesProcessor;

    /**
     * @Flow\Inject
     * @var ReferencesProcessor
     */
    protected $referencesProcessor;

    /**
     * @Flow\Inject
     * @var ContentRepositoryRegistry
     */
    protected $contentRepositoryRegistry;

    /**
     * @Flow\Inject
     * @var NodeWritePermissionGuard
     */
    protected $nodeWritePermissionGuard;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    #[Flow\Inject]
    protected ContentDimensionResolver $contentDimensionResolver;

    /**
     * Nodes created by the batch currently being executed, keyed by the `ref` their createNode patch
     * declared. Anchors (`positionRelativeToNodeId`, `nodeId`, `targetNodeId`) of the form `$<ref>` and
     * `$<ref>/<childName>` are resolved through this map before the subgraph is asked.
     *
     * @var array<string, NodeAggregateId>
     */
    private array $refNodeAggregateIds = [];

    /**
     * The subgraph createVariant patches of the current batch create their variants from.
     */
    private ?ContentSubgraphInterface $sourceSubgraph = null;

    /**
     * Identifiers of the documents (pages) the batch currently being executed changes, in the
     * order they were first changed. Callers use them to refresh what shows these documents.
     *
     * @var array<string, true>
     */
    private array $changedDocumentNodeIds = [];

    /**
     * The part of $changedDocumentNodeIds the batch acted on in its own right, in the order they
     * were first changed: without the pages listed only because they are below a moved or deleted
     * page. The review link names only these; the workspace review decides which other pages are
     * published with them. A move is one change on the moved page there, and the pages below it
     * follow by themselves, so naming them would only cost the link its room.
     *
     * @var array<string, true>
     */
    private array $reviewDocumentNodeIds = [];

    /**
     * Apply a batch of patches to the content repository.
     *
     * All patches are pre-validated before any of them is executed. In dry-run
     * mode only the validation is performed and no changes are made.
     *
     * @param array<int, array<string, mixed>> $patchesData Raw patch data from API request
     * @param string $workspace The workspace name to apply patches in
     * @param array<string, array<int, string>> $dimensions Content dimensions, as the caller named them
     * @param bool $dryRun If true, validate only without applying any changes
     * @param array<string, array<int, string>> $sourceDimensions Content dimensions createVariant patches create their variants from
     * @param Site|null $site The site of the request, whose default dimension space point fills in dimensions that are not named
     * @return PatchResult
     */
    public function applyPatches(array $patchesData, string $workspace, array $dimensions, bool $dryRun = false, array $sourceDimensions = [], ?Site $site = null): PatchResult
    {
        // Parse patches from raw data
        $patches = [];
        foreach ($patchesData as $index => $patchData) {
            try {
                $patches[] = AbstractPatch::fromArray($patchData);
            } catch (\InvalidArgumentException $e) {
                return PatchResult::failure(
                    $dryRun,
                    new PatchError($e->getMessage(), $index, 'unknown'),
                    false
                );
            }
        }

        // Nothing is written into dimensions the site does not have, or into a language that is
        // re-translated automatically. Checked here and not in the controller, so it holds for
        // every caller.
        try {
            $dimensionSpacePoint = $this->contentDimensionResolver->resolve($dimensions, 'dimensions', $site);
            $sourceDimensionSpacePoint = $sourceDimensions === []
                ? null
                : $this->contentDimensionResolver->resolve($sourceDimensions, 'sourceDimensions', $site);
        } catch (InvalidContentDimensionsException $e) {
            return PatchResult::failure($dryRun, new PatchError($e->getMessage(), 0, 'batch'), false);
        }
        $syncPresetWriteRefusal = $this->contentDimensionResolver->findSyncPresetWriteRefusal($dimensionSpacePoint, $site);
        if ($syncPresetWriteRefusal !== null) {
            return PatchResult::failure($dryRun, new PatchError($syncPresetWriteRefusal, 0, 'batch'), false);
        }

        // Resolve the content subgraph for the workspace and dimensions
        try {
            $contentRepository = $this->contentRepositoryProvider->getContentRepository();
            // getContentSubgraph() takes its visibility constraints from the editor's roles: editors
            // (ReadDisabledNodes) see hidden nodes, nobody sees removed ones
            $subgraph = $contentRepository->getContentSubgraph(WorkspaceName::fromString($workspace), $dimensionSpacePoint);
            $this->sourceSubgraph = $sourceDimensionSpacePoint === null
                ? null
                : $contentRepository->getContentSubgraph(WorkspaceName::fromString($workspace), $sourceDimensionSpacePoint);
        } catch (\Throwable $e) {
            return PatchResult::failure(
                $dryRun,
                new PatchError($e->getMessage(), 0, 'unknown'),
                false
            );
        }

        // Pre-validate the whole batch before executing any of its patches
        try {
            $this->patchValidator->validatePatches($patches, $subgraph);
            // Executing a createVariant patch plans it again: an earlier one may have created a shared parent by then
            $parentVariantCreatedByPatch = [];
            foreach ($patches as $index => $patch) {
                if (!$patch instanceof CreateVariantPatch) {
                    continue;
                }
                if (isset($parentVariantCreatedByPatch[$patch->getNodeId()])) {
                    throw new PatchFailedException(
                        sprintf(
                            'Patch %d creates the variant of node "%s" as a parent page already. Send patch %d before patch %d, or drop it.',
                            $parentVariantCreatedByPatch[$patch->getNodeId()],
                            $patch->getNodeId(),
                            $index,
                            $parentVariantCreatedByPatch[$patch->getNodeId()]
                        ),
                        $index,
                        'createVariant',
                        $patch->getNodeId()
                    );
                }
                foreach ($this->planCreateVariant($patch, $index, $contentRepository, $subgraph)['createdParentVariants'] as $parentNodeId) {
                    $parentVariantCreatedByPatch[$parentNodeId] ??= $index;
                }
            }
        } catch (PatchFailedException $e) {
            return PatchResult::failure(
                $dryRun,
                new PatchError($e->getMessage(), $e->getPatchIndex(), $e->getOperation(), $e->getNodeId(), $e->getErrorCode()),
                false
            );
        }

        if ($dryRun) {
            // NOTE (Neos 9 migration decision): the old implementation executed the patches in a
            // database transaction and rolled back afterwards, so dry-run results contained
            // e.g. the created node details. The event-sourced content repository has no
            // rollback, so dry-run now stops after validation and returns minimal results.
            $results = [];
            foreach ($patches as $index => $patch) {
                $nodeId = method_exists($patch, 'getNodeId') ? $patch->getNodeId() : null;
                $results[] = [
                    'index' => $index,
                    'operation' => $patch->getOperation(),
                    // Refs are request-scoped aliases and never echoed in result rows
                    'nodeId' => $nodeId !== null && RefAnchor::isAnchor($nodeId) ? null : $nodeId,
                ];
            }
            return PatchResult::success(true, $results);
        }

        // Execute patches sequentially
        $results = [];
        $this->refNodeAggregateIds = [];
        $this->changedDocumentNodeIds = [];
        $this->reviewDocumentNodeIds = [];
        // Track current patch index for error reporting in case of unexpected exceptions
        $currentIndex = 0;

        try {
            foreach ($patches as $index => $patch) {
                $currentIndex = $index;
                $results[] = $this->executePatch($patch, $index, $contentRepository, $subgraph);
            }

            return PatchResult::success(
                $dryRun,
                $results,
                array_keys($this->changedDocumentNodeIds),
                $this->resolveReviewDocuments($contentRepository, $workspace, $dimensionSpacePoint)
            );
        } catch (PatchFailedException $e) {
            // NOTE (Neos 9 migration decision): patches applied before the failing one are NOT
            // rolled back anymore (event-sourced CR commands cannot be wrapped in a DB
            // transaction), hence rollbackPerformed=false and the failure names what was written.
            return PatchResult::failure(
                $dryRun,
                new PatchError($e->getMessage(), $e->getPatchIndex(), $e->getOperation(), $e->getNodeId(), $e->getErrorCode()),
                false,
                $results,
                array_keys($this->changedDocumentNodeIds),
                true
            );
        } catch (\Throwable $e) {
            return PatchResult::failure(
                $dryRun,
                new PatchError($e->getMessage(), $currentIndex, 'unknown'),
                false,
                $results,
                array_keys($this->changedDocumentNodeIds),
                true
            );
        } finally {
            $this->refNodeAggregateIds = [];
            $this->changedDocumentNodeIds = [];
            $this->reviewDocumentNodeIds = [];
        }
    }

    /**
     * The node addresses of the pages the batch acted on that still exist, for the review link, in
     * the workspace and dimension space point written in. Pages listed only because they are below
     * a moved or deleted page are left out (see $reviewDocumentNodeIds), and so is a deleted page.
     *
     * Never throws: the batch is written at this point and must not be reported as failed.
     *
     * @return array<int, string> Empty when no page is left or more than MAX_REVIEW_DOCUMENTS are
     */
    private function resolveReviewDocuments(ContentRepository $contentRepository, string $workspace, DimensionSpacePoint $dimensionSpacePoint): array
    {
        try {
            $subgraph = $contentRepository->getContentSubgraph(WorkspaceName::fromString($workspace), $dimensionSpacePoint);
            $reviewDocuments = [];
            foreach (array_keys($this->reviewDocumentNodeIds) as $documentNodeId) {
                $documentNode = $subgraph->findNodeById(NodeAggregateId::fromString((string)$documentNodeId));
                if ($documentNode === null) {
                    continue;
                }
                if (count($reviewDocuments) === self::MAX_REVIEW_DOCUMENTS) {
                    return [];
                }
                $reviewDocuments[] = NodeAddress::fromNode($documentNode)->toJson();
            }

            return $reviewDocuments;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Remember the document the node belongs to: the node itself if it is a document, else its
     * closest document ancestor.
     */
    private function rememberChangedDocumentOf(NodeAggregateId $nodeAggregateId, ContentSubgraphInterface $subgraph): void
    {
        $documentNode = $subgraph->findClosestNode($nodeAggregateId, FindClosestNodeFilter::create(nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT));
        if ($documentNode !== null) {
            $this->rememberChangedDocument($documentNode->aggregateId->value);
        }
    }

    /**
     * Remember a page the batch acts on in its own right: for documentNodeIds and for the review link.
     */
    private function rememberChangedDocument(string $documentNodeId): void
    {
        $this->changedDocumentNodeIds[$documentNodeId] = true;
        $this->reviewDocumentNodeIds[$documentNodeId] = true;
    }

    /**
     * Remember the pages below a page that is deleted or moved: their addresses change with it,
     * or they are gone. Content nodes have no pages below them. Only for documentNodeIds, not for
     * the review link (see $reviewDocumentNodeIds).
     */
    private function rememberDocumentsBelow(NodeAggregateId $nodeAggregateId, ContentSubgraphInterface $subgraph): void
    {
        foreach ($subgraph->findChildNodes($nodeAggregateId, FindChildNodesFilter::create(nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT)) as $childNode) {
            $this->changedDocumentNodeIds[$childNode->aggregateId->value] = true;
            $this->rememberDocumentsBelow($childNode->aggregateId, $subgraph);
        }
    }

    /**
     * Resolve an anchor field: `$<ref>` and `$<ref>/<childName>` through the nodes created so far in this
     * batch, anything else as a node aggregate id or node address in the subgraph.
     *
     * @throws PatchFailedException
     */
    private function resolveAnchor(string $anchor, int $index, string $operation, ContentSubgraphInterface $subgraph): Node
    {
        $refAnchor = RefAnchor::fromAnchor($anchor);
        if ($refAnchor === null) {
            return $this->requireNode($anchor, $index, $operation, $subgraph);
        }

        $nodeAggregateId = $this->refNodeAggregateIds[$refAnchor->getRef()] ?? null;
        $node = null;
        if ($nodeAggregateId !== null) {
            $node = $refAnchor->getChildName() === null
                ? $subgraph->findNodeById($nodeAggregateId)
                : $subgraph->findNodeByPath(NodeName::fromString($refAnchor->getChildName()), $nodeAggregateId);
        }
        if ($node === null) {
            throw new PatchFailedException(
                sprintf('Node "%s" not found', $anchor),
                $index,
                $operation,
                $anchor
            );
        }

        return $node;
    }

    /**
     * How a failure message names the anchor: the id for stored nodes, the alias plus the resolved id for refs.
     */
    private function describeAnchor(string $anchor, ?Node $resolvedNode): string
    {
        if (!RefAnchor::isAnchor($anchor)) {
            return sprintf('node "%s"', $anchor);
        }
        if ($resolvedNode === null) {
            return sprintf('"%s"', $anchor);
        }

        return sprintf('"%s" (node "%s")', $anchor, $resolvedNode->aggregateId->value);
    }

    /**
     * Execute a single patch operation.
     *
     * @param AbstractPatch $patch The patch to execute
     * @param int $index The index of the patch in the batch
     * @param ContentRepository $contentRepository
     * @param ContentSubgraphInterface $subgraph The content subgraph (workspace + dimensions)
     * @return array<string, mixed> The result of the patch operation
     * @throws PatchFailedException
     */
    private function executePatch(AbstractPatch $patch, int $index, ContentRepository $contentRepository, ContentSubgraphInterface $subgraph): array
    {
        if ($patch instanceof CreateNodePatch) {
            return $this->executeCreateNode($patch, $index, $contentRepository, $subgraph);
        } elseif ($patch instanceof UpdateNodePatch) {
            $nodeId = $this->executeUpdateNode($patch, $index, $contentRepository, $subgraph);
            return [
                'index' => $index,
                'operation' => $patch->getOperation(),
                'nodeId' => $nodeId,
            ];
        } elseif ($patch instanceof MoveNodePatch) {
            $nodeId = $this->executeMoveNode($patch, $index, $contentRepository, $subgraph);
            return [
                'index' => $index,
                'operation' => $patch->getOperation(),
                'nodeId' => $nodeId,
            ];
        } elseif ($patch instanceof DeleteNodePatch) {
            $nodeId = $this->executeDeleteNode($patch, $index, $contentRepository, $subgraph);
            return [
                'index' => $index,
                'operation' => $patch->getOperation(),
                'nodeId' => $nodeId,
            ];
        } elseif ($patch instanceof CreateVariantPatch) {
            return $this->executeCreateVariant($patch, $index, $contentRepository, $subgraph);
        }

        throw new PatchFailedException(
            sprintf('Unknown patch type: %s', get_class($patch)),
            $index,
            'unknown'
        );
    }

    /**
     * Execute a createNode patch.
     *
     * Returns extended information about all nodes that were created: the
     * requested node plus its tethered (auto-created) child nodes, recursively.
     *
     * @param CreateNodePatch $patch
     * @param int $index
     * @param ContentRepository $contentRepository
     * @param ContentSubgraphInterface $subgraph
     * @return array<string, mixed> The result with all created node details
     * @throws PatchFailedException
     */
    private function executeCreateNode(CreateNodePatch $patch, int $index, ContentRepository $contentRepository, ContentSubgraphInterface $subgraph): array
    {
        $referenceNode = null;
        try {
            $referenceNode = $this->resolveAnchor($patch->getPositionRelativeToNodeId(), $index, 'createNode', $subgraph);

            $nodeTypeManager = $contentRepository->getNodeTypeManager();
            $nodeType = $nodeTypeManager->getNodeType($patch->getNodeType());
            if ($nodeType === null) {
                throw new PatchFailedException(
                    sprintf('NodeType "%s" does not exist', $patch->getNodeType()),
                    $index,
                    'createNode',
                    $patch->getPositionRelativeToNodeId()
                );
            }

            // Determine parent and succeeding sibling based on position.
            // A null succeeding sibling appends the new node as last child.
            if ($patch->getPosition() === 'into') {
                $parentNode = $referenceNode;
                $succeedingSibling = null;
            } else {
                $parentNode = $subgraph->findParentNode($referenceNode->aggregateId);
                if ($parentNode === null) {
                    throw new PatchFailedException(
                        sprintf('Reference node "%s" has no parent', $patch->getPositionRelativeToNodeId()),
                        $index,
                        'createNode',
                        $patch->getPositionRelativeToNodeId()
                    );
                }
                if ($patch->getPosition() === 'before') {
                    $succeedingSibling = $referenceNode;
                } else {
                    // 'after': insert before the reference node's next sibling (or as last child)
                    $succeedingSibling = $subgraph->findSucceedingSiblingNodes(
                        $referenceNode->aggregateId,
                        FindSucceedingSiblingNodesFilter::create()
                    )->first();
                }
            }

            $properties = $patch->getProperties();
            $hidden = $this->extractHiddenFlag($properties);

            // Normalize and convert properties; asset objects (with 'identifier' key) become
            // identifier strings, which the PropertiesProcessor property-maps to real objects
            $normalizedProperties = $this->propertyNormalizer->normalizeProperties($properties, $nodeType);

            $newNodeAggregateId = NodeAggregateId::create();
            $originDimensionSpacePoint = OriginDimensionSpacePoint::fromDimensionSpacePoint($subgraph->getDimensionSpacePoint());

            $transientNode = TransientNode::forRegular(
                $newNodeAggregateId,
                $subgraph->getWorkspaceName(),
                $originDimensionSpacePoint,
                $nodeType,
                NodeAggregateIdsByNodePaths::createForNodeType($nodeType->name, $nodeTypeManager),
                $nodeTypeManager,
                $subgraph,
                $normalizedProperties
            );
            $processingErrors = ProcessingErrors::create();
            $initialProperties = $this->propertiesProcessor->processAndValidateProperties($transientNode, $processingErrors);
            $references = $this->referencesProcessor->processAndValidateReferences($transientNode, $processingErrors);
            $this->throwOnProcessingErrors($processingErrors, $index, 'createNode', $patch->getPositionRelativeToNodeId());

            $createCommand = CreateNodeAggregateWithNode::create(
                $subgraph->getWorkspaceName(),
                $newNodeAggregateId,
                $nodeType->name,
                $originDimensionSpacePoint,
                $parentNode->aggregateId,
                $succeedingSibling?->aggregateId,
                empty($initialProperties) ? null : PropertyValuesToWrite::fromArray($initialProperties)
            );

            // Only the requested node and its tethered children: Flowpack.NodeTemplates is a creation
            // dialog handler, and without dialog data its templates would overwrite the properties given
            // here and add child nodes nobody asked for.
            $contentRepository->handle($createCommand);
            // Remembered before the further commands of the patch: one of them may fail after the node exists
            $this->rememberChangedDocumentOf($newNodeAggregateId, $subgraph);

            if ($patch->getRef() !== null) {
                $this->refNodeAggregateIds[$patch->getRef()] = $newNodeAggregateId;
            }

            $referencesCommand = $this->createReferencesCommand($subgraph->getWorkspaceName(), $newNodeAggregateId, $originDimensionSpacePoint, $references);
            if ($referencesCommand !== null) {
                $contentRepository->handle($referencesCommand);
            }

            // The projection is updated synchronously, so the new node is queryable right away.
            // This lookup must happen BEFORE a potential DisableNodeAggregate: for a user without
            // ReadDisabledNodes the subgraph excludes disabled nodes, so disabling first would make
            // the find fail on a node that was in fact created — mid-batch, with no rollback.
            $newNode = $subgraph->findNodeById($newNodeAggregateId);
            if ($newNode === null) {
                $this->rememberChangedDocumentOf($parentNode->aggregateId, $subgraph);
                throw new PatchFailedException(
                    sprintf('Node "%s" was created but cannot be found in the subgraph', $newNodeAggregateId->value),
                    $index,
                    'createNode',
                    $patch->getPositionRelativeToNodeId()
                );
            }

            // Collect information about all created nodes (main node + auto-created children)
            $createdNodes = $this->collectCreatedNodes($newNode, 0);

            if ($hidden === true) {
                $contentRepository->handle(DisableNodeAggregate::create(
                    $subgraph->getWorkspaceName(),
                    $newNodeAggregateId,
                    $subgraph->getDimensionSpacePoint(),
                    NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS
                ));
            }

            return [
                'index' => $index,
                'operation' => 'createNode',
                'nodeId' => $newNode->aggregateId->value,
                'createdNodes' => $createdNodes,
            ];
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PatchFailedException(
                sprintf(
                    'Failed to create node relative to %s: %s',
                    $this->describeAnchor($patch->getPositionRelativeToNodeId(), $referenceNode),
                    $e->getMessage()
                ),
                $index,
                'createNode',
                $patch->getPositionRelativeToNodeId(),
                $e
            );
        }
    }

    /**
     * Collect information about a node and all its descendants.
     *
     * This traverses the node tree to gather details about all nodes that
     * were created, i.e. the node itself plus its tethered (auto-created)
     * child nodes, recursively.
     *
     * @param Node $node The node to start collecting from
     * @param int $depth The depth relative to the main created node (0 = main node)
     * @return array<int, CreatedNodeInfo>
     */
    private function collectCreatedNodes(Node $node, int $depth): array
    {
        $createdNodes = [];

        // Add the current node; non-tethered nodes have no node name in Neos 9
        $createdNodes[] = new CreatedNodeInfo(
            $node->aggregateId->value,
            $node->nodeTypeName->value,
            $node->name?->value ?? '',
            $this->extractNodeProperties($node),
            $depth
        );
        $subgraph = $this->contentRepositoryRegistry->subgraphForNode($node);

        // Recursively collect all child nodes
        foreach ($subgraph->findChildNodes($node->aggregateId, FindChildNodesFilter::create()) as $childNode) {
            $createdNodes = array_merge(
                $createdNodes,
                $this->collectCreatedNodes($childNode, $depth + 1)
            );
        }

        return $createdNodes;
    }

    /**
     * Extract properties from a node, filtering internal properties.
     *
     * Excludes properties starting with underscore (except _hidden),
     * and serializes assets appropriately.
     *
     * @param Node $node
     * @return array<string, mixed>
     */
    private function extractNodeProperties(Node $node): array
    {
        $result = [];

        foreach ($node->properties as $propertyName => $propertyValue) {
            // Filter internal properties (starting with underscore, except _hidden)
            if (str_starts_with($propertyName, '_') && $propertyName !== '_hidden') {
                continue;
            }

            // Serialize the property value
            $result[$propertyName] = $this->serializePropertyValue($propertyValue);
        }

        return $result;
    }

    /**
     * Serialize a property value to a JSON-compatible format.
     *
     * Handles special types like images and assets.
     *
     * @param mixed $value The property value
     * @return mixed The serialized value
     */
    private function serializePropertyValue(mixed $value): mixed
    {
        // Handle image assets (check Image first as it extends Asset)
        if ($value instanceof Image) {
            return [
                'identifier' => $value->getIdentifier(),
                'filename' => $value->getResource()?->getFilename() ?? '',
                'mediaType' => $value->getResource()?->getMediaType() ?? '',
            ];
        }

        // Handle general assets
        if ($value instanceof Asset) {
            return [
                'identifier' => $value->getIdentifier(),
                'filename' => $value->getResource()?->getFilename() ?? '',
                'mediaType' => $value->getResource()?->getMediaType() ?? '',
            ];
        }

        // Handle arrays (may contain nested assets)
        if (is_array($value)) {
            return array_map(fn($item) => $this->serializePropertyValue($item), $value);
        }

        // Handle DateTime objects
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        // Handle objects that cannot be serialized
        if (is_object($value)) {
            // Try to get a string representation
            if (method_exists($value, '__toString')) {
                return (string)$value;
            }
            // Return null for objects that can't be serialized
            return null;
        }

        // Scalars and null pass through as-is
        return $value;
    }

    /**
     * Execute an updateNode patch.
     *
     * @param UpdateNodePatch $patch
     * @param int $index
     * @param ContentRepository $contentRepository
     * @param ContentSubgraphInterface $subgraph
     * @return string The node's identifier
     * @throws PatchFailedException
     */
    private function executeUpdateNode(UpdateNodePatch $patch, int $index, ContentRepository $contentRepository, ContentSubgraphInterface $subgraph): string
    {
        $node = null;
        try {
            $node = $this->resolveAnchor($patch->getNodeId(), $index, 'updateNode', $subgraph);

            $nodeTypeManager = $contentRepository->getNodeTypeManager();
            $nodeType = $nodeTypeManager->getNodeType($node->nodeTypeName);
            if ($nodeType === null) {
                throw new PatchFailedException(
                    sprintf('NodeType "%s" of node "%s" is not known to the schema', $node->nodeTypeName->value, $patch->getNodeId()),
                    $index,
                    'updateNode',
                    $patch->getNodeId()
                );
            }

            $properties = $patch->getProperties();
            $hidden = $this->extractHiddenFlag($properties);

            // Normalize and convert properties; asset objects (with 'identifier' key) become
            // identifier strings, which the PropertiesProcessor property-maps to real objects
            $normalizedProperties = $this->propertyNormalizer->normalizeProperties($properties, $nodeType);

            $transientNode = TransientNode::forRegular(
                $node->aggregateId,
                $node->workspaceName,
                $node->originDimensionSpacePoint,
                $nodeType,
                NodeAggregateIdsByNodePaths::createEmpty(),
                $nodeTypeManager,
                $subgraph,
                $normalizedProperties
            );
            $processingErrors = ProcessingErrors::create();
            $propertyValues = $this->propertiesProcessor->processAndValidateProperties($transientNode, $processingErrors);
            $references = $this->referencesProcessor->processAndValidateReferences($transientNode, $processingErrors);
            $this->throwOnProcessingErrors($processingErrors, $index, 'updateNode', $patch->getNodeId());

            $this->rememberChangedDocumentOf($node->aggregateId, $subgraph);
            if (!empty($propertyValues)) {
                $contentRepository->handle(SetNodeProperties::create(
                    $node->workspaceName,
                    $node->aggregateId,
                    $node->originDimensionSpacePoint,
                    PropertyValuesToWrite::fromArray($propertyValues)
                ));
            }

            $referencesCommand = $this->createReferencesCommand($node->workspaceName, $node->aggregateId, $node->originDimensionSpacePoint, $references);
            if ($referencesCommand !== null) {
                $contentRepository->handle($referencesCommand);
            }

            // Neos 9 refuses to disable a node that is disabled already and to enable one that is not, so an
            // unchanged "_hidden" is skipped; a node hidden only through an ancestor has nothing to enable.
            $isDisabled = $node->tags->withoutInherited()->contain(NeosSubtreeTag::disabled());
            if ($hidden === true && !$isDisabled) {
                $contentRepository->handle(DisableNodeAggregate::create(
                    $node->workspaceName,
                    $node->aggregateId,
                    $subgraph->getDimensionSpacePoint(),
                    NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS
                ));
            } elseif ($hidden === false && $isDisabled) {
                $contentRepository->handle(EnableNodeAggregate::create(
                    $node->workspaceName,
                    $node->aggregateId,
                    $subgraph->getDimensionSpacePoint(),
                    NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS
                ));
            }

            return $node->aggregateId->value;
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PatchFailedException(
                sprintf('Failed to update %s: %s', $this->describeAnchor($patch->getNodeId(), $node), $e->getMessage()),
                $index,
                'updateNode',
                $patch->getNodeId(),
                $e
            );
        }
    }

    /**
     * Execute a moveNode patch.
     *
     * @param MoveNodePatch $patch
     * @param int $index
     * @param ContentRepository $contentRepository
     * @param ContentSubgraphInterface $subgraph
     * @return string The node's identifier
     * @throws PatchFailedException
     */
    private function executeMoveNode(MoveNodePatch $patch, int $index, ContentRepository $contentRepository, ContentSubgraphInterface $subgraph): string
    {
        $node = null;
        try {
            $node = $this->resolveAnchor($patch->getNodeId(), $index, 'moveNode', $subgraph);

            $targetNode = $this->resolveAnchor($patch->getTargetNodeId(), $index, 'moveNode', $subgraph);

            // Determine new parent and siblings based on position
            $newPrecedingSibling = null;
            $newSucceedingSibling = null;
            if ($patch->getPosition() === 'into') {
                // No siblings given: the node is moved as last child of the target
                $newParentNode = $targetNode;
            } else {
                $newParentNode = $subgraph->findParentNode($targetNode->aggregateId);
                if ($newParentNode === null) {
                    throw new PatchFailedException(
                        sprintf('Target node "%s" has no parent', $patch->getTargetNodeId()),
                        $index,
                        'moveNode',
                        $patch->getNodeId()
                    );
                }
                if ($patch->getPosition() === 'before') {
                    $newSucceedingSibling = $targetNode;
                } else {
                    $newPrecedingSibling = $targetNode;
                }
            }

            // Like the Neos UI (MoveInto, MoveBefore, MoveAfter); the PatchValidator has refused an invalid option
            $moveNodeStrategy = RelationDistributionStrategy::from(
                $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)?->getConfiguration('options.moveNodeStrategy')
            );

            // The document the node leaves changes as well as the one it moves to. A moved page
            // takes the pages below it along; they are named in documentNodeIds, not in the review link.
            $this->rememberChangedDocumentOf($node->aggregateId, $subgraph);
            $this->rememberDocumentsBelow($node->aggregateId, $subgraph);

            $contentRepository->handle(MoveNodeAggregate::create(
                $subgraph->getWorkspaceName(),
                $subgraph->getDimensionSpacePoint(),
                $node->aggregateId,
                $moveNodeStrategy,
                $newParentNode->aggregateId,
                $newPrecedingSibling?->aggregateId,
                $newSucceedingSibling?->aggregateId
            ));
            $this->rememberChangedDocumentOf($node->aggregateId, $subgraph);

            return $node->aggregateId->value;
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PatchFailedException(
                sprintf('Failed to move %s: %s', $this->describeAnchor($patch->getNodeId(), $node), $e->getMessage()),
                $index,
                'moveNode',
                $patch->getNodeId(),
                $e
            );
        }
    }

    /**
     * Execute a createVariant patch: create the page in the requested dimensions from the source
     * dimensions, like "Create empty" / "Create and copy" of the Neos dimension switcher.
     *
     * @return array{index: int, operation: string, nodeId: string, createdParentVariants?: array<int, string>}
     * @throws PatchFailedException
     */
    private function executeCreateVariant(CreateVariantPatch $patch, int $index, ContentRepository $contentRepository, ContentSubgraphInterface $subgraph): array
    {
        $plan = $this->planCreateVariant($patch, $index, $contentRepository, $subgraph);
        $targetOrigin = OriginDimensionSpacePoint::fromDimensionSpacePoint($subgraph->getDimensionSpacePoint());
        $this->rememberChangedDocument($patch->getNodeId());
        foreach ($plan['createdParentVariants'] as $createdParentVariant) {
            $this->rememberChangedDocument($createdParentVariant);
        }

        try {
            foreach ($plan['nodesToVary'] as $nodeToVary) {
                $contentRepository->handle(CreateNodeVariant::create(
                    $subgraph->getWorkspaceName(),
                    $nodeToVary->aggregateId,
                    $nodeToVary->originDimensionSpacePoint,
                    $targetOrigin
                ));
            }
        } catch (\Throwable $e) {
            throw new PatchFailedException(
                sprintf('Failed to create the variant of "%s": %s', $patch->getNodeId(), $e->getMessage()),
                $index,
                'createVariant',
                $patch->getNodeId(),
                $e
            );
        }

        return [
            'index' => $index,
            'operation' => $patch->getOperation(),
            'nodeId' => $patch->getNodeId(),
            ...($plan['createdParentVariants'] === [] ? [] : ['createdParentVariants' => $plan['createdParentVariants']]),
        ];
    }

    /**
     * The nodes a createVariant patch varies into the requested dimensions, in command order. Refuses,
     * before anything is written, what the editor could not do in the Neos UI.
     *
     * A page missing in the requested dimensions is varied like the dimension switcher does it
     * (Neos\Neos\Controller\Service\NodesController::adoptNodeAndParents()): together with every parent
     * page missing there, each with its content if `copyContent` is set. A page shown through a dimension
     * fallback is varied from the dimension it is shown from, like the Neos UI does when a property is
     * changed; `copyContent` varies the content it shows from there as well.
     *
     * @return array{nodesToVary: array<int, Node>, createdParentVariants: array<int, string>}
     * @throws PatchFailedException
     */
    private function planCreateVariant(CreateVariantPatch $patch, int $index, ContentRepository $contentRepository, ContentSubgraphInterface $subgraph): array
    {
        try {
            return $this->planVariantsOf($patch, $index, $contentRepository, $subgraph);
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PatchFailedException(
                sprintf('Failed to check the variant of "%s": %s', $patch->getNodeId(), $e->getMessage()),
                $index,
                'createVariant',
                $patch->getNodeId(),
                $e
            );
        }
    }

    /**
     * @return array{nodesToVary: array<int, Node>, createdParentVariants: array<int, string>}
     * @throws PatchFailedException
     */
    private function planVariantsOf(CreateVariantPatch $patch, int $index, ContentRepository $contentRepository, ContentSubgraphInterface $subgraph): array
    {
        $nodeId = $patch->getNodeId();
        $fail = static fn(string $message): PatchFailedException => new PatchFailedException($message, $index, 'createVariant', $nodeId);

        $sourceSubgraph = $this->sourceSubgraph;
        if ($sourceSubgraph === null) {
            throw $fail('createVariant needs "sourceDimensions": the dimensions the page is created from.');
        }
        try {
            $nodeAggregateId = NodeAggregateId::fromString($nodeId);
        } catch (\InvalidArgumentException $e) {
            throw $fail(sprintf('Node identifier "%s" is not a valid node aggregate id', $nodeId));
        }

        $sourceNode = $sourceSubgraph->findNodeById($nodeAggregateId);
        if ($sourceNode === null) {
            throw $fail(sprintf(
                'Node "%s" does not exist in the source dimensions (%s). Pass "sourceDimensions" naming dimensions in which the page exists.',
                $nodeId,
                $sourceSubgraph->getDimensionSpacePoint()->toJson()
            ));
        }
        if ($contentRepository->getNodeTypeManager()->getNodeType($sourceNode->nodeTypeName)?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT) !== true) {
            throw $fail(sprintf('Node "%s" is not a page. createVariant creates pages (document nodes) in another dimension.', $nodeId));
        }

        $targetDimensionSpacePoint = $subgraph->getDimensionSpacePoint();
        $nodesToVary = [];
        $createdParentVariants = [];
        $targetNode = $subgraph->findNodeById($nodeAggregateId);
        if ($targetNode !== null) {
            if ($targetNode->originDimensionSpacePoint->toDimensionSpacePoint()->equals($targetDimensionSpacePoint)) {
                throw $fail(sprintf('Node "%s" already has its own variant in the requested dimensions. Change it with updateNode.', $nodeId));
            }
            if (!$targetNode->originDimensionSpacePoint->equals($sourceNode->originDimensionSpacePoint)) {
                throw $fail(sprintf(
                    'Node "%s" is shown in the requested dimensions through a dimension fallback from %s, and its variant is created from there. Pass these as "sourceDimensions".',
                    $nodeId,
                    $targetNode->originDimensionSpacePoint->toJson()
                ));
            }
            $nodesToVary[] = $targetNode;
            if ($patch->shouldCopyContent()) {
                foreach ($this->findContentToVary($targetNode->aggregateId, $subgraph) as $contentNode) {
                    if (!$contentNode->originDimensionSpacePoint->toDimensionSpacePoint()->equals($targetDimensionSpacePoint)) {
                        $nodesToVary[] = $contentNode;
                    }
                }
            }
            // A variant replaces the fallback in the requested dimensions and keeps the subtree tags it had there
            $tagSources = $nodesToVary;
        } else {
            $missingNodeIds = [];
            $closestExistingAncestor = null;
            $currentNodeId = $nodeAggregateId;
            while ($currentNodeId !== null && ($closestExistingAncestor = $subgraph->findNodeById($currentNodeId)) === null) {
                $missingNodeIds[] = $currentNodeId;
                $currentNodeId = $sourceSubgraph->findParentNode($currentNodeId)?->aggregateId;
            }
            foreach (array_reverse($missingNodeIds) as $missingNodeId) {
                $missingNode = $sourceSubgraph->findNodeById($missingNodeId);
                if ($missingNode === null) {
                    throw $fail(sprintf('Node "%s" was not found in the source dimensions', $missingNodeId->value));
                }
                $nodesToVary[] = $missingNode;
                if (!$missingNodeId->equals($nodeAggregateId)) {
                    $createdParentVariants[] = $missingNodeId->value;
                }
                if ($patch->shouldCopyContent()) {
                    $nodesToVary = [...$nodesToVary, ...$this->findContentToVary($missingNodeId, $sourceSubgraph)];
                }
            }
            // A new variant inherits the subtree tags of its parent in the requested dimensions
            $tagSources = $closestExistingAncestor === null ? [] : array_fill(0, count($nodesToVary), $closestExistingAncestor);
        }

        if (!$this->securityContext->areAuthorizationChecksDisabled()) {
            foreach ($nodesToVary as $position => $nodeToVary) {
                // What the content repository checks when it handles CreateNodeVariant
                $sourceOriginNode = $contentRepository->getContentGraph($nodeToVary->workspaceName)
                    ->getSubgraph($nodeToVary->originDimensionSpacePoint->toDimensionSpacePoint(), VisibilityConstraints::createEmpty())
                    ->findNodeById($nodeToVary->aggregateId);
                if ($sourceOriginNode === null || !$this->nodeWritePermissionGuard->mayEdit($sourceOriginNode)) {
                    throw $fail(NodeWritePermissionGuard::describeRefusal(sprintf(
                        'the editor may not edit node "%s" in %s, so its variant cannot be created from there',
                        $nodeToVary->aggregateId->value,
                        $nodeToVary->originDimensionSpacePoint->toJson()
                    )));
                }
                if (isset($tagSources[$position]) && !$this->nodeWritePermissionGuard->mayEdit($tagSources[$position])) {
                    throw $fail(NodeWritePermissionGuard::describeRefusal(sprintf(
                        'the editor could not edit the variant of node "%s" in %s, so it is not created',
                        $nodeToVary->aggregateId->value,
                        $targetDimensionSpacePoint->toJson()
                    )));
                }
            }
        }

        return [
            'nodesToVary' => $nodesToVary,
            'createdParentVariants' => $createdParentVariants,
        ];
    }

    /**
     * The non-tethered content below a page, like NodesController::createNodeVariantsForChildNodes() of
     * Neos: tethered nodes are varied together with their parent.
     *
     * @return array<int, Node>
     */
    private function findContentToVary(NodeAggregateId $parentNodeAggregateId, ContentSubgraphInterface $subgraph): array
    {
        $contentNodes = [];
        foreach ($subgraph->findChildNodes($parentNodeAggregateId, FindChildNodesFilter::create(nodeTypes: '!' . NodeTypeNameFactory::NAME_DOCUMENT)) as $childNode) {
            if ($childNode->classification->isRegular()) {
                $contentNodes[] = $childNode;
            }
            $contentNodes = [...$contentNodes, ...$this->findContentToVary($childNode->aggregateId, $subgraph)];
        }

        return $contentNodes;
    }

    /**
     * Execute a deleteNode patch.
     *
     * @param DeleteNodePatch $patch
     * @param int $index
     * @param ContentRepository $contentRepository
     * @param ContentSubgraphInterface $subgraph
     * @return string The node's identifier
     * @throws PatchFailedException
     */
    private function executeDeleteNode(DeleteNodePatch $patch, int $index, ContentRepository $contentRepository, ContentSubgraphInterface $subgraph): string
    {
        $node = null;
        try {
            $node = $this->resolveAnchor($patch->getNodeId(), $index, 'deleteNode', $subgraph);

            $this->rememberChangedDocumentOf($node->aggregateId, $subgraph);
            $this->rememberDocumentsBelow($node->aggregateId, $subgraph);
            // A soft removal like "Delete" in the Neos UI (Remove): the editor publishes or discards it with the page
            $contentRepository->handle(TagSubtree::create(
                $subgraph->getWorkspaceName(),
                $node->aggregateId,
                $subgraph->getDimensionSpacePoint(),
                NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
                NeosSubtreeTag::removed()
            ));

            return $node->aggregateId->value;
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PatchFailedException(
                sprintf('Failed to delete %s: %s', $this->describeAnchor($patch->getNodeId(), $node), $e->getMessage()),
                $index,
                'deleteNode',
                $patch->getNodeId(),
                $e
            );
        }
    }

    /**
     * Resolve a node id string (plain NodeAggregateId or NodeAddress JSON) to a node
     * in the given subgraph, throwing PatchFailedException if it cannot be found.
     *
     * @param string $nodeId
     * @param int $index
     * @param string $operation
     * @param ContentSubgraphInterface $subgraph
     * @return Node
     * @throws PatchFailedException
     */
    private function requireNode(string $nodeId, int $index, string $operation, ContentSubgraphInterface $subgraph): Node
    {
        try {
            $nodeAggregateId = str_starts_with(ltrim($nodeId), '{')
                ? NodeAddress::fromJsonString($nodeId)->aggregateId
                : NodeAggregateId::fromString($nodeId);
        } catch (\Throwable $e) {
            throw new PatchFailedException(
                sprintf('Node identifier "%s" is not a valid node aggregate id or node address', $nodeId),
                $index,
                $operation,
                $nodeId,
                $e
            );
        }
        $node = $subgraph->findNodeById($nodeAggregateId);
        if ($node === null) {
            throw new PatchFailedException(
                sprintf('Node "%s" not found', $nodeId),
                $index,
                $operation,
                $nodeId
            );
        }

        return $node;
    }

    /**
     * Extract the legacy "_hidden" flag from the properties array and strip all other
     * internal (underscore-prefixed) properties, which cannot be written in Neos 9.
     *
     * @param array<string, mixed> $properties Passed by reference, internal properties are removed
     * @return bool|null The value of "_hidden" if it was set, null otherwise
     */
    private function extractHiddenFlag(array &$properties): ?bool
    {
        $hidden = null;
        if (array_key_exists('_hidden', $properties)) {
            $hidden = (bool)$properties['_hidden'];
        }
        foreach (array_keys($properties) as $propertyName) {
            if (str_starts_with((string)$propertyName, '_')) {
                // NOTE (Neos 9 migration decision): internal properties other than "_hidden"
                // (e.g. "_name", "_nodeType") are silently ignored now.
                unset($properties[$propertyName]);
            }
        }

        return $hidden;
    }

    /**
     * Build a SetNodeReferences command for the given processed references, if any.
     *
     * @param WorkspaceName $workspaceName
     * @param NodeAggregateId $nodeAggregateId
     * @param OriginDimensionSpacePoint $originDimensionSpacePoint
     * @param array<string, \Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds> $references
     * @return SetNodeReferences|null
     */
    private function createReferencesCommand(
        WorkspaceName $workspaceName,
        NodeAggregateId $nodeAggregateId,
        OriginDimensionSpacePoint $originDimensionSpacePoint,
        array $references
    ): ?SetNodeReferences {
        $referencesForName = [];
        foreach ($references as $name => $nodeAggregateIds) {
            $referencesForName[] = NodeReferencesForName::fromTargets(
                ReferenceName::fromString($name),
                $nodeAggregateIds
            );
        }

        return empty($referencesForName)
            ? null
            : SetNodeReferences::create(
                $workspaceName,
                $nodeAggregateId,
                $originDimensionSpacePoint,
                NodeReferencesToWrite::create(...$referencesForName)
            );
    }

    /**
     * Throw a PatchFailedException for the first processing error, if any.
     *
     * @throws PatchFailedException
     */
    private function throwOnProcessingErrors(ProcessingErrors $processingErrors, int $index, string $operation, ?string $nodeId): void
    {
        if ($processingErrors->hasError()) {
            $firstError = $processingErrors->first();
            if ($firstError !== null) {
                throw new PatchFailedException(
                    $firstError->toMessage(),
                    $index,
                    $operation,
                    $nodeId
                );
            }
        }
    }
}
