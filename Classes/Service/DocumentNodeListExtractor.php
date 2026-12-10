<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSubtreeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\Subtree;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use NEOSidekick\AiAssistant\Exception\InvalidContentDimensionsException;
use NEOSidekick\AiAssistant\Service\Traits\NodeTimestampExtractionTrait;
use NEOSidekick\AiAssistant\Service\Traits\PropertyExtractionTrait;
use Psr\Log\LoggerInterface;

/**
 * Service to extract document node list from Neos.
 *
 * Traverses the document tree and extracts minimal data needed
 * for LLM agents to discover and navigate pages.
 *
 * @Flow\Scope("singleton")
 */
class DocumentNodeListExtractor
{
    use PropertyExtractionTrait;
    use NodeTimestampExtractionTrait;

    private const DOCUMENT_TYPE = 'Neos.Neos:Document';
    private const SITE_TYPE = 'Neos.Neos:Site';
    private const SITES_ROOT_TYPE = 'Neos.Neos:Sites';
    private const SORTABLE_FIELDS = ['creationDateTime', 'lastModificationDateTime', 'lastPublicationDateTime'];
    private const SORT_DIRECTIONS = ['asc', 'desc'];

    /**
     * Properties to include in the document list response.
     * Configurable via NEOSidekick.AiAssistant.documentNodeList.includedProperties
     *
     * @Flow\InjectConfiguration(path="documentNodeList.includedProperties")
     * @var array|null
     */
    protected ?array $includedProperties = null;

    #[\Neos\Flow\Annotations\Inject]
    protected \NEOSidekick\AiAssistant\Service\ContentRepositoryProvider $contentRepositoryProvider;

    /**
     * @Flow\Inject
     * @var DomainRepository
     */
    protected $domainRepository;

    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

    /**
     * @Flow\Inject
     * @var LoggerInterface
     */
    protected $logger;

    #[Flow\Inject]
    protected ContentDimensionResolver $contentDimensionResolver;

    #[Flow\Inject]
    protected SiteService $siteService;

    /**
     * Get the list of properties to include.
     *
     * @return array
     */
    protected function getIncludedProperties(): array
    {
        return $this->includedProperties ?? ['title', 'metaDescription', 'uriPathSegment'];
    }

