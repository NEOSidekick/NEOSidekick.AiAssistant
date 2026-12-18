<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\NodeType;
use Neos\ContentRepository\Domain\Repository\NodeDataRepository;
use Neos\ContentRepository\Domain\Service\Context;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\ContentRepository\Domain\Service\NodeTypeManager;
use Neos\ContentRepository\Domain\Utility\NodePaths;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Media\Domain\Model\Asset;
use Neos\Media\Domain\Model\Image;
use Neos\Neos\Domain\Service\SiteService;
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
 * Handles atomic patch operations with validation and rollback support
 * using database transactions.
 */
class NodePatchService
{
    /**
     * More pages to review than this get no review link: the link would exceed what web servers
     * accept as a request line. Pages listed only because they are below a moved or deleted page
     * do not count, since the review link does not name them.
     */
    public const MAX_REVIEW_DOCUMENTS = 20;

    /**
     * @Flow\Inject
     * @var EntityManagerInterface
     */
    protected $entityManager;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var NodeDataRepository
     */
    protected $nodeDataRepository;

    /**
     * @Flow\Inject
     * @var ContextFactoryInterface
     */
    protected $contextFactory;

    /**
     * @Flow\Inject
     * @var NodeTypeManager
     */
    protected $nodeTypeManager;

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
     * @var ContentDimensionResolver
     */
    protected $contentDimensionResolver;

    /**
     * @Flow\Inject
     * @var NodeWritePermissionGuard
     */
    protected $nodeWritePermissionGuard;

    /**
     * Nodes created by the batch currently being executed, keyed by the `ref` their createNode patch declared.
     * Anchors (`positionRelativeToNodeId`, `nodeId`, `targetNodeId`) of the form `$<ref>` and
     * `$<ref>/<childName>` are resolved through this map before the context is asked.
     *
     * @var array<string, NodeInterface>
     */
    private array $refNodes = [];

    /**
     * The context createVariant patches of the current batch create their variants from.
     */
    private ?Context $sourceContext = null;

    /**
     * Identifiers of the documents (pages) the batch currently being executed changes, in the
     * order they were first changed. Callers use them to refresh what shows these documents.
     *
     * @var array<string, true>
     */
    private array $changedDocumentNodeIds = [];

    /**
     * Identifiers of the documents the batch changed in their own right: every entry of
     * $changedDocumentNodeIds except the pages that are there only because they are below a moved
     * or deleted page. Only these are named in the review link; the review (NEOSidekick.WorkspaceReview)
     * adds the pages below a moved or deleted page itself, so naming them would only make a large
     * move exceed MAX_REVIEW_DOCUMENTS.
     *
     * @var array<string, true>
     */
    private array $reviewDocumentNodeIds = [];

