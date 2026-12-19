<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Controller;

use JsonException;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Exception\WorkspaceAccessDeniedException;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Service\SelectBox\SelectBoxOptionsResolver;
use NEOSidekick\AiAssistant\Service\SiteService;
use NEOSidekick\AiAssistant\Service\WorkspaceResolver;
use NEOSidekick\AiAssistant\Service\WorkspaceReviewPathBuilder;

/**
 * API controller to apply patches to nodes.
 *
 * Processes LLM-generated node operations (create, update, move, delete):
 * all patches are validated up front, dry-run stops after validation, and
 * execution is sequential and NOT transactional (the event-sourced content
 * repository has no rollback — see README_Internal_API.md).
 *
 * Authentication is done via JWT Bearer token (Flow security provider).
 *
 * @noinspection PhpUnused
 */
class ApplyPatchesApiController extends ActionController
{
    /**
     * @Flow\Inject
     * @var NodePatchService
     */
    protected $patchService;

    #[Flow\Inject]
    protected SelectBoxOptionsResolver $selectBoxOptionsResolver;

    #[Flow\Inject]
    protected WorkspaceResolver $workspaceResolver;

    #[Flow\Inject]
    protected SiteService $siteService;

    #[Flow\Inject]
    protected WorkspaceReviewPathBuilder $workspaceReviewPathBuilder;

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
     * Apply patches to the content repository.
     *
     * Accepts a JSON body with the following structure:
     * {
     *   "workspace": "",
     *   "dimensions": {"language": ["de"]},
     *   "dryRun": false,
     *   "patches": [
     *     { "operation": "createNode", "positionRelativeToNodeId": "uuid", "nodeType": "...", "position": "into", "properties": {...} },
     *     { "operation": "updateNode", "nodeId": "uuid", "properties": {...} },
     *     { "operation": "moveNode", "nodeId": "uuid", "targetNodeId": "uuid", "position": "after" },
     *     { "operation": "deleteNode", "nodeId": "uuid" }
     *   ]
     * }
     *
     * @return string JSON response
     * @throws JsonException
     * @Flow\SkipCsrfProtection
     */
    public function applyPatchesAction(): string
    {
        // Parse JSON body from request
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
            $this->response->setStatusCode(400);
            return json_encode([
                'error' => 'Bad Request',
                'message' => 'Invalid JSON: ' . $e->getMessage()
            ], JSON_THROW_ON_ERROR);
        }

        if (!is_array($data)) {
            $this->response->setStatusCode(400);
            return json_encode([
                'error' => 'Bad Request',
                'message' => 'Request body must be a JSON object'
            ], JSON_THROW_ON_ERROR);
        }

        // Validate required fields
        $validationError = $this->validateRequestData($data);
        if ($validationError !== null) {
            return $validationError;
        }

        // The body may name the workspace, but only the own one: anything else is refused before a
        // single patch is looked at. A value that is not a string cannot be the own workspace.
        $requestedWorkspace = $data['workspace'] ?? '';
        try {
            if (!is_string($requestedWorkspace)) {
                throw new WorkspaceAccessDeniedException();
            }
            $workspace = $this->workspaceResolver->resolveForWriting($requestedWorkspace);
        } catch (WorkspaceAccessDeniedException $e) {
            $this->response->setStatusCode(WorkspaceAccessDeniedException::STATUS_CODE);
            return $e->getResponseBody();
        }

        // Extract parameters with defaults
        $dimensions = $data['dimensions'] ?? [];
        $sourceDimensions = $data['sourceDimensions'] ?? [];
        // dryRun is validated as boolean in validateRequestData, safe to use directly
        $dryRun = $data['dryRun'] ?? false;
        $patches = $data['patches'];

        // Data sources checked by the select-box guard may build URIs, as in the Neos UI
        $this->selectBoxOptionsResolver->setControllerContext($this->controllerContext);

        // Apply the patches
        $result = $this->patchService->applyPatches(
            $patches,
            $workspace,
            $dimensions,
            $dryRun,
            $sourceDimensions,
            $this->siteService->findSiteOfRequest(null, $this->request->getHttpRequest()->getUri()->getHost())
        );

