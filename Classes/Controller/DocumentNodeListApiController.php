<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Controller;

use JsonException;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use NEOSidekick\AiAssistant\Service\DocumentNodeListExtractor;

/**
 * API controller to expose document node list for external consumption.
 *
 * Returns a list of all document nodes (pages) for a given workspace
 * and dimension configuration. Used by LLM agents to discover pages.
 *
 * Authentication is done via JWT Bearer token (Flow security provider).
 *
 * @noinspection PhpUnused
 */
class DocumentNodeListApiController extends ActionController
{
    /**
     * @Flow\Inject
     * @var DocumentNodeListExtractor
     */
    protected $extractor;

    #[\Neos\Flow\Annotations\Inject]
    protected \NEOSidekick\AiAssistant\Service\PersonalWorkspaceService $personalWorkspaceService;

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
     * Get all document nodes as JSON.
     *
     * @param string $workspace The workspace name (default: 'live')
     * @param string $dimensions JSON-encoded dimensions array
     * @param string $site Site node name (optional, defaults to the site of the request host)
     * @param string $nodeTypeFilter Filter by NodeType (default: all documents)
     * @param int $depth Maximum traversal depth (-1 = unlimited)
     * @param bool $includeContentDimensions Also return the content dimension configuration of this installation as "contentDimensions"
     * @param string $sortBy Sort the documents by creationDateTime, lastModificationDateTime or lastPublicationDateTime instead of tree order
     * @param string $sortDirection "desc" (newest first, default) or "asc"; only read together with sortBy
     * @return string JSON response
     * @throws JsonException
     * @Flow\SkipCsrfProtection
     */
    public function listAction(
        string $workspace = 'live',
        string $dimensions = '{}',
        string $site = '',
        string $nodeTypeFilter = 'Neos.Neos:Document',
        int $depth = -1,
        bool $includeContentDimensions = false,
        string $sortBy = '',
        string $sortDirection = 'desc'
    ): string {
        // Parse dimensions from JSON string
        $dimensionsArray = json_decode($dimensions, true);
        if (!is_array($dimensionsArray)) {
            $dimensionsArray = [];
        }

        $workspace = $this->resolveWorkspace($workspace);

        try {
            $result = $this->extractor->extract(
                workspace: $workspace,
                dimensions: $dimensionsArray,
                siteNodeName: $site !== '' ? $site : null,
                nodeTypeFilter: $nodeTypeFilter,
                depth: $depth,
                requestHost: $this->request->getHttpRequest()->getUri()->getHost(),
                includeContentDimensions: $includeContentDimensions,
                sortBy: $sortBy !== '' ? $sortBy : null,
                sortDirection: $sortDirection
            );

            return json_encode(['nodeAddressing' => 'nodeAddress'] + $result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        } catch (\Exception $e) {
            $this->response->setStatusCode(400);
            return json_encode([
                'error' => 'Bad Request',
                'message' => $e->getMessage()
            ], JSON_THROW_ON_ERROR);
        }
    }

    protected function resolveWorkspace(string $requestedWorkspace): string
    {
        $personalWorkspace = $this->personalWorkspaceService->getPersonalWorkspaceName();
        if ($personalWorkspace !== null && ($requestedWorkspace === '' || $requestedWorkspace === 'live')) {
            return $personalWorkspace;
        }

        return $requestedWorkspace !== '' ? $requestedWorkspace : 'live';
    }
}
