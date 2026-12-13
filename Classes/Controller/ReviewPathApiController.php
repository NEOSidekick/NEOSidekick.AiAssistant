<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Controller;

use JsonException;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Utility\NodePaths;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Neos\Controller\CreateContentContextTrait;
use NEOSidekick\AiAssistant\Exception\InvalidContentDimensionsException;
use NEOSidekick\AiAssistant\Exception\WorkspaceAccessDeniedException;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use NEOSidekick\AiAssistant\Service\WorkspaceResolver;
use NEOSidekick\AiAssistant\Service\WorkspaceReviewPathBuilder;

/**
 * API controller that answers with the address of the workspace review for a set of pages.
 *
 * NEOSidekick asks this endpoint when an external MCP client wants one review link for pages it
 * changed over several calls. Each page is looked up in the token user's own workspace and the
 * dimensions named for it; the answer carries the review page's path and query (the caller adds
 * the origin) and, per page, the node path and the full dimension chain it was found in. The
 * workspace name only appears inside `reviewPath`, where the review module needs it.
 *
 * Authentication is done via JWT Bearer token (Flow security provider).
 *
 * @noinspection PhpUnused
 */
class ReviewPathApiController extends ActionController
{
    use CreateContentContextTrait;

    /**
     * The most page variants one review link holds; NEOSidekick refuses more before it calls.
     */
    public const MAX_PAGES = 40;

    private const DOCUMENT_TYPE = 'Neos.Neos:Document';

    /**
     * @Flow\Inject
     * @var WorkspaceResolver
     */
    protected $workspaceResolver;

    /**
     * @Flow\Inject
     * @var ContentDimensionResolver
     */
    protected $contentDimensionResolver;

    /**
     * @Flow\Inject
     * @var WorkspaceReviewPathBuilder
     */
    protected $workspaceReviewPathBuilder;

    /**
     * @var string[]
     */
    protected $supportedMediaTypes = ['application/json'];

    /**
     * Initialize action - set JSON content type.
     */
    public function initializeAction(): void
    {
        $this->response->setContentType('application/json');
    }

    /**
     * Build the review path for the given pages.
     *
     * Accepts a JSON body with the following structure:
     * {
     *   "workspace": "",
     *   "pages": [
     *     { "nodeId": "uuid", "dimensions": {"language": ["de"]} },
     *     { "nodeId": "uuid", "dimensions": {} }
     *   ]
     * }
     *
     * @return string JSON response
     * @throws JsonException
     * @Flow\SkipCsrfProtection
     */
    public function reviewPathAction(): string
    {
        // Use php://input as the PSR-7 stream may have already been consumed; a request dispatched
        // inside PHP (as in the functional tests) has its body only in the PSR-7 stream
        $requestBody = file_get_contents('php://input');
        if ($requestBody === '' || $requestBody === false) {
            $requestBody = (string)$this->request->getHttpRequest()->getBody();
        }

        try {
            $data = json_decode($requestBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->badRequest('Invalid JSON: ' . $e->getMessage());
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return $this->badRequest('Request body must be a JSON object');
        }

        $validationError = $this->validatePages($data['pages'] ?? null);
        if ($validationError !== null) {
            return $this->badRequest($validationError);
        }

        // Only the own workspace may be named; a value that is not a string cannot be it. The
        // check runs before any page is looked up, so a refused call reads nothing.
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

        // Every page variant is listed once, keyed by its context path, in the order of the request
        $pages = [];
        $contextPaths = [];
        foreach ($data['pages'] as $index => $page) {
            try {
                $dimensions = $this->contentDimensionResolver->resolve($page['dimensions'] ?? []);
            } catch (InvalidContentDimensionsException $e) {
                return $this->badRequest(sprintf('pages[%d]: %s', $index, $e->getMessage()));
            }

            $node = $this->createContentContext($workspace, $dimensions)->getNodeByIdentifier($page['nodeId']);
            if (!$node instanceof NodeInterface || !$node->getNodeType()->isOfType(self::DOCUMENT_TYPE)) {
                $this->response->setStatusCode(422);
                return json_encode([
                    'error' => 'Unprocessable Entity',
                    'nodeId' => $page['nodeId'],
                    'message' => sprintf(
                        'There is no page with the identifier "%s" in the dimensions %s. Pass the identifier of a page, not of a content element, and the dimensions the page was changed in.',
                        $page['nodeId'],
                        json_encode((object)$dimensions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                    ),
                ], JSON_THROW_ON_ERROR);
            }

            $contextPath = NodePaths::generateContextPath($node->getPath(), $workspace, $dimensions);
            if (isset($contextPaths[$contextPath])) {
                continue;
            }
            $contextPaths[$contextPath] = true;
            $pages[] = [
                'nodeId' => $node->getIdentifier(),
                'path' => $node->getPath(),
                // An empty dimension set is an object in JSON, like the one the caller sent
                'dimensions' => $dimensions === [] ? new \stdClass() : $dimensions,
            ];
        }

        return json_encode([
            'reviewPath' => $this->buildReviewPath($workspace, array_keys($contextPaths)),
            'pages' => $pages,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    }

    /**
     * Path and query of the review page, or null when no path can be built for this installation.
     *
     * @param array<int, string> $contextPaths
     */
    protected function buildReviewPath(string $workspace, array $contextPaths): ?string
    {
        try {
            return $this->workspaceReviewPathBuilder->build($workspace, $contextPaths, $this->uriBuilder);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Why the `pages` field cannot be used, or null when every entry has a usable shape. The
     * dimensions are checked later by the ContentDimensionResolver, like on every endpoint.
     *
     * @param mixed $pages
     */
    protected function validatePages($pages): ?string
    {
        if (!is_array($pages) || ($pages !== [] && !array_is_list($pages))) {
            return 'Field "pages" must be a list of objects such as {"nodeId": "…", "dimensions": {"language": ["de"]}}';
        }
        if ($pages === []) {
            return 'Field "pages" needs at least one page';
        }
        if (count($pages) > self::MAX_PAGES) {
            return sprintf('Field "pages" holds at most %d page variants', self::MAX_PAGES);
        }

        foreach ($pages as $index => $page) {
            if (!is_array($page) || ($page !== [] && array_is_list($page))) {
                return sprintf('pages[%d] must be an object', $index);
            }
            if (!is_string($page['nodeId'] ?? null) || trim($page['nodeId']) === '') {
                return sprintf('pages[%d] needs a "nodeId": the identifier of the page (document)', $index);
            }
        }

        return null;
    }

    /**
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
