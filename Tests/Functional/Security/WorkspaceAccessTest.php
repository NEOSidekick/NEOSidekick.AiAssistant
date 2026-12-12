<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Security;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\Flow\Http\Client\Browser;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Service\UserService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * "One credential, one workspace": every API endpoint that takes a workspace works in the personal
 * workspace of the authenticated user and refuses every other name with one and the same 403.
 *
 * The requests go through Flow's HTTP stack (routing, firewall, controller) as an editor, so the
 * tests pin what a caller of the API gets, not only what the resolver returns.
 */
class WorkspaceAccessTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Page';
    private const ORIGINAL_TITLE = 'Workspace access original';
    private const CHANGED_TITLE = 'Workspace access changed';
    // Contains the original title, so the search for it finds the draft too
    private const DRAFT_TITLE = 'Workspace access original, own draft';

    private const INTERNAL_WORKSPACE = 'ws-access-internal';
    private const PRIVATE_WORKSPACE = 'ws-access-private';
    private const MISSING_WORKSPACE = 'ws-access-missing';

    /**
     * The exact answer of the spec. It names no workspace and is the same for "forbidden" and
     * "does not exist".
     */
    private const FORBIDDEN_BODY = [
        'error' => 'Forbidden',
        'message' => 'This connection can only use its own workspace, but the request named a different one. Nothing was read or changed. This is a technical error in the connection and not caused by the page or by your input, so retrying will not help. Tell the editor that a technical error occurred.',
    ];

    private const READ_ENDPOINTS = ['document-nodes', 'node-tree', 'search-nodes', 'getpreview', 'review-path'];
    private const ALL_ENDPOINTS = ['document-nodes', 'node-tree', 'search-nodes', 'getpreview', 'review-path', 'apply-patches'];

    protected $testableSecurityEnabled = true;
    protected array $dimensions = ['de'];
    protected array $siteHosts = ['example.com'];

    private string $pageIdentifier;
    private string $editorName;
    private string $ownWorkspace;
    private string $otherPersonalWorkspace;

    public function setUp(): void
    {
        parent::setUp();

        $page = $this->rootNode->getNode('/sites/example')->createNode(
            'workspace-access',
            $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE)
        );
        $page->setProperty('title', self::ORIGINAL_TITLE);
        $this->pageIdentifier = $page->getIdentifier();

        // Neos creates the personal workspace together with the user
        $suffix = substr(md5(uniqid('', true)), 0, 8);
        $this->editorName = 'wseditor' . $suffix;
        $this->ownWorkspace = 'user-' . $this->editorName;
        $this->otherPersonalWorkspace = 'user-wsother' . $suffix;
        $userService = $this->objectManager->get(UserService::class);
        $userService->createUser($this->editorName, 'password', 'Workspace', 'Editor', ['Neos.Neos:Editor']);
        $otherUser = $userService->createUser('wsother' . $suffix, 'password', 'Other', 'Editor', ['Neos.Neos:Editor']);

        $this->workspaceRepository->add(new Workspace(self::INTERNAL_WORKSPACE, $this->liveWorkspace));
        $this->workspaceRepository->add(new Workspace(self::PRIVATE_WORKSPACE, $this->liveWorkspace, $otherUser));

        $this->resetContentRepositoryState();
        $this->authenticateAccount($this->editorAccount());
    }

    /**
     * @test
     * @dataProvider allEndpoints
     */
    public function anEmptyWorkspaceIsThePersonalWorkspace(string $endpoint): void
    {
        $this->writeDraftTitleInOwnWorkspace();

        $this->assertWorksInOwnWorkspace($endpoint, $this->call($endpoint, ''), self::DRAFT_TITLE);
    }

    /**
     * @test
     * @dataProvider allEndpoints
     */
    public function theNameOfThePersonalWorkspaceIsAccepted(string $endpoint): void
    {
        $this->writeDraftTitleInOwnWorkspace();

        $this->assertWorksInOwnWorkspace($endpoint, $this->call($endpoint, $this->ownWorkspace), self::DRAFT_TITLE);
    }

    /**
     * @test
     * @dataProvider readEndpoints
     */
    public function aReadCallWithoutTheParameterIsThePersonalWorkspace(string $endpoint): void
    {
        $this->writeDraftTitleInOwnWorkspace();

        $this->assertWorksInOwnWorkspace($endpoint, $this->call($endpoint, null), self::DRAFT_TITLE);
    }

    /**
     * @test
     * @dataProvider foreignWorkspacesAtAllEndpoints
     */
    public function everyOtherWorkspaceIsRefusedWithTheSameAnswer(string $endpoint, string $foreignWorkspace): void
    {
        $workspaceName = $this->foreignWorkspaceName($foreignWorkspace);
        $nodeDataCount = $this->nodeDataRepository->countAll();

        $response = $this->call($endpoint, $workspaceName);

        self::assertSame(403, $response->getStatusCode());
        $body = (string)$response->getBody();
        self::assertSame(self::FORBIDDEN_BODY, json_decode($body, true, 512, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($workspaceName, $body);

        $this->resetContentRepositoryState();
        self::assertSame($nodeDataCount, $this->nodeDataRepository->countAll(), 'nothing was written');
        self::assertSame(self::ORIGINAL_TITLE, $this->titleIn('live'));
        self::assertSame(self::ORIGINAL_TITLE, $this->titleIn($this->ownWorkspace));
        // Neos 8 creates a workspace as soon as a content context is built for its name
        self::assertNull($this->workspaceRepository->findOneByName(self::MISSING_WORKSPACE));
    }

    /**
     * @test
     */
    public function applyPatchesRefusesAWorkspaceThatIsNotAString(): void
    {
        $response = $this->applyPatches(['workspace' => ['live'], 'patches' => [$this->titlePatch()]]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(self::FORBIDDEN_BODY, json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @test
     * @dataProvider allEndpoints
     */
    public function aMissingPersonalWorkspaceIsCreated(string $endpoint): void
    {
        $this->removeOwnWorkspace();

        $this->assertWorksInOwnWorkspace($endpoint, $this->call($endpoint, ''), self::ORIGINAL_TITLE);

        $this->resetContentRepositoryState();
        $workspace = $this->workspaceRepository->findOneByName($this->ownWorkspace);
        self::assertInstanceOf(Workspace::class, $workspace);
        self::assertSame('live', $workspace->getBaseWorkspace()->getName());
        self::assertInstanceOf(User::class, $workspace->getOwner());
        self::assertSame(
            $this->persistenceManager->getIdentifierByObject($this->objectManager->get(UserService::class)->getUser($this->editorName)),
            $this->persistenceManager->getIdentifierByObject($workspace->getOwner())
        );
    }

    /**
     * The second layer: a workspace that carries the personal name but belongs to someone else is
     * not the own workspace, whatever the name comparison says.
     *
     * @test
     * @dataProvider allEndpoints
     */
    public function aWorkspaceWithThePersonalNameButAnotherOwnerIsRefused(string $endpoint): void
    {
        $this->removeOwnWorkspace();
        $otherUser = $this->workspaceRepository->findOneByName(self::PRIVATE_WORKSPACE)->getOwner();
        $this->workspaceRepository->add(new Workspace($this->ownWorkspace, $this->liveWorkspace, $otherUser));
        $this->resetContentRepositoryState();

        $response = $this->call($endpoint, '');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(self::FORBIDDEN_BODY, json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
        $this->resetContentRepositoryState();
        self::assertSame(self::ORIGINAL_TITLE, $this->titleIn('live'));
    }

    /**
     * Neos lets every editor read a workspace without an owner, so only the owner comparison of
     * the write path stops this one.
     *
     * @test
     */
    public function applyPatchesDoesNotWriteIntoAWorkspaceWithThePersonalNameAndNoOwner(): void
    {
        $this->removeOwnWorkspace();
        $this->workspaceRepository->add(new Workspace($this->ownWorkspace, $this->liveWorkspace));
        $this->resetContentRepositoryState();

        $response = $this->call('apply-patches', '');

        self::assertSame(403, $response->getStatusCode());
        $this->resetContentRepositoryState();
        self::assertSame(self::ORIGINAL_TITLE, $this->titleIn($this->ownWorkspace));
    }

    /**
     * @test
     */
    public function theNodeTreeOfAnUnknownNodeDoesNotNameTheWorkspace(): void
    {
        $nodeId = 'a1b2c3d4-0000-4000-8000-000000000000';
        $response = $this->browser()->request('http://example.com/neosidekick/api/node-tree?' . http_build_query(['nodeId' => $nodeId]));

        $body = (string)$response->getBody();
        self::assertSame(404, $response->getStatusCode(), $body);
        self::assertSame(
            ['error' => 'Not Found', 'message' => sprintf('Node with identifier "%s" not found.', $nodeId)],
            json_decode($body, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @test
     */
    public function getPreviewNeverSignsAForeignWorkspace(): void
    {
        foreach (['live', self::INTERNAL_WORKSPACE, self::PRIVATE_WORKSPACE, $this->otherPersonalWorkspace, self::MISSING_WORKSPACE] as $workspaceName) {
            $body = (string)$this->call('getpreview', $workspaceName)->getBody();

            self::assertStringNotContainsString('previewPath', $body, $workspaceName);
            self::assertStringNotContainsString('token', $body, $workspaceName);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allEndpoints(): array
    {
        return array_combine(self::ALL_ENDPOINTS, array_map(static fn(string $endpoint): array => [$endpoint], self::ALL_ENDPOINTS));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readEndpoints(): array
    {
        return array_combine(self::READ_ENDPOINTS, array_map(static fn(string $endpoint): array => [$endpoint], self::READ_ENDPOINTS));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function foreignWorkspacesAtAllEndpoints(): array
    {
        $cases = [];
        foreach (self::ALL_ENDPOINTS as $endpoint) {
            foreach (['live', 'internal', 'private of another owner', 'personal of another user', 'missing'] as $foreignWorkspace) {
                $cases[$endpoint . ': ' . $foreignWorkspace] = [$endpoint, $foreignWorkspace];
            }
        }

        return $cases;
    }

    /**
     * The names are only known once the fixtures exist, so the data provider names the kind.
     */
    private function foreignWorkspaceName(string $kind): string
    {
        return match ($kind) {
            'live' => 'live',
            'internal' => self::INTERNAL_WORKSPACE,
            'private of another owner' => self::PRIVATE_WORKSPACE,
            'personal of another user' => $this->otherPersonalWorkspace,
            'missing' => self::MISSING_WORKSPACE,
        };
    }

    /**
     * One request to the endpoint, as the agent backend sends it.
     *
     * @param string|null $workspace null leaves the parameter out (read endpoints only)
     */
    private function call(string $endpoint, ?string $workspace): ResponseInterface
    {
        if ($endpoint === 'apply-patches') {
            return $this->applyPatches(['workspace' => $workspace, 'patches' => [$this->titlePatch()]]);
        }
        if ($endpoint === 'review-path') {
            $body = ['pages' => [['nodeId' => $this->pageIdentifier, 'dimensions' => ['language' => ['de']]]]];
            if ($workspace !== null) {
                $body['workspace'] = $workspace;
            }
            return $this->post('review-path', $body);
        }

        $query = match ($endpoint) {
            'document-nodes' => [],
            'node-tree', 'getpreview' => ['nodeId' => $this->pageIdentifier],
            'search-nodes' => ['query' => self::ORIGINAL_TITLE],
        };
        if ($workspace !== null) {
            $query['workspace'] = $workspace;
        }

        return $this->browser()->request('http://example.com/neosidekick/api/' . $endpoint . '?' . http_build_query($query));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function applyPatches(array $body): ResponseInterface
    {
        return $this->post('apply-patches', $body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $endpoint, array $body): ResponseInterface
    {
        return $this->browser()->request(
            'http://example.com/neosidekick/api/' . $endpoint,
            'POST',
            [],
            [],
            [],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function titlePatch(): array
    {
        return ['operation' => 'updateNode', 'nodeId' => $this->pageIdentifier, 'properties' => ['title' => self::CHANGED_TITLE]];
    }

    /**
     * The call succeeded, and what it read, signed or wrote is the personal workspace.
     *
     * @param string $expectedTitle The title of the fixture page in the personal workspace, which a read call returns
     */
    private function assertWorksInOwnWorkspace(string $endpoint, ResponseInterface $response, string $expectedTitle): void
    {
        $body = (string)$response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        switch ($endpoint) {
            case 'getpreview':
                parse_str((string)parse_url($data['previewPath'], PHP_URL_QUERY), $signed);
                self::assertSame($this->ownWorkspace, $signed['workspace']);
                break;
            case 'apply-patches':
                self::assertTrue($data['success'], $body);
                $this->resetContentRepositoryState();
                self::assertSame(self::CHANGED_TITLE, $this->titleIn($this->ownWorkspace));
                self::assertSame(self::ORIGINAL_TITLE, $this->titleIn('live'));
                break;
            case 'review-path':
                parse_str((string)parse_url($data['reviewPath'], PHP_URL_QUERY), $query);
                self::assertSame($this->ownWorkspace, $query['moduleArguments']['workspace']['__identity']);
                self::assertSame($this->pageIdentifier, $data['pages'][0]['nodeId']);
                unset($data['reviewPath']);
                self::assertStringNotContainsString($this->ownWorkspace, json_encode($data, JSON_THROW_ON_ERROR));
                break;
            default:
                // A read answer shows the page as the personal workspace has it and never names the workspace
                self::assertStringContainsString(json_encode($expectedTitle, JSON_THROW_ON_ERROR), $body);
                if ($expectedTitle !== self::ORIGINAL_TITLE) {
                    // search-nodes repeats its query, which is the original title
                    $answerWithoutQuery = $data;
                    unset($answerWithoutQuery['query']);
                    self::assertStringNotContainsString(json_encode(self::ORIGINAL_TITLE, JSON_THROW_ON_ERROR), json_encode($answerWithoutQuery, JSON_THROW_ON_ERROR));
                }
                self::assertArrayNotHasKey('workspace', $data);
                self::assertStringNotContainsString($this->ownWorkspace, $body);
        }
    }

    /**
     * Gives the fixture page another title in the personal workspace only, so a read answer shows
     * which workspace it was read in.
     */
    private function writeDraftTitleInOwnWorkspace(): void
    {
        $this->securityContext->withoutAuthorizationChecks(function (): void {
            $this->contextFactory->create(['workspaceName' => $this->ownWorkspace, 'dimensions' => ['language' => ['de']]])
                ->getNodeByIdentifier($this->pageIdentifier)
                ->setProperty('title', self::DRAFT_TITLE);
        });
        $this->resetContentRepositoryState();
    }

    /**
     * The title of the fixture page as the given workspace shows it. Only for workspaces that
     * exist: a content context creates a missing one.
     */
    private function titleIn(string $workspaceName): string
    {
        $title = null;
        $this->securityContext->withoutAuthorizationChecks(function () use ($workspaceName, &$title): void {
            $title = $this->contextFactory->create(['workspaceName' => $workspaceName, 'dimensions' => ['language' => ['de']]])
                ->getNodeByIdentifier($this->pageIdentifier)
                ->getProperty('title');
        });

        return (string)$title;
    }

    private function removeOwnWorkspace(): void
    {
        // The root node data goes too: MySQL detaches it from a deleted workspace through the
        // foreign key, SQLite keeps it and would collide with the root of a new workspace.
        $workspace = $this->workspaceRepository->findOneByName($this->ownWorkspace);
        $this->nodeDataRepository->remove($workspace->getRootNodeData());
        $this->workspaceRepository->remove($workspace);
        $this->resetContentRepositoryState();
        self::assertNull($this->workspaceRepository->findOneByName($this->ownWorkspace), 'Precondition: no personal workspace');
    }

    private function editorAccount(): Account
    {
        return $this->objectManager->get(AccountRepository::class)
            ->findByAccountIdentifierAndAuthenticationProviderName($this->editorName, 'Neos.Neos:Backend');
    }

    private function browser(): Browser
    {
        return $this->browser;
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
