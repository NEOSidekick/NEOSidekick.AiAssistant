<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Controller;

use JsonException;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Security\Context as SecurityContext;
use NEOSidekick\AiAssistant\Exception\InvalidContentDimensionsException;
use NEOSidekick\AiAssistant\Exception\SelectBoxOptionsUnavailableException;
use NEOSidekick\AiAssistant\Exception\WorkspaceAccessDeniedException;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use NEOSidekick\AiAssistant\Service\ContentRepositoryProvider;
use NEOSidekick\AiAssistant\Service\SelectBox\SelectBoxConfiguration;
use NEOSidekick\AiAssistant\Service\SelectBox\SelectBoxOptionsResolver;
use NEOSidekick\AiAssistant\Service\SiteService;
use NEOSidekick\AiAssistant\Service\WorkspaceResolver;

/**
 * Lists the values an editor can choose for a select-box property of a node, as the Neos inspector
 * shows them, including options computed by a data source.
 *
 * The options are looked up by node and property, never by data source id, so the agent gets exactly
 * what the inspector would show for that node and cannot run data sources with made-up arguments
 * (ADR 0004). Data sources run as the authenticated editor.
 *
 * @noinspection PhpUnused
 */
class SelectOptionsApiController extends ActionController
{
    private const DEFAULT_LIMIT = 100;
    private const MAX_LIMIT = 500;

    /**
     * @Flow\Inject
     * @var SelectBoxOptionsResolver
     */
    protected $optionsResolver;

    /**
     * @Flow\Inject
     * @var ContentDimensionResolver
     */
    protected $contentDimensionResolver;

    /**
     * @Flow\Inject
     * @var WorkspaceResolver
     */
    protected $workspaceResolver;

    #[Flow\Inject]
    protected ContentRepositoryProvider $contentRepositoryProvider;

    #[Flow\Inject]
    protected SiteService $siteService;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * @var string[]
     */
    protected $supportedMediaTypes = ['application/json'];

    public function initializeAction(): void
    {
        $this->response->setContentType('application/json');
    }

    /**
     * @param string $propertyName The property of the node type
     * @param string $nodeId The node whose options are listed
     * @param string $parentNodeId For a node not created yet: the node it will be created in
     * @param string $nodeType For a node not created yet: its node type
     * @param string $workspace Empty, or the name of the token user's personal workspace; any other name is answered with 403
     * @param string $dimensions JSON-encoded dimensions, e.g. {"language":["de"]}
     * @param string $search Case-insensitive part of a label or value; applied before the limit
     * @param int $limit Most options returned (default 100, at most 500)
     * @return string JSON response
     * @throws JsonException
     * @Flow\SkipCsrfProtection
     */
    public function indexAction(
        string $propertyName = '',
        string $nodeId = '',
        string $parentNodeId = '',
        string $nodeType = '',
        string $workspace = '',
        string $dimensions = '{}',
        string $search = '',
        int $limit = self::DEFAULT_LIMIT
    ): string {
        if ($this->securityContext->getAccount() === null) {
            return $this->error(401, 'Unauthorized', null, 'Authentication required.');
        }
        if ($propertyName === '') {
            return $this->error(400, 'Bad Request', null, 'The parameter "propertyName" is required.');
        }
        if ($nodeId === '' && ($parentNodeId === '' || $nodeType === '')) {
            return $this->error(400, 'Bad Request', null, 'Pass "nodeId", or "parentNodeId" and "nodeType" for a node that is not created yet.');
        }

        $dimensionsArray = json_decode($dimensions, true);
        if (!is_array($dimensionsArray)) {
            return $this->error(400, 'Bad Request', null, 'The parameter "dimensions" must be a valid JSON object.');
        }
        try {
            $dimensionSpacePoint = $this->contentDimensionResolver->resolve(
                $dimensionsArray,
                'dimensions',
                $this->siteService->findSiteOfRequest(null, $this->request->getHttpRequest()->getUri()->getHost())
            );
        } catch (InvalidContentDimensionsException $e) {
            return $this->error(400, 'Bad Request', null, $e->getMessage());
        }
        try {
            $workspace = $this->workspaceResolver->resolveForReading($workspace);
        } catch (WorkspaceAccessDeniedException $e) {
            $this->response->setStatusCode(WorkspaceAccessDeniedException::STATUS_CODE);
            return $e->getResponseBody();
        }

        $lookupId = $nodeId !== '' ? $nodeId : $parentNodeId;
        $contentRepository = $this->contentRepositoryProvider->getContentRepository();
        // The subgraph takes its visibility from the editor's roles, so nodes the editor cannot read stay hidden, as in the Neos UI
        $subgraph = $contentRepository->getContentSubgraph(WorkspaceName::fromString($workspace), $dimensionSpacePoint);
        try {
            $node = $subgraph->findNodeById(NodeAggregateId::fromString($lookupId));
        } catch (\InvalidArgumentException) {
            $node = null;
        }
        if ($node === null) {
            return $this->error(404, 'Not Found', 'NODE_NOT_FOUND', sprintf('Node "%s" does not exist or the editor cannot see it.', $lookupId));
        }

        $targetNodeTypeName = $nodeId !== '' ? $node->nodeTypeName->value : $nodeType;
        try {
            $targetNodeType = $contentRepository->getNodeTypeManager()->getNodeType($targetNodeTypeName);
        } catch (\InvalidArgumentException) {
            $targetNodeType = null;
        }
        if ($targetNodeType === null) {
            return $this->error(422, 'Unprocessable Entity', 'UNKNOWN_NODE_TYPE', sprintf('Node type "%s" does not exist.', $targetNodeTypeName));
        }

        if (!array_key_exists($propertyName, $targetNodeType->getProperties())) {
            return $this->error(422, 'Unprocessable Entity', 'UNKNOWN_PROPERTY', sprintf('"%s" has no property "%s".', $targetNodeType->name->value, $propertyName));
        }
        $configuration = $this->optionsResolver->getConfiguration($targetNodeType, $propertyName);
        if ($configuration === null) {
            return $this->error(422, 'Unprocessable Entity', 'NOT_A_SELECT_BOX', sprintf('Property "%s" of "%s" is not a select box with options.', $propertyName, $targetNodeType->name->value));
        }

        $this->optionsResolver->setControllerContext($this->controllerContext);
        try {
            $options = $this->optionsResolver->getOptions($configuration, $node);
        } catch (SelectBoxOptionsUnavailableException $e) {
            $status = $e->getErrorCode() === SelectBoxOptionsUnavailableException::DATA_SOURCE_FORBIDDEN ? 403 : 422;
            return $this->error($status, $status === 403 ? 'Forbidden' : 'Unprocessable Entity', $e->getErrorCode(), $e->getMessage());
        }

        return $this->buildResponse($node, $nodeId !== '', $targetNodeType, $propertyName, $configuration, $options, $search, $limit);
    }

