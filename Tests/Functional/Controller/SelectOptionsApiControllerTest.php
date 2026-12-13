<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Controller;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\ActionResponse;
use NEOSidekick\AiAssistant\Controller\SelectOptionsApiController;
use NEOSidekick\AiAssistant\Exception\WorkspaceAccessDeniedException;
use NEOSidekick\AiAssistant\Service\WorkspaceResolver;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

/**
 * `GET /neosidekick/api/select-options`: the values the Neos inspector offers for a select box of a
 * node, as NEOSidekick's get-select-options-tool asks for them.
 *
 * The node type `NEOSidekick.AiAssistant.Testing:SelectBoxes` has static, data-source and editor-only
 * select boxes; the data source is `CategoriesTestDataSource`. The controller is called directly with
 * the workspace resolver stubbed to the fixture's user workspace; which workspace a caller gets
 * through the HTTP stack is WorkspaceAccessTest's subject.
 */
class SelectOptionsApiControllerTest extends FunctionalTestCase
{
    private const NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:SelectBoxes';

    protected array $siteHosts = ['example.com'];

    /**
     * Off while the base class builds the content, which an unauthenticated test may not write; on for
     * the tests, because data sources need the editor's privilege `Neos.Neos:Backend.DataSource`.
     */
    protected $testableSecurityEnabled = false;

    private bool $roleAssigned = false;

    private NodeAggregateId $nodeId;
    private NodeAggregateId $collectionId;
    private ActionResponse $response;

    public function setUp(): void
    {
        $this->testableSecurityEnabled = false;
        parent::setUp();
        // The editor reads the user workspace through the content repository's authorization
        $this->assignCollaboratorRoleToEditors();
        $this->roleAssigned = true;
        $this->testableSecurityEnabled = true;
        $this->setupSecurity();
        $this->authenticateRoles(['Neos.Neos:Editor']);
    }

    public function tearDown(): void
    {
        if ($this->roleAssigned) {
            $this->unassignCollaboratorRoleFromEditors();
        }
        parent::tearDown();
    }