        // Set appropriate HTTP status code
        if (!$result->isSuccess()) {
            $this->response->setStatusCode(422);
        }

        $responseData = $result->jsonSerialize();
        $reviewPath = $this->buildReviewPath($result, $workspace);
        if ($reviewPath !== null) {
            $responseData['reviewPath'] = $reviewPath;
        }

        return json_encode($responseData, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    }

    /**
     * Path and query of the review page for the pages a successful batch acted on (not those below a
     * moved or deleted page, see PatchResult::$reviewDocuments), or null when the batch failed, was
     * a dry run, left no page to review or acted on too many for a link.
     *
     * Never throws: the batch is written at this point, and an exception would answer a write
     * that went through with a 500.
     */
    protected function buildReviewPath(PatchResult $result, string $workspace): ?string
    {
        if (!$result->isSuccess() || $result->isDryRun()) {
            return null;
        }

        try {
            return $this->workspaceReviewPathBuilder->build($workspace, $result->getReviewDocuments(), $this->uriBuilder);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Validate the request data structure.
     *
     * @param array<string, mixed> $data
     * @return string|null Error response JSON if validation fails, null if valid
     * @throws JsonException
     */
    protected function validateRequestData(array $data): ?string
    {
        // Validate patches array exists
        if (!isset($data['patches'])) {
            $this->response->setStatusCode(400);
            return json_encode([
                'error' => 'Bad Request',
                'message' => 'Missing required field "patches"'
            ], JSON_THROW_ON_ERROR);
        }

        if (!is_array($data['patches'])) {
            $this->response->setStatusCode(400);
            return json_encode([
                'error' => 'Bad Request',
                'message' => 'Field "patches" must be an array'
            ], JSON_THROW_ON_ERROR);
        }

        if (empty($data['patches'])) {
            $this->response->setStatusCode(400);
            return json_encode([
                'error' => 'Bad Request',
                'message' => 'Field "patches" cannot be empty'
            ], JSON_THROW_ON_ERROR);
        }

        // Validate each patch has an operation field
        foreach ($data['patches'] as $index => $patch) {
            if (!is_array($patch)) {
                $this->response->setStatusCode(400);
                return json_encode([
                    'error' => 'Bad Request',
                    'message' => sprintf('Patch at index %d must be an object', $index)
                ], JSON_THROW_ON_ERROR);
            }

            if (!isset($patch['operation'])) {
                $this->response->setStatusCode(400);
                return json_encode([
                    'error' => 'Bad Request',
                    'message' => sprintf('Patch at index %d is missing "operation" field', $index)
                ], JSON_THROW_ON_ERROR);
            }
        }

        // Validate dimensions if provided: an object whose values are arrays (e.g. {"language": ["de"]},
        // not {"language": "de"}), the shape NodePatchService::applyPatches() is typed for.
        foreach (['dimensions', 'sourceDimensions'] as $field) {
            if (!isset($data[$field])) {
                continue;
            }
            if (!is_array($data[$field])) {
                $this->response->setStatusCode(400);
                return json_encode([
                    'error' => 'Bad Request',
                    'message' => sprintf('Field "%s" must be an object', $field)
                ], JSON_THROW_ON_ERROR);
            }
            foreach ($data[$field] as $dimensionName => $dimensionValues) {
                if (!is_array($dimensionValues)) {
                    $this->response->setStatusCode(400);
                    $example = is_scalar($dimensionValues) ? (string)$dimensionValues : 'value';
                    return json_encode([
                        'error' => 'Bad Request',
                        'message' => sprintf(
                            'Dimension "%s" value must be an array (e.g. ["%s"]), got %s',
                            $dimensionName,
                            $example,
                            gettype($dimensionValues)
                        )
                    ], JSON_THROW_ON_ERROR);
                }
            }
        }

        // Validate dryRun if provided - must be a boolean, not a string
        if (isset($data['dryRun']) && !is_bool($data['dryRun'])) {
            $this->response->setStatusCode(400);
            return json_encode([
                'error' => 'Bad Request',
                'message' => 'Field "dryRun" must be a boolean (true or false), not a string'
            ], JSON_THROW_ON_ERROR);
        }

        return null;
    }
}
