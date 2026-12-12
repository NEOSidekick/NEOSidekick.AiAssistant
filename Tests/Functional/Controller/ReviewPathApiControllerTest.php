<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Controller;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\ActionResponse;
use NEOSidekick\AiAssistant\Controller\ReviewPathApiController;
use NEOSidekick\AiAssistant\Service\WorkspaceResolver;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

/**
 * What `POST /neosidekick/api/review-path` answers for the pages it is given.
 *
 * The controller is called directly with the workspace resolver stubbed to the fixture's user
 * workspace; which workspace a caller gets through the HTTP stack is WorkspaceAccessTest's subject.
 */
class ReviewPathApiControllerTest extends FunctionalTestCase
{
    private const PAGE_PATH = '/sites/example/review';

    protected array $siteHosts = ['example.com'];

    private string $pageId;
    private string $contentCollectionId;
    private ActionResponse $response;

    protected function setUpContentInLive(): void
    {
        $page = $this->createPageWithImageNodes($this->getNodeByPath('/sites/example'), 'review', 'Review', []);
        $this->pageId = $page->aggregateId->value;
        $this->contentCollectionId = $this->getNodeByPath(self::PAGE_PATH . '/main')->aggregateId->value;
    }

    #[Test]
    public function aPageGetsTheReviewOfTheOwnWorkspace(): void
    {
        $answer = $this->call(['workspace' => '', 'pages' => [['nodeId' => $this->pageId, 'dimensions' => $this->dimensions()]]]);

        self::assertSame(200, $this->response->getStatusCode());
        self::assertStringStartsWith('/neos/management/workspace-review?', $answer['reviewPath']);
        parse_str((string)parse_url($answer['reviewPath'], PHP_URL_QUERY), $query);
        self::assertSame(
            [
                'moduleArguments' => [
                    '@action' => 'show',
                    'workspace' => $this->currentUserWorkspace,
                    'documents' => [$this->addressForPath(self::PAGE_PATH, $this->currentUserWorkspace)],
                ],
            ],
            $query
        );
        self::assertSame(
            [['nodeId' => $this->pageId, 'path' => '/<Neos.Neos:Sites>/example/review', 'dimensions' => $this->dimensionChains()]],
            $answer['pages']
        );
        unset($answer['reviewPath']);
        self::assertStringNotContainsString($this->currentUserWorkspace, json_encode($answer, JSON_THROW_ON_ERROR), 'Only reviewPath names the workspace');
    }

    #[Test]
    public function aVariantNamedTwiceIsListedOnce(): void
    {
        $page = ['nodeId' => $this->pageId, 'dimensions' => $this->dimensions()];

        $answer = $this->call(['pages' => [$page, $page]]);

        self::assertSame(200, $this->response->getStatusCode());
        self::assertCount(1, $answer['pages']);
        parse_str((string)parse_url($answer['reviewPath'], PHP_URL_QUERY), $query);
        self::assertCount(1, $query['moduleArguments']['documents']);
    }

    #[Test]
    public function twoLanguagesAreTwoVariants(): void
    {
        $secondaryLanguage = $this->secondaryLanguage();
        // A variant needs its parent in the same language
        foreach (['/sites/example', self::PAGE_PATH] as $path) {
            $this->createLanguageVariant($this->getNodeByPath($path, $this->currentUserWorkspace), $secondaryLanguage, $this->currentUserWorkspace);
        }
        $dimensionName = $this->languageDimensionId()->value;

        $answer = $this->call(['pages' => [
            ['nodeId' => $this->pageId, 'dimensions' => $this->dimensions()],
            ['nodeId' => $this->pageId, 'dimensions' => [$dimensionName => [$secondaryLanguage]]],
        ]]);

        self::assertSame(200, $this->response->getStatusCode(), json_encode($answer));
        self::assertSame([$this->primaryLanguage(), $secondaryLanguage], array_map(static fn (array $page) => $page['dimensions'][$dimensionName][0], $answer['pages']));
        parse_str((string)parse_url($answer['reviewPath'], PHP_URL_QUERY), $query);
        self::assertSame(
            [$this->addressForPath(self::PAGE_PATH, $this->currentUserWorkspace), $this->addressForPath(self::PAGE_PATH, $this->currentUserWorkspace, $secondaryLanguage)],
            $query['moduleArguments']['documents']
        );
    }

