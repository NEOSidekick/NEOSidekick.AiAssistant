<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Media\Domain\Model\Asset;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * Service to extract raw node tree data from Neos.
 *
 * This service traverses a node tree starting from a given node and extracts
 * all relevant data including properties and children. The output uses the
 * unified children model:
 * - Nodes that ARE ContentCollections use '_self' slot
 * - Nodes with named childNodes have those as named slots
 * - Nodes with no children have an empty children object
 *
 * @Flow\Scope("singleton")
 */
class NodeTreeExtractor
{
    /**
     * The NodeType name for ContentCollection which indicates the node itself is a collection.
     */
    private const CONTENT_COLLECTION_TYPE = 'Neos.Neos:ContentCollection';

    /**
     * Default maximum depth for tree extraction to prevent stack overflow.
     */
    private const DEFAULT_MAX_DEPTH = 50;

    #[Flow\Inject]
    protected \Neos\ContentRepositoryRegistry\ContentRepositoryRegistry $contentRepositoryRegistry;
    #[\Neos\Flow\Annotations\Inject]
    protected \NEOSidekick\AiAssistant\Service\ContentRepositoryProvider $contentRepositoryProvider;

    /**
     * Extract the node tree starting from a given node.
     *
     * @param string $nodeId The node aggregate identifier to start from
     * @param string $workspace The workspace name
     * @param array $dimensions The dimension values (e.g., ['language' => ['de']])
     * @param int|null $maxDepth Maximum depth for tree extraction (null uses default, prevents stack overflow)
     * @return array{generatedAt: string, workspace: string, dimensions: array, rootNode: array}
     * @throws \InvalidArgumentException When node is not found
     */
    public function extract(string $nodeId, string $workspace, array $dimensions, ?int $maxDepth = null): array
    {
        $contentRepository = $this->contentRepositoryProvider->getContentRepository();
        $subgraph = $contentRepository->getContentSubgraph(
            WorkspaceName::fromString($workspace),
            $this->resolveDimensionSpacePoint($contentRepository, $dimensions)
        );
        $node = $subgraph->findNodeById(NodeAggregateId::fromString($nodeId));

        if ($node === null) {
            throw new \InvalidArgumentException(
                sprintf('Node with identifier "%s" not found in workspace "%s"', $nodeId, $workspace),
                1735660000
            );
        }

        $effectiveMaxDepth = $maxDepth ?? self::DEFAULT_MAX_DEPTH;

        return [
            'generatedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'workspace' => $workspace,
            'dimensions' => $dimensions,
            'rootNode' => $this->extractNode($node, 0, $effectiveMaxDepth),
        ];
    }

    /**
     * Convert a dimensions array in the legacy context format
     * (['language' => ['de', 'en']] with fallback chains) into
     * DimensionSpacePoint coordinates (one value per dimension, the first of
     * each fallback chain); plain scalar values are accepted as-is.
     *
     * @param array<string, mixed> $dimensions
     * @return array<string, string>
     */
    private function dimensionCoordinatesFromDimensionsArray(array $dimensions): array
    {
        $coordinates = [];
        foreach ($dimensions as $dimensionName => $dimensionValues) {
            if (is_array($dimensionValues)) {
                $firstValue = reset($dimensionValues);
                if (is_string($firstValue)) {
                    $coordinates[$dimensionName] = $firstValue;
                }
            } elseif (is_string($dimensionValues)) {
                $coordinates[$dimensionName] = $dimensionValues;
            }
        }

        return $coordinates;
    }

    /**
     * The controller defaults to no dimensions; on a dimensioned content repository an empty
     * dimension space point matches nothing, so fall back to the most general dimension space
     * point — same pattern as {@see DocumentNodeListExtractor} and {@see SearchNodesExtractor}.
     */
    private function resolveDimensionSpacePoint(ContentRepository $contentRepository, array $dimensions): DimensionSpacePoint
    {
        $coordinates = $this->dimensionCoordinatesFromDimensionsArray($dimensions);
        if ($coordinates !== []) {
            return DimensionSpacePoint::fromArray($coordinates);
        }
        $rootGeneralizations = $contentRepository->getVariationGraph()->getRootGeneralizations();
        return $rootGeneralizations !== [] ? reset($rootGeneralizations) : DimensionSpacePoint::createWithoutDimensions();
    }

    /**
     * Extract data for a single node including its children.
     *
     * @param Node $node The node to extract
     * @param int $currentDepth Current recursion depth
     * @param int $maxDepth Maximum allowed depth
     * @return array{id: string, nodeType: string, properties: array, children: array}
     */
    private function extractNode(Node $node, int $currentDepth, int $maxDepth): array
    {
        return [
            'id' => $node->aggregateId->value,
            'nodeType' => $node->nodeTypeName->value,
            'properties' => $this->extractProperties($node),
            'children' => $this->extractChildren($node, $currentDepth, $maxDepth),
        ];
    }

