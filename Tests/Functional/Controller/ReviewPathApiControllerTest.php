<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Controller;

use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Neos\Domain\Service\UserService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * `POST /neosidekick/api/review-path`: the review page of the own workspace for a set of page
 * variants, as NEOSidekick's get-review-link-tool asks for it.
 *
 * The requests go through Flow's HTTP stack as an editor. Refused workspaces are covered by
 * WorkspaceAccessTest together with the other endpoints.
 */
class ReviewPathApiControllerTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Page';

    protected $testableSecurityEnabled = true;
    protected array $dimensions = ['de'];
    protected array $siteHosts = ['example.com'];

    private string $pageIdentifier;
    private string $subpageIdentifier;
    private string $contentCollectionIdentifier;
    private string $editorName;
    private string $ownWorkspace;

    public function setUp(): void
    {
        parent::setUp();

        $page = $this->rootNode->getNode('/sites/example')->createNode(
            'review-page',
            $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE)
        );
        $page->setProperty('title', 'Review page');
        $this->pageIdentifier = $page->getIdentifier();
        $this->contentCollectionIdentifier = $page->getNode('main')->getIdentifier();

        $subpage = $page->createNode('subpage', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $subpage->setProperty('title', 'Subpage');
        $this->subpageIdentifier = $subpage->getIdentifier();

        // The page also exists in English, so en_UK finds it through its fallback chain
        $englishContext = $this->contextFactory->create(['workspaceName' => 'live', 'dimensions' => ['language' => ['en']], 'targetDimensions' => ['language' => 'en']]);
        $englishContext->adoptNode($page);

        $suffix = substr(md5(uniqid('', true)), 0, 8);
        $this->editorName = 'rpeditor' . $suffix;
        $this->ownWorkspace = 'user-' . $this->editorName;
        $this->objectManager->get(UserService::class)->createUser($this->editorName, 'password', 'Review', 'Editor', ['Neos.Neos:Editor']);

        $this->resetContentRepositoryState();
        $this->authenticateAccount($this->editorAccount());
    }

    /** @test */
    public function theAnswerListsEveryPageWithItsPathAndDimensionChainAndOpensTheReviewOfTheOwnWorkspace(): void
    {
        $response = $this->reviewPath(['workspace' => '', 'pages' => [
            ['nodeId' => $this->pageIdentifier, 'dimensions' => ['language' => ['de']]],
            ['nodeId' => $this->pageIdentifier, 'dimensions' => ['language' => ['en_UK']]],
            ['nodeId' => $this->subpageIdentifier, 'dimensions' => new \stdClass()],
        ]]);

        $body = (string)$response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $germanChain = $this->presetValues('de');

        self::assertSame([
            ['nodeId' => $this->pageIdentifier, 'path' => '/sites/example/review-page', 'dimensions' => ['language' => $germanChain]],
            ['nodeId' => $this->pageIdentifier, 'path' => '/sites/example/review-page', 'dimensions' => ['language' => ['en_UK', 'en']]],
            ['nodeId' => $this->subpageIdentifier, 'path' => '/sites/example/review-page/subpage', 'dimensions' => ['language' => $germanChain]],
        ], $data['pages']);

        self::assertStringStartsWith('/neos/management/workspaces/show?', $data['reviewPath']);
        self::assertStringNotContainsString('presentation', $data['reviewPath']);
        parse_str((string)parse_url($data['reviewPath'], PHP_URL_QUERY), $query);
        self::assertSame([
            'moduleArguments' => [
                'workspace' => ['__identity' => $this->ownWorkspace],
                'documents' => [
                    '/sites/example/review-page@' . $this->ownWorkspace . ';language=' . implode(',', $germanChain),
                    '/sites/example/review-page@' . $this->ownWorkspace . ';language=en_UK,en',
                    '/sites/example/review-page/subpage@' . $this->ownWorkspace . ';language=' . implode(',', $germanChain),
                ],
            ],
        ], $query);

        // The workspace name is part of the review address and nowhere else in the answer
        unset($data['reviewPath']);
        self::assertStringNotContainsString($this->ownWorkspace, json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @test */
    public function aPageVariantNamedTwiceIsListedOnce(): void
    {
        $data = $this->successfulAnswer(['pages' => [
            ['nodeId' => $this->pageIdentifier],
            ['nodeId' => $this->pageIdentifier, 'dimensions' => ['language' => ['de']]],
        ]]);

        self::assertCount(1, $data['pages']);
        parse_str((string)parse_url($data['reviewPath'], PHP_URL_QUERY), $query);
        self::assertCount(1, $query['moduleArguments']['documents']);
    }

    /**
     * @test
     * @dataProvider pagesThatAreNotThere
     */
    public function aPageThatIsNotThereInItsDimensionsIsA422ThatNamesIt(string $kind): void
    {
        $nodeId = match ($kind) {
            'unknown identifier' => 'a1b2c3d4-0000-4000-8000-000000000000',
            'content element' => $this->contentCollectionIdentifier,
            'missing language variant' => $this->subpageIdentifier,
        };
        $dimensions = $kind === 'missing language variant' ? ['language' => ['en']] : ['language' => ['de']];

        $response = $this->reviewPath(['pages' => [
            ['nodeId' => $this->pageIdentifier],
            ['nodeId' => $nodeId, 'dimensions' => $dimensions],
        ]]);

        $body = (string)$response->getBody();
        self::assertSame(422, $response->getStatusCode(), $body);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($nodeId, $data['nodeId']);
        self::assertIsString($data['message']);
        self::assertArrayNotHasKey('reviewPath', $data);
        self::assertStringNotContainsString($this->ownWorkspace, $body);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pagesThatAreNotThere(): array
    {
        return [
            'unknown identifier' => ['unknown identifier'],
            'content element' => ['content element'],
            'missing language variant' => ['missing language variant'],
        ];
    }

    /**
     * @test
     * @dataProvider malformedBodies
     */
    public function aMalformedRequestIsA400WithoutNodeId(string $body): void
    {
        $response = $this->browser->request('http://example.com/neosidekick/api/review-path', 'POST', [], [], [], $body);

        $responseBody = (string)$response->getBody();
        self::assertSame(400, $response->getStatusCode(), $responseBody);
        $data = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Bad Request', $data['error']);
        self::assertIsString($data['message']);
        self::assertArrayNotHasKey('nodeId', $data);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedBodies(): array
    {
        $page = ['nodeId' => 'a1b2c3d4-0000-4000-8000-000000000000'];

        return [
            'invalid JSON' => ['{"pages": '],
            'not an object' => ['[1, 2]'],
            'no pages' => ['{"workspace": ""}'],
            'empty pages' => ['{"pages": []}'],
            'more than 40 pages' => [json_encode(['pages' => array_fill(0, 41, $page)])],
            'pages is an object' => ['{"pages": {"nodeId": "x"}}'],
            'page without nodeId' => ['{"pages": [{"dimensions": {}}]}'],
            'empty nodeId' => ['{"pages": [{"nodeId": " "}]}'],
            'dimensions as a list' => ['{"pages": [{"nodeId": "x", "dimensions": ["de"]}]}'],
            'unknown dimension value' => ['{"pages": [{"nodeId": "x", "dimensions": {"language": ["xx"]}}]}'],
        ];
    }

    /**
     * The fallback chain of a language preset as the distribution configures it: the Neos test
     * settings give "de" a longer chain than this package's own ones.
     *
     * @return array<int, string>
     */
    private function presetValues(string $presetKey): array
    {
        return $this->objectManager->get(ConfigurationManager::class)->getConfiguration(
            ConfigurationManager::CONFIGURATION_TYPE_SETTINGS,
            'Neos.ContentRepository.contentDimensions.language.presets.' . $presetKey . '.values'
        );
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function successfulAnswer(array $body): array
    {
        $response = $this->reviewPath($body);
        $responseBody = (string)$response->getBody();
        self::assertSame(200, $response->getStatusCode(), $responseBody);

        return json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function reviewPath(array $body): ResponseInterface
    {
        return $this->browser->request(
            'http://example.com/neosidekick/api/review-path',
            'POST',
            [],
            [],
            [],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }

    private function editorAccount(): Account
    {
        return $this->objectManager->get(AccountRepository::class)
            ->findByAccountIdentifierAndAuthenticationProviderName($this->editorName, 'Neos.Neos:Backend');
    }

    /**
     * Flushes to the database and starts with a fresh content repository state. The base class
     * builds a context for a fixture workspace the editor has no access to, hence the bypass.
     */
    private function resetContentRepositoryState(): void
    {
        $this->securityContext->withoutAuthorizationChecks(function (): void {
            $this->saveNodesAndTearDownRootNodeAndRepository();
            $this->setUpRootNodeAndRepository();
        });
    }

    public function tearDown(): void
    {
        $this->securityContext->withoutAuthorizationChecks(function (): void {
            parent::tearDown();
        });
    }
}