    #[Test]
    public function aPageThatOnlyExistsInAnotherLanguageIsNamed(): void
    {
        $secondaryLanguage = $this->secondaryLanguage();

        $answer = $this->call(['pages' => [
            ['nodeId' => $this->pageId, 'dimensions' => $this->dimensions()],
            ['nodeId' => $this->pageId, 'dimensions' => [$this->languageDimensionId()->value => [$secondaryLanguage]]],
        ]]);

        self::assertSame(422, $this->response->getStatusCode());
        self::assertSame($this->pageId, $answer['nodeId']);
    }

    #[Test]
    public function anUnknownIdentifierOrAContentNodeIsNamed(): void
    {
        foreach (['8f9e0d1c-0000-4000-8000-000000000099', 'Not an identifier!', $this->contentCollectionId] as $nodeId) {
            $answer = $this->call(['pages' => [
                ['nodeId' => $this->pageId, 'dimensions' => $this->dimensions()],
                ['nodeId' => $nodeId, 'dimensions' => $this->dimensions()],
            ]]);

            self::assertSame(422, $this->response->getStatusCode(), $nodeId);
            self::assertSame($nodeId, $answer['nodeId']);
            self::assertArrayNotHasKey('reviewPath', $answer);
            self::assertStringNotContainsString($this->currentUserWorkspace, $answer['message']);
        }
    }

    /**
     * @param array<string, mixed>|list<mixed> $body
     */
    #[Test]
    #[DataProvider('malformedBodies')]
    public function aMalformedRequestIsABadRequest(array $body): void
    {
        $answer = $this->call($body);

        self::assertSame(400, $this->response->getStatusCode());
        self::assertSame('Bad Request', $answer['error']);
    }

    /**
     * @return array<string, array{array<mixed>}>
     */
    public static function malformedBodies(): array
    {
        return [
            'no pages' => [['workspace' => '']],
            'empty pages' => [['pages' => []]],
            'pages not a list' => [['pages' => ['nodeId' => 'abc']]],
            'more than 40 pages' => [['pages' => array_fill(0, ReviewPathApiController::MAX_PAGES + 1, ['nodeId' => 'abc'])]],
            'page without nodeId' => [['pages' => [['dimensions' => []]]]],
            'body is a list' => [[['nodeId' => 'abc']]],
            'unknown dimension' => [['pages' => [['nodeId' => 'abc', 'dimensions' => ['no-such-dimension' => ['x']]]]]],
        ];
    }

    #[Test]
    public function invalidJsonIsABadRequest(): void
    {
        $answer = $this->callWithRawBody('{"pages": [');

        self::assertSame(400, $this->response->getStatusCode());
        self::assertSame('Bad Request', $answer['error']);
    }

    /**
     * @param array<mixed> $body
     * @return array<string, mixed>
     */
    private function call(array $body): array
    {
        return $this->callWithRawBody(json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function callWithRawBody(string $body): array
    {
        $controller = $this->objectManager->get(ReviewPathApiController::class);
        $workspaceResolver = $this->createMock(WorkspaceResolver::class);
        $workspaceResolver->method('resolveForReading')->willReturn($this->currentUserWorkspace);
        $this->response = new ActionResponse();
        $properties = [
            'request' => ActionRequest::fromHttpRequest(new ServerRequest('POST', 'https://example.com/neosidekick/api/review-path', ['Content-Type' => 'application/json'], $body)),
            'response' => $this->response,
            'workspaceResolver' => $workspaceResolver,
            'uriBuilder' => $this->createControllerContextForDomain('example.com')->getUriBuilder(),
        ];
        foreach ($properties as $name => $value) {
            (new ReflectionProperty(ReviewPathApiController::class, $name))->setValue($controller, $value);
        }

        return json_decode($controller->buildAction(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The dimensions the fixture page was created in, as the API takes them.
     *
     * @return array<string, array<int, string>>|object
     */
    private function dimensions(): array|object
    {
        $language = $this->primaryLanguage();

        return $language === null ? new \stdClass() : [$this->languageDimensionId()->value => [$language]];
    }

    /**
     * The dimensions the answer names for the fixture page: every value with its fallback chain.
     *
     * @return array<string, array<int, string>>
     */
    private function dimensionChains(): array
    {
        $language = $this->primaryLanguage();
        if ($language === null) {
            return [];
        }
        $dimension = $this->contentRepository->getContentDimensionSource()->getDimension($this->languageDimensionId());
        $chain = [];
        for ($value = $dimension->getValue($language); $value !== null; $value = $dimension->getGeneralization($value)) {
            $chain[] = $value->value;
        }

        return [$this->languageDimensionId()->value => $chain];
    }
}