    /**
     * Apply a batch of patches to the content repository.
     *
     * All patches are executed within a database transaction. If any patch
     * fails, all changes are rolled back and discarded.
     *
     * @param array<int, array<string, mixed>> $patchesData Raw patch data from API request
     * @param string $workspace The workspace name to apply patches in
     * @param array<string, array<int, string>> $dimensions Content dimensions, as the caller named them
     * @param array<string, array<int, string>> $sourceDimensions Content dimensions createVariant patches create their variants from
     * @return PatchResult
     */
    public function applyPatches(array $patchesData, string $workspace, array $dimensions, array $sourceDimensions = []): PatchResult
    {
        // Nothing is written into dimensions the site does not have, or into a language that is
        // re-translated automatically. Checked here and not in the controller, so it holds for
        // every caller.
        try {
            $dimensions = $this->contentDimensionResolver->resolve($dimensions);
            if ($sourceDimensions !== []) {
                $sourceDimensions = $this->contentDimensionResolver->resolve($sourceDimensions, 'sourceDimensions');
            }
        } catch (InvalidContentDimensionsException $e) {
            return PatchResult::failure(new PatchError($e->getMessage(), 0, 'batch'), false);
        }
        $syncPresetWriteRefusal = $this->contentDimensionResolver->findSyncPresetWriteRefusal($dimensions);
        if ($syncPresetWriteRefusal !== null) {
            return PatchResult::failure(new PatchError($syncPresetWriteRefusal, 0, 'batch'), false);
        }

        // Parse patches from raw data
        $patches = [];
        foreach ($patchesData as $index => $patchData) {
            try {
                $patches[] = AbstractPatch::fromArray($patchData);
            } catch (\InvalidArgumentException $e) {
                return PatchResult::failure(
                    new PatchError($e->getMessage(), $index, 'unknown'),
                    false
                );
            }
        }

        // Create content context for the workspace and dimensions
        $context = $this->createContext($workspace, $dimensions);
        $this->sourceContext = $sourceDimensions === [] ? null : $this->createContext($workspace, $sourceDimensions);

        // Pre-validate all patches before starting the transaction
        try {
            $this->patchValidator->validatePatches($patches, $context);
        } catch (PatchFailedException $e) {
            return PatchResult::failure(
                new PatchError($e->getMessage(), $e->getPatchIndex(), $e->getOperation(), $e->getNodeId(), $e->getErrorCode()),
                false
            );
        }

        // Execute patches within a transaction
        $this->entityManager->beginTransaction();
        $this->refNodes = [];
        $this->changedDocumentNodeIds = [];
        $this->reviewDocumentNodeIds = [];
        $results = [];
        // Track current patch index for error reporting in case of unexpected exceptions
        $currentIndex = 0;

        try {
            foreach ($patches as $index => $patch) {
                $currentIndex = $index;
                $patchResult = $this->executePatch($patch, $index, $context);
                $results[] = $patchResult;
            }

            // Looked up before the commit: a failure after it would report a committed batch as rolled back.
            $reviewDocumentContextPaths = $this->resolveReviewDocumentContextPaths($context, $workspace, $dimensions);

            // Flush changes to database and commit the transaction
            // Note: flush() executes SQL for pending changes; commit() finalizes the transaction
            $this->entityManager->flush();
            $this->entityManager->commit();

            return PatchResult::success($results, array_keys($this->changedDocumentNodeIds), $reviewDocumentContextPaths);
        } catch (PatchFailedException $e) {
            $this->rollbackAndDiscardPendingChanges();

            return PatchResult::failure(
                new PatchError($e->getMessage(), $e->getPatchIndex(), $e->getOperation(), $e->getNodeId(), $e->getErrorCode()),
                true
            );
        } catch (\Exception $e) {
            $this->rollbackAndDiscardPendingChanges();

            return PatchResult::failure(
                new PatchError($e->getMessage(), $currentIndex, 'unknown'),
                true
            );
        } finally {
            $this->refNodes = [];
            $this->changedDocumentNodeIds = [];
            $this->reviewDocumentNodeIds = [];
        }
    }

    /**
     * Remember the document the node belongs to: the node itself if it is a document, else its
     * closest document ancestor. The batch changes it in its own right, so the review link names it.
     */
    private function rememberChangedDocumentOf(?NodeInterface $node): void
    {
        while ($node !== null) {
            if ($node->getNodeType()->isOfType('Neos.Neos:Document')) {
                $this->rememberChangedDocument($node->getIdentifier());
                return;
            }
            $node = $node->getParent();
        }
    }

    /**
     * Remember a document the batch changes in its own right: it is reported and named in the
     * review link.
     */
    private function rememberChangedDocument(string $documentNodeId): void
    {
        $this->changedDocumentNodeIds[$documentNodeId] = true;
        $this->reviewDocumentNodeIds[$documentNodeId] = true;
    }

    /**
     * Remember the pages below a page that is deleted or moved: their addresses change with it,
     * or they are gone. Content nodes have no pages below them.
     *
     * They are reported as changed, but not named in the review link: the review adds the pages
     * below a moved or deleted page itself. A page below that the batch also changes in its own
     * right is named all the same, through {@see rememberChangedDocumentOf()}.
     */
    private function rememberDocumentsBelow(NodeInterface $node): void
    {
        if (!$node->getNodeType()->isOfType('Neos.Neos:Document')) {
            return;
        }
        foreach ($node->getChildNodes('Neos.Neos:Document') as $childNode) {
            $this->changedDocumentNodeIds[$childNode->getIdentifier()] = true;
            $this->rememberDocumentsBelow($childNode);
        }
    }