    /**
     * Extract all document nodes for a site.
     *
     * @param string $workspace Workspace name (default: 'live')
     * @param array $dimensions Content dimensions as the caller named them, completed with the site's default; the result reports the ones the list was read in
     * @param string|null $siteNodeName Site node name (null = the site whose Domain record matches the request host, else Neos's default site)
     * @param string $nodeTypeFilter Filter by NodeType
     * @param int $depth Maximum traversal depth (-1 = unlimited)
     * @param string|null $requestHost Host of the incoming request, used when no site node name is given
     * @param bool $includeContentDimensions Also describe the content dimensions of this installation, for a caller that has to choose one
     * @param string|null $sortBy Timestamp to sort the documents by instead of tree order: creationDateTime, lastModificationDateTime or lastPublicationDateTime
     * @param string $sortDirection "desc" (newest first) or "asc"; only read together with $sortBy
     * @return array
     * @throws InvalidContentDimensionsException When the dimensions are not configured on this site
     * @throws \InvalidArgumentException When $sortBy or $sortDirection is not one of the allowed values
     */
    public function extract(
        string $workspace = 'live',
        array $dimensions = [],
        ?string $siteNodeName = null,
        string $nodeTypeFilter = self::DOCUMENT_TYPE,
        int $depth = -1,
        ?string $requestHost = null,
        bool $includeContentDimensions = false,
        ?string $sortBy = null,
        string $sortDirection = 'desc'
    ): array {
        $this->assertValidSorting($sortBy, $sortDirection);
        $site = $this->siteService->findSiteOfRequest($siteNodeName, $requestHost);
        $dimensionSpacePoint = $this->contentDimensionResolver->resolve($dimensions, 'dimensions', $site);
        $contentLanguage = $this->contentDimensionResolver->languageOf($dimensionSpacePoint);
        $contentRepository = $this->contentRepositoryProvider->getContentRepository();
        $workspaceObject = $contentRepository->findWorkspaceByName(WorkspaceName::fromString($workspace));
        if ($workspaceObject === null) {
            throw new \InvalidArgumentException(
                sprintf('Workspace "%s" not found', $workspace),
                1735660099
            );
        }

        // Backend-like reading (Neos 8 parity with invisibleContentShown): disabled documents must
        // stay in the result so the isHidden field carries a signal; only removed nodes are excluded.
        $subgraph = $contentRepository->getContentGraph($workspaceObject->workspaceName)
            ->getSubgraph($dimensionSpacePoint, NodeVisibility::excludeRemoved());

        $sitesRootNode = $subgraph->findRootNodeByType(NodeTypeName::fromString(self::SITES_ROOT_TYPE));
        $availableSiteNodes = $sitesRootNode === null ? [] : $this->findAvailableSiteNodes($subgraph, $sitesRootNode);
        $siteNode = $sitesRootNode === null
            ? null
            : $this->resolveSiteNode($subgraph, $sitesRootNode, $siteNodeName, $requestHost, $availableSiteNodes);

        if ($siteNode === null) {
            throw new \InvalidArgumentException('No site found', 1735660100);
        }

        // One recursive CTE query over the document tree instead of one findChildNodes() query per
        // node. Neos 8 parity: documents are discovered through document chains only, and `depth`
        // counts document levels — non-document wrappers neither consume the depth budget nor
        // inflate the reported depth. Nodes at the depth boundary still need their child documents
        // for childDocumentCount, so the query goes one level deeper than requested.
        // PHP_INT_MAX is effectively unlimited (and "+ 1" would overflow to float)
        $subtreeFilter = FindSubtreeFilter::create(
            nodeTypes: self::DOCUMENT_TYPE,
            maximumLevels: ($depth >= 0 && $depth < PHP_INT_MAX) ? $depth + 1 : null
        );
        $subtree = $subgraph->findSubtree($siteNode->aggregateId, $subtreeFilter);

        $documents = [];
        if ($subtree !== null) {
            $liveSubgraph = $workspaceObject->workspaceName->isLive()
                ? $subgraph
                : $contentRepository->getContentGraph(WorkspaceName::forLive())->getSubgraph($dimensionSpacePoint, NodeVisibility::excludeRemoved());
            $liveSubtree = $liveSubgraph === $subgraph ? $subtree : $liveSubgraph->findSubtree($siteNode->aggregateId, $subtreeFilter);
            $liveNodes = [];
            if ($liveSubtree !== null) {
                $this->indexNodesOfSubtree($liveSubtree, $liveNodes);
            }
            $sitePath = $this->tryRetrieveNodePath($subgraph, $subtree->node);
            $this->collectDocuments($contentRepository, $subtree, $nodeTypeFilter, $depth, $sitePath, $liveSubgraph, $liveNodes, $documents);
        }
        if ($sortBy !== null) {
            $documents = $this->sortDocuments($documents, $sortBy, $sortDirection);
        }

        return [
            'generatedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'workspace' => $workspace,
            'dimensions' => $this->contentDimensionResolver->describeDimensionSpacePoint($dimensionSpacePoint),
            ...($contentLanguage !== null ? ['contentLanguage' => $contentLanguage] : []),
            'site' => [
                'name' => $siteNode->name?->value,
                'nodeType' => $siteNode->nodeTypeName->value,
                'identifier' => $siteNode->aggregateId->value,
            ],
            'availableSites' => $this->describeSiteNodes($availableSiteNodes),
            ...($includeContentDimensions ? ['contentDimensions' => $this->contentDimensionResolver->describeConfiguration($site)] : []),
            ...($sortBy !== null ? ['sortBy' => $sortBy, 'sortDirection' => $sortDirection] : []),
            'documents' => $documents,
            'documentCount' => count($documents),
        ];
    }