    /**
     * Extract properties from a node, filtering internal properties.
     *
     * Excludes properties starting with underscore (except _hidden),
     * and serializes assets appropriately.
     *
     * @return array<string, mixed>
     */
    private function extractProperties(Node $node): array
    {
        $properties = $node->properties;
        $result = [];

        foreach ($properties as $propertyName => $propertyValue) {
            // Filter internal properties (same logic as TypeScriptGenerator)
            if (!$this->shouldIncludeProperty($propertyName)) {
                continue;
            }

            // Serialize the property value
            $result[$propertyName] = $this->serializePropertyValue($propertyValue);
        }

        // `_hidden` is the node's visibility flag, not a stored property: report the flag itself
        unset($result['_hidden']);
        if ($node->tags->withoutInherited()->contain(NeosSubtreeTag::disabled())) {
            $result['_hidden'] = true;
        }

        return $result;
    }

    /**
     * Determine if a property should be included in the output.
     *
     * Internal properties (starting with underscore) are excluded,
     * except for _hidden which is user-editable.
     */
    private function shouldIncludeProperty(string $propertyName): bool
    {
        if (str_starts_with($propertyName, '_')) {
            return $propertyName === '_hidden';
        }
        return true;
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
        // Handle assets (includes Image, which extends Asset)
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
     * Extract children from a node using the unified children model.
     *
     * Returns an object with named slots:
     * - '_self' slot if the node IS a ContentCollection
     * - Named slots for each configured childNode
     *
     * @param Node $node The node to extract children from
     * @param int $currentDepth Current recursion depth
     * @param int $maxDepth Maximum allowed depth
     * @return array<string, array{allowedTypes: array<string>, nodes: array}>
     */
    private function extractChildren(Node $node, int $currentDepth, int $maxDepth): array
    {
        // Prevent stack overflow on deeply nested trees
        if ($currentDepth >= $maxDepth) {
            return [];
        }
        $contentRepository = $this->contentRepositoryRegistry->get($node->contentRepositoryId);

        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        if ($nodeType === null) {
            return [];
        }
        $subgraph = $this->contentRepositoryRegistry->subgraphForNode($node);
        $children = [];

        // Check if node IS a ContentCollection (gets _self slot)
        if ($nodeType->isOfType(self::CONTENT_COLLECTION_TYPE)) {
            $allowedTypes = $this->extractAllowedTypesFromConstraints(
                $nodeType->getConfiguration('constraints.nodeTypes') ?? []
            );

            // Get all direct child nodes (the content inside this collection)
            $childNodes = $subgraph->findChildNodes($node->aggregateId, FindChildNodesFilter::create());
            $serializedChildren = [];
            foreach ($childNodes as $childNode) {
                // Skip auto-created child nodes (those are handled via named slots)
                if ($this->isAutoCreatedChildNode($childNode, $nodeType)) {
                    continue;
                }
                $serializedChildren[] = $this->extractNode($childNode, $currentDepth + 1, $maxDepth);
            }

            $children['_self'] = [
                'allowedTypes' => $allowedTypes,
                'nodes' => $serializedChildren,
            ];
        }

        // Handle named childNodes (auto-created slots like 'main', 'fields', etc.)
        // These are typically ContentCollection nodes with their own UUIDs
        $childNodesConfig = $nodeType->getConfiguration('childNodes') ?? [];
        foreach ($childNodesConfig as $childNodeName => $childNodeConfig) {
            $childNode = $subgraph->findNodeByPath(NodeName::fromString((string)$childNodeName), $node->aggregateId);
            if ($childNode === null) {
                continue;
            }

            $allowedTypes = $this->resolveChildNodeAllowedTypes($childNodeConfig);

            // Get the content inside this named slot
            $slotChildren = $subgraph->findChildNodes($childNode->aggregateId, FindChildNodesFilter::create());
            $serializedSlotChildren = [];
            foreach ($slotChildren as $slotChild) {
                $serializedSlotChildren[] = $this->extractNode($slotChild, $currentDepth + 1, $maxDepth);
            }

            // Include the ContentCollection node's id and nodeType
            // so it can be represented as a proper node in JSX
            $children[$childNodeName] = [
                'id' => $childNode->aggregateId->value,
                'nodeType' => $childNode->nodeTypeName->value,
                'allowedTypes' => $allowedTypes,
                'nodes' => $serializedSlotChildren,
            ];
        }

        return $children;
    }

    /**
     * Check if a child node is an auto-created named childNode.
     *
     * Auto-created childNodes are configured in the NodeType's childNodes
     * config and should be handled as named slots, not as _self content.
     */
    private function isAutoCreatedChildNode(Node $childNode, NodeType $parentNodeType): bool
    {
        $childNodesConfig = $parentNodeType->getConfiguration('childNodes') ?? [];
        return $childNode->name !== null && isset($childNodesConfig[$childNode->name->value]);
    }

    /**
     * Resolve allowed types from a childNode configuration.
     *
     * @return array<string>
     */
    private function resolveChildNodeAllowedTypes(array $childNodeConfig): array
    {
        $constraints = $childNodeConfig['constraints']['nodeTypes'] ?? [];
        return $this->extractAllowedTypesFromConstraints($constraints);
    }

    /**
     * Extract allowed types from a constraints configuration.
     *
     * @return array<string>
     */
    private function extractAllowedTypesFromConstraints(array $constraints): array
    {
        $allowedTypes = [];

        foreach ($constraints as $nodeTypeName => $isAllowed) {
            if ($nodeTypeName === '*') {
                continue;
            }
            if ($isAllowed === true) {
                $allowedTypes[] = $nodeTypeName;
            }
        }

        return $allowedTypes;
    }
}