    protected function setUpContentInLive(): void
    {
        $page = $this->createPageWithImageNodes($this->getNodeByPath('/sites/example'), 'select-page', 'Select page', []);
        $this->collectionId = $this->subgraph()->findNodeByPath(NodeName::fromString('main'), $page->aggregateId)->aggregateId;
        $this->nodeId = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $this->nodeId,
            NodeTypeName::fromString(self::NODE_TYPE),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint()),
            $this->collectionId,
            initialPropertyValues: PropertyValuesToWrite::fromArray(['layout' => 'removed-option', 'ratio' => 2.0])
        )->withNodeName(NodeName::fromString('teaser')));
    }

    #[Test]
    public function staticOptionsAreListedWithTheCurrentValue(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeId->value, 'propertyName' => 'layout']);

        self::assertSame('static', $data['source']);
        self::assertFalse($data['multiple']);
        self::assertSame('string', $data['valueType']);
        self::assertSame('removed-option', $data['currentValue']);
        self::assertFalse($data['currentValueIsOption']);
        self::assertSame(['wide', 'narrow', 'old'], array_column($data['options'], 'value'));
        self::assertTrue($data['options'][2]['disabled']);
    }

    #[Test]
    public function integerOptionsAreIntegersAndAllowEmptyAddsNull(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeId->value, 'propertyName' => 'columns']);

        self::assertSame([2, 3, null], array_column($data['options'], 'value'));
        self::assertTrue($data['allowEmpty']);
    }

    #[Test]
    public function aWholeFloatIsTheFloatOption(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeId->value, 'propertyName' => 'ratio']);

        self::assertSame([1.5, 2.0], array_column($data['options'], 'value'));
        self::assertSame(2.0, $data['currentValue']);
        self::assertTrue($data['currentValueIsOption']);
    }

    #[Test]
    public function dataSourceOptionsAreComputedForTheNode(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeId->value, 'propertyName' => 'category']);

        self::assertSame('dataSource', $data['source']);
        self::assertSame(['news', 'cat-teaser', 'archived'], array_column($data['options'], 'value'));
        self::assertSame('Fixed', $data['options'][0]['group']);
    }

    #[Test]
    public function aNodeNotCreatedYetGetsTheOptionsOfItsParent(): void
    {
        $data = $this->successfulAnswer(['parentNodeId' => $this->collectionId->value, 'nodeType' => self::NODE_TYPE, 'propertyName' => 'category']);

        self::assertSame(['news', 'cat-main', 'archived'], array_column($data['options'], 'value'));
        self::assertNull($data['currentValue']);
        self::assertNull($data['nodeId']);
        self::assertSame($this->collectionId->value, $data['parentNodeId']);
    }

    #[Test]
    public function searchAndLimitAreAppliedAfterTheOptionsAreComputed(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeId->value, 'propertyName' => 'layout', 'search' => 'NAR']);
        self::assertSame(['narrow'], array_column($data['options'], 'value'));

        $data = $this->successfulAnswer(['nodeId' => $this->nodeId->value, 'propertyName' => 'layout', 'limit' => 1]);
        self::assertSame(3, $data['totalCount']);
        self::assertSame(1, $data['returnedCount']);
        self::assertTrue($data['truncated']);
    }

    /**
     * @param array<string, mixed> $query
     */
    #[Test]
    #[DataProvider('refusals')]
    public function refusalsCarryACode(array $query, int $expectedStatus, string $expectedCode): void
    {
        $answer = $this->call($query + ['nodeId' => $this->nodeId->value]);

        self::assertSame($expectedStatus, $this->response->getStatusCode(), json_encode($answer));
        self::assertSame($expectedCode, $answer['code']);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function refusals(): array
    {
        return [
            'editor-only options' => [['propertyName' => 'feed'], 422, 'UNSUPPORTED_SOURCE'],
            'no select box' => [['propertyName' => 'title'], 422, 'NOT_A_SELECT_BOX'],
            'unknown property' => [['propertyName' => 'nothing'], 422, 'UNKNOWN_PROPERTY'],
            'unknown node' => [['propertyName' => 'layout', 'nodeId' => '00000000-0000-0000-0000-000000000000'], 404, 'NODE_NOT_FOUND'],
            'not a node id' => [['propertyName' => 'layout', 'nodeId' => 'Not an identifier!'], 404, 'NODE_NOT_FOUND'],
        ];
    }

    #[Test]
    public function anUnknownNodeTypeOfANewNodeIsRefused(): void
    {
        $answer = $this->call(['parentNodeId' => $this->collectionId->value, 'nodeType' => 'Vendor.Site:Nothing', 'propertyName' => 'layout']);

        self::assertSame(422, $this->response->getStatusCode());
        self::assertSame('UNKNOWN_NODE_TYPE', $answer['code']);
    }

    #[Test]
    public function anotherUsersWorkspaceIsRefusedWithoutNamingIt(): void
    {
        $answer = $this->call(['nodeId' => $this->nodeId->value, 'propertyName' => 'layout', 'workspace' => 'user-other'], refuseWorkspace: true);

        self::assertSame(403, $this->response->getStatusCode());
        self::assertStringNotContainsString('user-other', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function successfulAnswer(array $query): array
    {
        $answer = $this->call($query);
        self::assertSame(200, $this->response->getStatusCode(), json_encode($answer));

        return $answer;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function call(array $query, bool $refuseWorkspace = false): array
    {
        $controller = $this->objectManager->get(SelectOptionsApiController::class);
        $workspaceResolver = $this->createMock(WorkspaceResolver::class);
        if ($refuseWorkspace) {
            $workspaceResolver->method('resolveForReading')->willThrowException(new WorkspaceAccessDeniedException());
        } else {
            $workspaceResolver->method('resolveForReading')->willReturn($this->currentUserWorkspace);
        }
        $this->response = new ActionResponse();
        $properties = [
            'request' => ActionRequest::fromHttpRequest(new ServerRequest('GET', 'https://example.com/neosidekick/api/select-options')),
            'response' => $this->response,
            'workspaceResolver' => $workspaceResolver,
            'controllerContext' => $this->createControllerContextForDomain('example.com'),
        ];
        foreach ($properties as $name => $value) {
            (new ReflectionProperty(SelectOptionsApiController::class, $name))->setValue($controller, $value);
        }
        $language = $this->primaryLanguage();
        $query += [
            'dimensions' => json_encode($language === null ? new \stdClass() : [$this->languageDimensionId()->value => [$language]], JSON_THROW_ON_ERROR),
        ];

        return json_decode($controller->indexAction(
            propertyName: $query['propertyName'] ?? '',
            nodeId: $query['nodeId'] ?? '',
            parentNodeId: $query['parentNodeId'] ?? '',
            nodeType: $query['nodeType'] ?? '',
            workspace: $query['workspace'] ?? '',
            dimensions: $query['dimensions'],
            search: $query['search'] ?? '',
            limit: $query['limit'] ?? 100
        ), true, 512, JSON_THROW_ON_ERROR);
    }
}