    /**
     * Resolve the site node to query: an explicitly requested site, else the site whose active
     * Domain record matches the request host (Neos's suffix matching, site state ignored), else
     * Neos's default site (`Neos.Neos.defaultSiteNodeName`, else the first online site); only
     * when Neos has no default either, the first site below the sites root, logged.
     *
     * @param array<int, Node> $availableSiteNodes
     * @throws \InvalidArgumentException If a site node name is given that is not a site node name or does not exist
     */
    private function resolveSiteNode(
        ContentSubgraphInterface $subgraph,
        Node $sitesRootNode,
        ?string $siteNodeName,
        ?string $requestHost,
        array $availableSiteNodes
    ): ?Node {
        if ($siteNodeName !== null) {
            $normalizedSiteNodeName = strtolower($siteNodeName);
            $siteNode = preg_match(NodeName::PATTERN, $normalizedSiteNodeName) === 1
                ? $subgraph->findNodeByPath(NodeName::fromString($normalizedSiteNodeName), $sitesRootNode->aggregateId)
                : null;
            if ($siteNode === null) {
                throw new \InvalidArgumentException(sprintf(
                    'No site "%s" found. Available sites: %s',
                    $siteNodeName,
                    implode(', ', array_map(static fn(Node $node): string => (string)$node->name?->value, $availableSiteNodes))
                ), 1735660100);
            }

            return $siteNode;
        }

        $hostSiteNode = $this->resolveSiteNodeByHost($subgraph, $sitesRootNode, $requestHost);
        if ($hostSiteNode !== null) {
            return $hostSiteNode;
        }

        $this->logger->info(sprintf(
            'NEOSidekick document list: no site matches the request host "%s", falling back to the first site of the installation.',
            $requestHost ?? ''
        ), ['requestHost' => $requestHost]);

        return $availableSiteNodes[0] ?? null;
    }

    /**
     * The node of the site whose active Domain record matches the given host, else Neos's default
     * site (`Neos.Neos.defaultSiteNodeName`, else the first online site). Null when there is no
     * host at all or when Neos has no default site either.
     */
    private function resolveSiteNodeByHost(ContentSubgraphInterface $subgraph, Node $sitesRootNode, ?string $requestHost): ?Node
    {
        if ($requestHost === null) {
            return null;
        }

        $site = $this->domainRepository->findOneByHost($requestHost, true)?->getSite()
            ?? $this->siteRepository->findDefault();
        if ($site === null) {
            return null;
        }

        return $subgraph->findNodeByPath(NodeName::fromString($site->getNodeName()->value), $sitesRootNode->aggregateId);
    }

    /**
     * All site nodes of this installation, in tree order.
     *
     * @return array<int, Node>
     */
    private function findAvailableSiteNodes(ContentSubgraphInterface $subgraph, Node $sitesRootNode): array
    {
        $siteNodes = $subgraph->findChildNodes($sitesRootNode->aggregateId, FindChildNodesFilter::create(nodeTypes: self::SITE_TYPE));
        if ($siteNodes->count() === 0) {
            // for sites with custom NodeTypes
            $siteNodes = $subgraph->findChildNodes($sitesRootNode->aggregateId, FindChildNodesFilter::create());
        }

        return iterator_to_array($siteNodes, false);
    }

    /**
     * @param array<int, Node> $siteNodes
     * @return array<int, array{nodeName: string, name: string}>
     */
    private function describeSiteNodes(array $siteNodes): array
    {
        return array_map(static fn(Node $node): array => [
            'nodeName' => (string)$node->name?->value,
            'name' => (string)($node->getProperty('title') ?? $node->name?->value),
        ], $siteNodes);
    }

    /**
     * Collect matching documents from the pre-fetched document subtree.
     *
     * Paths are built incrementally from the subtree structure (parent path + node name) instead
     * of one retrieveNodePath() query per document; a nameless ancestor makes the whole branch's
     * paths unresolvable, matching retrieveNodePath()'s behavior.
     *
     * @param array<string, Node> $liveNodes The documents of the live workspace, by node aggregate id
     */
    private function collectDocuments(
        ContentRepository $contentRepository,
        Subtree $subtree,
        string $nodeTypeFilter,
        int $maxDepth,
        ?string $path,
        ContentSubgraphInterface $liveSubgraph,
        array $liveNodes,
        array &$documents
    ): void {
        // The subtree was queried one level deeper than requested (for childDocumentCount)
        if ($maxDepth >= 0 && $subtree->level > $maxDepth) {
            return;
        }

        $node = $subtree->node;
        if ($contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)?->isOfType($nodeTypeFilter) === true) {
            // A document the live tree has elsewhere, e.g. after an unpublished move, is looked up on its own
            $liveNode = $liveNodes[$node->aggregateId->value] ?? $liveSubgraph->findNodeById($node->aggregateId);
            $documents[] = $this->extractDocumentData($node, $liveNode, $subtree->level, $path, count($subtree->children));
        }