    /**
     * The context paths of the pages the batch changed in its own right that still exist, for the
     * review link: the address each page has after the batch, in the workspace and dimensions
     * written in. Pages that were changed only because they are below a moved or deleted page are
     * left out (see {@see rememberDocumentsBelow()}), so a moved page with many pages below it
     * still gets a link.
     *
     * The address is taken from the stored node data, not from the node objects of the context:
     * after a move in dimensions with a fallback chain, the node object of a page below the moved
     * page still returns its old path. A page without node data or with removed node data (a
     * deleted page, or a page below it that the batch also changed) is left out and does not count
     * toward MAX_REVIEW_DOCUMENTS.
     *
     * @param array<string, array<int, string>> $dimensions The resolved dimensions written in
     * @return array<int, string> Empty when no page is left or more than MAX_REVIEW_DOCUMENTS are
     */
    private function resolveReviewDocumentContextPaths(Context $context, string $workspaceName, array $dimensions): array
    {
        $workspace = $context->getWorkspace();
        $contextPaths = [];
        // In the order the pages were first changed, like documentNodeIds.
        foreach (array_keys($this->changedDocumentNodeIds) as $documentNodeId) {
            if (!isset($this->reviewDocumentNodeIds[$documentNodeId])) {
                continue;
            }
            $nodeData = $this->nodeDataRepository->findOneByIdentifier((string)$documentNodeId, $workspace, $dimensions);
            if ($nodeData === null || $nodeData->isRemoved()) {
                continue;
            }
            if (count($contextPaths) === self::MAX_REVIEW_DOCUMENTS) {
                return [];
            }
            $contextPaths[] = NodePaths::generateContextPath($nodeData->getPath(), $workspaceName, $dimensions);
        }

        return $contextPaths;
    }

    /**
     * Resolve an anchor field: `$<ref>` and `$<ref>/<childName>` through the nodes created so far in this
     * batch (the child via {@see NodeInterface::getNode()}, which sees unflushed nodes), anything else through
     * the context as a node identifier.
     */
    private function resolveAnchor(string $anchor, Context $context): ?NodeInterface
    {
        $refAnchor = RefAnchor::fromAnchor($anchor);
        if ($refAnchor === null) {
            return $context->getNodeByIdentifier($anchor);
        }

        $node = $this->refNodes[$refAnchor->getRef()] ?? null;
        if ($node === null || $refAnchor->getChildName() === null) {
            return $node;
        }

        return $node->getNode($refAnchor->getChildName());
    }

    /**
     * How a failure message names the anchor: the id for stored nodes, the alias plus the resolved id for refs.
     */
    private function describeAnchor(string $anchor, ?NodeInterface $resolvedNode): string
    {
        if (!RefAnchor::isAnchor($anchor)) {
            return sprintf('node "%s"', $anchor);
        }
        if ($resolvedNode === null) {
            return sprintf('"%s"', $anchor);
        }

        return sprintf('"%s" (node "%s")', $anchor, $resolvedNode->getIdentifier());
    }

    /**
     * Roll back the failed transaction and forget everything the batch touched.
     *
     * `EntityManager::rollback()` only rolls back the connection. The unit of work would keep the
     * pending inserts (written by Flow's end-of-request persist) and the entities already flushed
     * inside the transaction by `before`/`after` moves (their next update fails with an
     * OptimisticLockException). The node registry is cleared as well, because
     * `NodeDataRepository::$addedNodes` is only reset on persisted-events and would keep
     * answering lookups with nodes that no longer exist.
     */
    private function rollbackAndDiscardPendingChanges(): void
    {
        $this->entityManager->rollback();
        $this->persistenceManager->clearState();
        $this->nodeDataRepository->flushNodeRegistry();
    }