    /**
     * @param list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}> $options
     * @throws JsonException
     */
    protected function buildResponse(Node $node, bool $isExistingNode, NodeType $nodeType, string $propertyName, SelectBoxConfiguration $configuration, array $options, string $search, int $limit): string
    {
        $currentValue = $isExistingNode && $node->hasProperty($propertyName) ? $node->getProperty($propertyName) : null;
        $currentValue = is_scalar($currentValue) || is_array($currentValue) ? $currentValue : null;
        // The content repository reads a whole float back as int (it stores JSON without the fraction)
        if (is_int($currentValue) && !$configuration->multiple && in_array($configuration->propertyType, ['float', 'double'], true)) {
            $currentValue = (float)$currentValue;
        }
        $currentValueIsOption = $currentValue !== null && $this->isOption($currentValue, $options, $configuration->multiple);

        $needle = mb_strtolower(trim($search));
        if ($needle !== '') {
            $options = array_values(array_filter($options, static function (array $option) use ($needle): bool {
                $value = is_bool($option['value']) ? ($option['value'] ? 'true' : 'false') : (string)($option['value'] ?? '');
                return str_contains(mb_strtolower($option['label']), $needle) || str_contains(mb_strtolower($value), $needle);
            }));
        }
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $returned = array_slice($options, 0, $limit);

        return json_encode([
            'nodeId' => $isExistingNode ? $node->aggregateId->value : null,
            'parentNodeId' => $isExistingNode ? null : $node->aggregateId->value,
            'nodeType' => $nodeType->name->value,
            'propertyName' => $propertyName,
            'source' => $configuration->kind,
            'multiple' => $configuration->multiple,
            'allowEmpty' => $configuration->allowEmpty || $configuration->hasEmptyOption(),
            'valueType' => $configuration->propertyType,
            'currentValue' => $currentValue,
            'currentValueIsOption' => $currentValueIsOption,
            'totalCount' => count($options),
            'returnedCount' => count($returned),
            'truncated' => count($options) > count($returned),
            'options' => $returned,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}> $options
     */
    protected function isOption(mixed $value, array $options, bool $multiple): bool
    {
        $values = array_column($options, 'value');
        if ($multiple) {
            return is_array($value) && array_diff(array_map('strval', array_filter($value, 'is_scalar')), $values) === [];
        }

        return in_array($value, $values, true);
    }

    /**
     * @throws JsonException
     */
    protected function error(int $status, string $error, ?string $code, string $message): string
    {
        $this->response->setStatusCode($status);
        $body = ['error' => $error];
        if ($code !== null) {
            $body['code'] = $code;
        }
        $body['message'] = $message;

        return json_encode($body, JSON_THROW_ON_ERROR);
    }
}