        foreach ($subtree->children as $childSubtree) {
            $childName = $childSubtree->node->name?->value;
            $childPath = ($path !== null && $childName !== null) ? $path . '/' . $childName : null;
            $this->collectDocuments($contentRepository, $childSubtree, $nodeTypeFilter, $maxDepth, $childPath, $liveSubgraph, $liveNodes, $documents);
        }
    }

    /**
     * Extract data from a single document node.
     */
    private function extractDocumentData(Node $node, ?Node $liveNode, int $depth, ?string $path, int $childDocumentCount): array
    {
        return [
            'identifier' => $node->aggregateId->value,
            'nodeType' => $node->nodeTypeName->value,
            // NOTE (Neos 9 migration decision): node paths now use the absolute path format
            // "/<Neos.Neos:Sites>/site/..." instead of the legacy "/sites/site/..." format.
            'path' => $path ?? '',
            'depth' => $depth,
            'title' => $node->getProperty('title') ?? $node->name?->value,
            'uriPath' => $node->getProperty('uriPathSegment') ?? '',
            'properties' => $this->extractSelectedProperties($node),
            'childDocumentCount' => $childDocumentCount,
            // Neos 8 parity: the node's OWN hidden state, not one inherited from an ancestor
            'isHidden' => $node->tags->withoutInherited()->contain(NeosSubtreeTag::disabled()),
            // "hidden in index" is a regular node property in Neos 9 (see Neos.Neos:Mixin.Document)
            'isHiddenInMenu' => (bool)$node->getProperty('hiddenInMenu'),
            ...$this->extractTimestamps($node, $liveNode),
        ];
    }

    /**
     * @param array<string, Node> $nodes
     */
    private function indexNodesOfSubtree(Subtree $subtree, array &$nodes): void
    {
        $nodes[$subtree->node->aggregateId->value] = $subtree->node;
        foreach ($subtree->children as $childSubtree) {
            $this->indexNodesOfSubtree($childSubtree, $nodes);
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertValidSorting(?string $sortBy, string $sortDirection): void
    {
        if ($sortBy === null) {
            return;
        }

        if (!in_array($sortBy, self::SORTABLE_FIELDS, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Cannot sort by "%s". Allowed values for sortBy: %s',
                $sortBy,
                implode(', ', self::SORTABLE_FIELDS)
            ), 1795766400);
        }

        if (!in_array($sortDirection, self::SORT_DIRECTIONS, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown sortDirection "%s". Allowed values: %s',
                $sortDirection,
                implode(', ', self::SORT_DIRECTIONS)
            ), 1795766401);
        }
    }

    /**
     * Sorts the flat document list by one of its timestamps. Documents without a value (never
     * published) come last in both directions; documents with the same value keep tree order.
     *
     * @param array<int, array<string, mixed>> $documents
     * @return array<int, array<string, mixed>>
     */
    private function sortDocuments(array $documents, string $sortBy, string $sortDirection): array
    {
        $factor = $sortDirection === 'asc' ? 1 : -1;

        usort($documents, static function (array $left, array $right) use ($sortBy, $factor): int {
            $leftValue = $left[$sortBy];
            $rightValue = $right[$sortBy];

            if ($leftValue === null || $rightValue === null) {
                return ($leftValue === null) <=> ($rightValue === null);
            }

            // Compared as points in time: the offsets of two ISO strings differ across a DST change.
            return $factor * (strtotime($leftValue) <=> strtotime($rightValue));
        });

        return $documents;
    }

    /**
     * Retrieves the absolute node path as string, or null when the path cannot be built
     * (e.g. because an ancestor node has no name — node names are optional in Neos 9).
     */
    private function tryRetrieveNodePath(ContentSubgraphInterface $subgraph, Node $node): ?string
    {
        try {
            return $subgraph->retrieveNodePath($node->aggregateId)->serializeToString();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