    /**
     * Execute a single patch operation.
     *
     * @param AbstractPatch $patch The patch to execute
     * @param int $index The index of the patch in the batch
     * @param Context $context The content context
     * @return array<string, mixed> The result of the patch operation
     * @throws PatchFailedException
     */
    private function executePatch(AbstractPatch $patch, int $index, Context $context): array
    {
        if ($patch instanceof CreateNodePatch) {
            return $this->executeCreateNode($patch, $index, $context);
        } elseif ($patch instanceof UpdateNodePatch) {
            $nodeId = $this->executeUpdateNode($patch, $index, $context);
            return [
                'index' => $index,
                'operation' => $patch->getOperation(),
                'nodeId' => $nodeId,
            ];
        } elseif ($patch instanceof MoveNodePatch) {
            $nodeId = $this->executeMoveNode($patch, $index, $context);
            return [
                'index' => $index,
                'operation' => $patch->getOperation(),
                'nodeId' => $nodeId,
            ];
        } elseif ($patch instanceof DeleteNodePatch) {
            $nodeId = $this->executeDeleteNode($patch, $index, $context);
            return [
                'index' => $index,
                'operation' => $patch->getOperation(),
                'nodeId' => $nodeId,
            ];
        } elseif ($patch instanceof CreateVariantPatch) {
            return $this->executeCreateVariant($patch, $index, $context);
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
     * @param Context $context
     * @return array<string, mixed> The result with all created node details
     * @throws PatchFailedException
     */
    private function executeCreateNode(CreateNodePatch $patch, int $index, Context $context): array
    {
        $referenceNode = null;
        try {
            $referenceNode = $this->resolveAnchor($patch->getPositionRelativeToNodeId(), $context);
            if ($referenceNode === null) {
                throw new PatchFailedException(
                    sprintf('Reference node "%s" not found', $patch->getPositionRelativeToNodeId()),
                    $index,
                    'createNode',
                    $patch->getPositionRelativeToNodeId()
                );
            }

            $nodeType = $this->nodeTypeManager->getNodeType($patch->getNodeType());

            // Create the node based on position
            if ($patch->getPosition() === 'into') {
                // For 'into', the reference node is the parent
                $nodeName = $this->generateUniqueNodeName($referenceNode, $nodeType);
                $newNode = $referenceNode->createNode($nodeName, $nodeType);
            } else {
                // For 'before' or 'after', the reference node is a sibling
                $actualParent = $referenceNode->getParent();
                if ($actualParent === null) {
                    throw new PatchFailedException(
                        sprintf('Reference node "%s" has no parent', $patch->getPositionRelativeToNodeId()),
                        $index,
                        'createNode',
                        $patch->getPositionRelativeToNodeId()
                    );
                }
                // Generate unique node name for the actual parent (not the reference sibling)
                $nodeName = $this->generateUniqueNodeName($actualParent, $nodeType);
                $newNode = $actualParent->createNode($nodeName, $nodeType);

                // Move to correct position
                if ($patch->getPosition() === 'before') {
                    $newNode->moveBefore($referenceNode);
                } else {
                    $newNode->moveAfter($referenceNode);
                }
            }

            // Normalize and set properties
            // This converts asset objects (with 'identifier' key) to plain identifier strings
            $normalizedProperties = $this->propertyNormalizer->normalizeProperties($patch->getProperties(), $nodeType);
            foreach ($normalizedProperties as $propertyName => $propertyValue) {
                $newNode->setProperty($propertyName, $propertyValue);
            }

            if ($patch->getRef() !== null) {
                $this->refNodes[$patch->getRef()] = $newNode;
            }
            $this->rememberChangedDocumentOf($newNode);

            // Collect information about all created nodes (main node + auto-created children)
            $createdNodes = $this->collectCreatedNodes($newNode, 0);

            return [
                'index' => $index,
                'operation' => 'createNode',
                'nodeId' => $newNode->getIdentifier(),
                'createdNodes' => $createdNodes,
            ];
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Exception $e) {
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
     * @param NodeInterface $node The node to start collecting from
     * @param int $depth The depth relative to the main created node (0 = main node)
     * @return array<int, CreatedNodeInfo>
     */
    private function collectCreatedNodes(NodeInterface $node, int $depth): array
    {
        $createdNodes = [];

        // Add the current node
        $createdNodes[] = new CreatedNodeInfo(
            $node->getIdentifier(),
            $node->getNodeType()->getName(),
            $node->getName(),
            $this->extractNodeProperties($node),
            $depth
        );

        // Recursively collect all child nodes
        foreach ($node->getChildNodes() as $childNode) {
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
     * @param NodeInterface $node
     * @return array<string, mixed>
     */
    private function extractNodeProperties(NodeInterface $node): array
    {
        $properties = $node->getProperties();
        $result = [];

        foreach ($properties as $propertyName => $propertyValue) {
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
     * @param Context $context
     * @return string The node's identifier
     * @throws PatchFailedException
     */
    private function executeUpdateNode(UpdateNodePatch $patch, int $index, Context $context): string
    {
        $node = null;
        try {
            $node = $this->resolveAnchor($patch->getNodeId(), $context);
            if ($node === null) {
                throw new PatchFailedException(
                    sprintf('Node "%s" not found', $patch->getNodeId()),
                    $index,
                    'updateNode',
                    $patch->getNodeId()
                );
            }

            // Writing to a fallback node would materialize a variant (implicit copy-on-write),
            // permanently detaching the page from its fallback chain. Variant creation must
            // remain an explicit editor decision in the Neos UI.
            if (DimensionFallbackDetector::isDimensionFallback($node)) {
                throw new PatchFailedException(
                    sprintf('Node "%s" is a dimension fallback in the requested dimensions and cannot be edited. Create the variant in the Neos UI first.', $patch->getNodeId()),
                    $index,
                    'updateNode',
                    $patch->getNodeId()
                );
            }

            // `_hidden` is the node's visibility flag, not a property declared in the NodeType
            $properties = $patch->getProperties();
            if (array_key_exists('_hidden', $properties)) {
                $node->setHidden((bool)$properties['_hidden']);
                unset($properties['_hidden']);
            }

            // Normalize and update properties
            // This converts asset objects (with 'identifier' key) to plain identifier strings
            $normalizedProperties = $this->propertyNormalizer->normalizeProperties($properties, $node->getNodeType());
            foreach ($normalizedProperties as $propertyName => $propertyValue) {
                $node->setProperty($propertyName, $propertyValue);
            }
            $this->rememberChangedDocumentOf($node);

            return $node->getIdentifier();
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Exception $e) {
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
     * @param Context $context
     * @return string The node's identifier
     * @throws PatchFailedException
     */
    private function executeMoveNode(MoveNodePatch $patch, int $index, Context $context): string
    {
        $node = null;
        try {
            $node = $this->resolveAnchor($patch->getNodeId(), $context);
            if ($node === null) {
                throw new PatchFailedException(
                    sprintf('Node "%s" not found', $patch->getNodeId()),
                    $index,
                    'moveNode',
                    $patch->getNodeId()
                );
            }

            $targetNode = $this->resolveAnchor($patch->getTargetNodeId(), $context);
            if ($targetNode === null) {
                throw new PatchFailedException(
                    sprintf('Target node "%s" not found', $patch->getTargetNodeId()),
                    $index,
                    'moveNode',
                    $patch->getNodeId()
                );
            }

            $newParentNode = $patch->getPosition() === 'into' ? $targetNode : $targetNode->getParent();

            // Neos has no privilege for moves, so the editor's rights are checked here. This is done at
            // execution, where nodes created earlier in the batch exist and can be judged as well.
            $refusal = $newParentNode === null ? null : $this->nodeWritePermissionGuard->findMoveRefusal($node, $newParentNode);
            if ($refusal !== null) {
                throw new PatchFailedException($this->describePermissionRefusal($refusal), $index, 'moveNode', $patch->getNodeId());
            }

            // The validator judged this move against the tree before the batch. Earlier patches may
            // have moved the anchor, so only here is it certain whether the node gets a new parent -
            // which would move its dimension-fallback children in the dimension they are shown from.
            if (
                !$node->getNodeType()->isOfType('Neos.Neos:Document')
                && $newParentNode?->getIdentifier() !== $node->getParent()?->getIdentifier()
            ) {
                $fallbackDescendant = DimensionFallbackDetector::findFallbackDescendant($node);
                if ($fallbackDescendant !== null) {
                    throw new PatchFailedException(
                        sprintf(
                            'Not applied, because this change would affect other content dimensions: "%s" contains dimension '
                            . 'fallbacks such as "%s", shown from %s, which would be moved there as well. Resend the batch without it.',
                            $node->getIdentifier(),
                            $fallbackDescendant->getIdentifier(),
                            $this->describeDimensions($fallbackDescendant->getNodeData()->getDimensionValues())
                        ),
                        $index,
                        'moveNode',
                        $patch->getNodeId()
                    );
                }
            }

            // The document the node leaves changes as well as the one it moves to. A moved page
            // takes the pages below it along; those are reported but not named in the review link.
            $this->rememberChangedDocumentOf($node);
            $this->rememberDocumentsBelow($node);

            // Execute move based on position
            switch ($patch->getPosition()) {
                case 'into':
                    $node->moveInto($targetNode);
                    break;
                case 'before':
                    $node->moveBefore($targetNode);
                    break;
                case 'after':
                    $node->moveAfter($targetNode);
                    break;
            }
            $this->rememberChangedDocumentOf($node);

            return $node->getIdentifier();
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Exception $e) {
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
    private function executeCreateVariant(CreateVariantPatch $patch, int $index, Context $context): array
    {
        $nodeId = $patch->getNodeId();
        $fail = static fn(string $message): PatchFailedException => new PatchFailedException($message, $index, 'createVariant', $nodeId);

        if ($this->sourceContext === null) {
            throw $fail('createVariant needs "sourceDimensions": the dimensions the page is created from.');
        }

        $sourceNode = $this->sourceContext->getNodeByIdentifier($nodeId);
        if ($sourceNode === null) {
            throw $fail(sprintf(
                'Node "%s" does not exist in the source dimensions (%s). Pass "sourceDimensions" naming dimensions in which the page exists.',
                $nodeId,
                $this->describeDimensions($this->sourceContext->getDimensions())
            ));
        }
        if (!$sourceNode->getNodeType()->isOfType('Neos.Neos:Document')) {
            throw $fail(sprintf('Node "%s" is not a page. createVariant creates pages (document nodes) in another dimension.', $nodeId));
        }

        $existingNode = $context->getNodeByIdentifier($nodeId);
        if ($existingNode !== null && !DimensionFallbackDetector::isDimensionFallback($existingNode)) {
            throw $fail(sprintf('Node "%s" already has its own variant in the requested dimensions. Change it with updateNode.', $nodeId));
        }

        // Neos has no privilege for creating a variant. It only refuses one where creating it happens to
        // call a checked setter (the URI path segment of a page), which surfaces as an AccessDeniedException.
        $variantRefusal = $this->describePermissionRefusal(sprintf(
            'the editor may not edit page "%s", or a parent page that has no variant there yet, in the requested dimensions (%s)',
            $nodeId,
            $this->describeDimensions($context->getDimensions())
        ));

        try {
            // Same steps as Neos\Neos\Controller\Service\NodesController::adoptNodeAndParents()
            $variantNode = $context->adoptNode($sourceNode, $patch->shouldCopyContent());
            // The rule itself, independent of what the setters above checked: the editor must be
            // able to edit the variant the agent creates for them.
            if (!$this->nodeWritePermissionGuard->mayEdit($variantNode)) {
                throw $fail($variantRefusal);
            }
            $createdParentVariants = [];
            $parentNode = $sourceNode;
            while ($parentNode = $parentNode->getParent()) {
                $isVisibleInContext = $context->getNodeByIdentifier($parentNode->getIdentifier()) !== null;
                if ($parentNode->getPath() !== '/' && $parentNode->getPath() !== SiteService::SITES_ROOT_PATH && !$isVisibleInContext) {
                    $context->adoptNode($parentNode, $patch->shouldCopyContent());
                    $createdParentVariants[] = $parentNode->getIdentifier();
                }
            }
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (AccessDeniedException $e) {
            throw $fail($variantRefusal);
        } catch (\Exception $e) {
            throw new PatchFailedException(sprintf('Failed to create the variant of "%s": %s', $nodeId, $e->getMessage()), $index, 'createVariant', $nodeId, $e);
        }
        $this->rememberChangedDocumentOf($variantNode);
        foreach ($createdParentVariants as $createdParentVariant) {
            $this->rememberChangedDocument($createdParentVariant);
        }

        return [
            'index' => $index,
            'operation' => $patch->getOperation(),
            'nodeId' => $nodeId,
            ...($createdParentVariants === [] ? [] : ['createdParentVariants' => $createdParentVariants]),
        ];
    }

    /**
     * The failure message for a change the editor's Neos permissions do not allow. It tells the
     * agent that resending cannot help, unlike a refusal caused by the batch itself.
     */
    private function describePermissionRefusal(string $reason): string
    {
        return sprintf(
            'Not applied, because the Neos permissions of the editor do not allow it: %s. '
            . 'Do not retry this change; tell the editor that their permissions do not cover it.',
            $reason
        );
    }

    /**
     * @param array<string, array<int, string>> $dimensions
     */
    private function describeDimensions(array $dimensions): string
    {
        $parts = [];
        foreach ($dimensions as $dimensionName => $values) {
            $parts[] = $dimensionName . '=' . implode(',', $values);
        }

        return implode(' and ', $parts);
    }

    /**
     * Execute a deleteNode patch.
     *
     * @param DeleteNodePatch $patch
     * @param int $index
     * @param Context $context
     * @return string The node's identifier
     * @throws PatchFailedException
     */
    private function executeDeleteNode(DeleteNodePatch $patch, int $index, Context $context): string
    {
        $node = null;
        try {
            $node = $this->resolveAnchor($patch->getNodeId(), $context);
            if ($node === null) {
                throw new PatchFailedException(
                    sprintf('Node "%s" not found', $patch->getNodeId()),
                    $index,
                    'deleteNode',
                    $patch->getNodeId()
                );
            }

            $nodeId = $node->getIdentifier();
            $this->rememberChangedDocumentOf($node);
            $this->rememberDocumentsBelow($node);
            $node->remove();

            return $nodeId;
        } catch (PatchFailedException $e) {
            throw $e;
        } catch (\Exception $e) {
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
     * Create a content context for the given workspace and dimensions.
     *
     * @param string $workspace
     * @param array<string, array<int, string>> $dimensions
     * @return Context
     */
    private function createContext(string $workspace, array $dimensions): Context
    {
        $contextProperties = [
            'workspaceName' => $workspace,
            'invisibleContentShown' => true,
            'removedContentShown' => false,
            'inaccessibleContentShown' => true,
        ];

        if (!empty($dimensions)) {
            $contextProperties['dimensions'] = $dimensions;
            // Use the first value of each dimension as target dimension
            // Skip dimensions with empty value arrays to avoid reset() returning false
            $targetDimensions = [];
            foreach ($dimensions as $dimensionName => $dimensionValues) {
                if (!empty($dimensionValues)) {
                    $targetDimensions[$dimensionName] = reset($dimensionValues);
                }
            }
            $contextProperties['targetDimensions'] = $targetDimensions;
        }

        return $this->contextFactory->create($contextProperties);
    }

    /**
     * Generate a unique node name based on the node type.
     *
     * @param NodeInterface $parentNode
     * @param NodeType $nodeType
     * @return string
     */
    private function generateUniqueNodeName(NodeInterface $parentNode, NodeType $nodeType): string
    {
        // Create a base name from the node type (e.g., "CodeQ.Site:Content.Text" -> "text")
        $nodeTypeParts = explode(':', $nodeType->getName());
        $shortName = end($nodeTypeParts);
        $shortNameParts = explode('.', $shortName);
        $baseName = strtolower(end($shortNameParts));

        // Append a unique suffix
        $uniqueName = $baseName . '-' . substr(uniqid(), -8);

        // Ensure uniqueness by checking if name already exists
        $counter = 0;
        $name = $uniqueName;
        while ($parentNode->getNode($name) !== null) {
            $counter++;
            $name = $uniqueName . '-' . $counter;
        }

        return $name;
    }
}
