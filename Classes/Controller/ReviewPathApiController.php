<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Controller;

use JsonException;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use NEOSidekick\AiAssistant\Exception\InvalidContentDimensionsException;
use NEOSidekick\AiAssistant\Exception\WorkspaceAccessDeniedException;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use NEOSidekick\AiAssistant\Service\ContentRepositoryProvider;
use NEOSidekick\AiAssistant\Service\NodeVisibility;
use NEOSidekick\AiAssistant\Service\SiteService;
use NEOSidekick\AiAssistant\Service\WorkspaceResolver;
use NEOSidekick\AiAssistant\Service\WorkspaceReviewPathBuilder;

/**
 * API controller that builds the address of the workspace review for a set of page variants.
 *
 * External MCP clients ask for one review link after changing pages in several calls. The link
 * has to name the workspace, which the agent never learns, so the plugin builds it here the same
 * way as the `reviewPath` of a successful apply-patches answer. The answer names the workspace
 * nowhere but inside `reviewPath`.
 *
 * Authentication is done via JWT Bearer token (Flow security provider).
 *
 * @noinspection PhpUnused
 */
class ReviewPathApiController extends ActionController
{
    public const MAX_PAGES = 40;

    #[Flow\Inject]
    protected WorkspaceResolver $workspaceResolver;

    #[Flow\Inject]
    protected ContentRepositoryProvider $contentRepositoryProvider;

    #[Flow\Inject]
    protected ContentDimensionResolver $contentDimensionResolver;

    #[Flow\Inject]
    protected SiteService $siteService;

    #[Flow\Inject]
    protected WorkspaceReviewPathBuilder $workspaceReviewPathBuilder;

    /**
     * @var string[]
     */
    protected $supportedMediaTypes = ['application/json'];

    public function initializeAction(): void
    {
        $this->response->setContentType('application/json');
    }

    /**
     * Build the review path for the given page variants.
     *
     * Accepts a JSON body with the following structure:
     * {
     *   "workspace": "",
     *   "pages": [
     *     { "nodeId": "uuid", "dimensions": {"language": ["de"]} }
     *   ]
     * }
     *
     * @return string JSON response
     * @throws JsonException
     * @Flow\SkipCsrfProtection
     */
    public function buildAction(): string
    {
        // Use php://input as the PSR-7 stream may have already been consumed
        $requestBody = file_get_contents('php://input');
        if ($requestBody === '' || $requestBody === false) {
            // A request that was dispatched inside PHP (as in the functional tests) has its body
            // only in the PSR-7 stream
            $requestBody = (string)$this->request->getHttpRequest()->getBody();
        }

        try {
            $data = json_decode($requestBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->badRequest('Invalid JSON: ' . $e->getMessage());
        }
        // "{}" decodes to an empty array, a JSON list to a non-empty list
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return $this->badRequest('Request body must be a JSON object');
        }

        $pages = $data['pages'] ?? null;
        if (!is_array($pages) || !array_is_list($pages) || $pages === []) {
            return $this->badRequest('Field "pages" must be a non-empty list of pages');
        }
        if (count($pages) > self::MAX_PAGES) {
            return $this->badRequest(sprintf('Field "pages" holds at most %d page variants', self::MAX_PAGES));
        }
        foreach ($pages as $index => $page) {
            if (!is_array($page) || !is_string($page['nodeId'] ?? null) || trim($page['nodeId']) === '') {
                return $this->badRequest(sprintf('Page at index %d needs a "nodeId": the identifier of the page', $index));
            }
        }

        // A value that is not a string cannot be the own workspace
        $requestedWorkspace = $data['workspace'] ?? '';
        try {
            if (!is_string($requestedWorkspace)) {
                throw new WorkspaceAccessDeniedException();
            }
            $workspace = $this->workspaceResolver->resolveForReading($requestedWorkspace);
        } catch (WorkspaceAccessDeniedException $e) {
            $this->response->setStatusCode(WorkspaceAccessDeniedException::STATUS_CODE);
            return $e->getResponseBody();
        }

        $contentRepository = $this->contentRepositoryProvider->getContentRepository();
        $contentGraph = $contentRepository->getContentGraph(WorkspaceName::fromString($workspace));
        $site = $this->siteService->findSiteOfRequest(null, $this->request->getHttpRequest()->getUri()->getHost());

        // Each variant is listed once: the serialized node address is the key, so a page named
        // twice with the same dimensions (or once with and once without the default ones) collapses
        $documents = [];
        foreach ($pages as $index => $page) {
            $nodeId = trim($page['nodeId']);
            try {
                $dimensionSpacePoint = $this->contentDimensionResolver->resolve(
                    $page['dimensions'] ?? [],
                    sprintf('pages[%d].dimensions', $index),
                    $site
                );
            } catch (InvalidContentDimensionsException $e) {
                return $this->badRequest($e->getMessage());
            }

            // Backend-like reading: a hidden page has changes to review as well
            $subgraph = $contentGraph->getSubgraph($dimensionSpacePoint, NodeVisibility::excludeRemoved());
            try {
                $node = $subgraph->findNodeById(NodeAggregateId::fromString($nodeId));
            } catch (\InvalidArgumentException) {
                $node = null;
            }
            $isDocument = $node !== null
                && $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT) === true;
            if (!$isDocument) {
                $this->response->setStatusCode(422);
                return json_encode([
                    'error' => 'Unprocessable Entity',
                    'message' => sprintf(
                        'The page with the identifier "%s" does not exist in the dimensions named for it. Pass the identifier of a page, not of a content element, and the dimensions the page was changed in.',
                        $nodeId
                    ),
                    'nodeId' => $nodeId,
                ], JSON_THROW_ON_ERROR);
            }

            try {
                $path = $subgraph->retrieveNodePath($node->aggregateId)->serializeToString();
            } catch (\InvalidArgumentException) {
                // A node path cannot be built when an ancestor has no name (optional in Neos 9)
                $path = '';
            }
            $dimensions = $this->contentDimensionResolver->describeDimensionSpacePoint($dimensionSpacePoint);
            $documents[NodeAddress::fromNode($node)->toJson()] = [
                'nodeId' => $node->aggregateId->value,
                'path' => $path,
                'dimensions' => $dimensions === [] ? new \stdClass() : $dimensions,
            ];
        }

        return json_encode([
            'reviewPath' => $this->buildReviewPath($workspace, array_keys($documents)),
            'pages' => array_values($documents),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    }

    /**
     * Path and query of the review page, or null when the path cannot be built; the caller then
     * points the editor to the Workspaces module instead.
     *
     * @param array<int, string> $documents Serialized node addresses
     */
    protected function buildReviewPath(string $workspace, array $documents): ?string
    {
        try {
            return $this->workspaceReviewPathBuilder->build($workspace, $documents, $this->uriBuilder);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Protected, not private: the policy matches every method of this controller, and Flow
     * cannot advise a private one.
     *
     * @throws JsonException
     */
    protected function badRequest(string $message): string
    {
        $this->response->setStatusCode(400);
        return json_encode([
            'error' => 'Bad Request',
            'message' => $message,
        ], JSON_THROW_ON_ERROR);
    }
}
