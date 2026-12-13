<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Controller;

use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Neos\Domain\Service\UserService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * `GET /neosidekick/api/select-options`: the values the Neos inspector offers for a select box of a
 * node, as NEOSidekick's get-select-options-tool asks for them.
 *
 * The node type `NEOSidekick.AiAssistant.Testing:SelectBoxes` has static, data-source and editor-only
 * select boxes; the data source is `CategoriesTestDataSource`.
 */
class SelectOptionsApiControllerTest extends FunctionalTestCase
{
    private const NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:SelectBoxes';
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Page';

    protected $testableSecurityEnabled = true;
    protected array $dimensions = ['de'];
    protected array $siteHosts = ['example.com'];

    private string $nodeIdentifier;
    private string $collectionIdentifier;
    private string $editorName;
    private string $otherWorkspace;

    public function setUp(): void
    {
        parent::setUp();

        $page = $this->rootNode->getNode('/sites/example')->createNode('select-page', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $page->setProperty('title', 'Select page');
        $node = $page->getNode('main')->createNode('teaser', $this->nodeTypeManager->getNodeType(self::NODE_TYPE));
        $node->setProperty('layout', 'removed-option');
        $this->nodeIdentifier = $node->getIdentifier();
        $this->collectionIdentifier = $page->getNode('main')->getIdentifier();

        $suffix = substr(md5(uniqid('', true)), 0, 8);
        $this->editorName = 'soeditor' . $suffix;
        $this->otherWorkspace = 'user-soother' . $suffix;
        $userService = $this->objectManager->get(UserService::class);
        $userService->createUser($this->editorName, 'password', 'Select', 'Editor', ['Neos.Neos:Editor']);
        $userService->createUser('soother' . $suffix, 'password', 'Other', 'Editor', ['Neos.Neos:Editor']);

        $this->securityContext->withoutAuthorizationChecks(function (): void {
            $this->saveNodesAndTearDownRootNodeAndRepository();
            $this->setUpRootNodeAndRepository();
        });
        $this->authenticateAccount($this->editorAccount());
    }

    /** @test */
    public function staticOptionsAreListedWithTheCurrentValue(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeIdentifier, 'propertyName' => 'layout']);

        self::assertSame('static', $data['source']);
        self::assertFalse($data['multiple']);
        self::assertSame('string', $data['valueType']);
        self::assertSame('removed-option', $data['currentValue']);
        self::assertFalse($data['currentValueIsOption']);
        self::assertSame(['wide', 'narrow', 'old'], array_column($data['options'], 'value'));
        self::assertTrue($data['options'][2]['disabled']);
    }

    /** @test */
    public function integerOptionsAreIntegersAndAllowEmptyAddsNull(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeIdentifier, 'propertyName' => 'columns']);

        self::assertSame([2, 3, null], array_column($data['options'], 'value'));
        self::assertTrue($data['allowEmpty']);
    }

    /** @test */
    public function dataSourceOptionsAreComputedForTheNode(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeIdentifier, 'propertyName' => 'category']);

        self::assertSame('dataSource', $data['source']);
        self::assertSame(['news', 'cat-teaser', 'archived'], array_column($data['options'], 'value'));
        self::assertSame('Fixed', $data['options'][0]['group']);
    }

    /** @test */
    public function aNodeNotCreatedYetGetsTheOptionsOfItsParent(): void
    {
        $data = $this->successfulAnswer(['parentNodeId' => $this->collectionIdentifier, 'nodeType' => self::NODE_TYPE, 'propertyName' => 'category']);

        self::assertSame(['news', 'cat-main', 'archived'], array_column($data['options'], 'value'));
        self::assertNull($data['currentValue']);
    }

    /** @test */
    public function searchAndLimitAreAppliedAfterTheOptionsAreComputed(): void
    {
        $data = $this->successfulAnswer(['nodeId' => $this->nodeIdentifier, 'propertyName' => 'layout', 'search' => 'NAR']);
        self::assertSame(['narrow'], array_column($data['options'], 'value'));

        $data = $this->successfulAnswer(['nodeId' => $this->nodeIdentifier, 'propertyName' => 'layout', 'limit' => 1]);
        self::assertSame(3, $data['totalCount']);
        self::assertSame(1, $data['returnedCount']);
        self::assertTrue($data['truncated']);
    }

    /**
     * @test
     * @dataProvider refusals
     * @param array<string, mixed> $query
     */
    public function refusalsCarryACode(array $query, int $expectedStatus, string $expectedCode): void
    {
        $response = $this->selectOptions($query + ['nodeId' => $this->nodeIdentifier]);

        $body = (string)$response->getBody();
        self::assertSame($expectedStatus, $response->getStatusCode(), $body);
        self::assertSame($expectedCode, json_decode($body, true, 512, JSON_THROW_ON_ERROR)['code']);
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
        ];
    }

    /** @test */
    public function anotherUsersWorkspaceIsRefusedWithoutNamingIt(): void
    {
        $response = $this->selectOptions(['nodeId' => $this->nodeIdentifier, 'propertyName' => 'layout', 'workspace' => $this->otherWorkspace]);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString($this->otherWorkspace, (string)$response->getBody());
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function successfulAnswer(array $query): array
    {
        $response = $this->selectOptions($query);
        $body = (string)$response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function selectOptions(array $query): ResponseInterface
    {
        return $this->browser->request('http://example.com/neosidekick/api/select-options?' . http_build_query($query + ['dimensions' => '{"language":["de"]}']));
    }

    private function editorAccount(): Account
    {
        return $this->objectManager->get(AccountRepository::class)
            ->findByAccountIdentifierAndAuthenticationProviderName($this->editorName, 'Neos.Neos:Backend');
    }
}
