<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Security;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Security\Account;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspaceRole;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignment;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignments;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * "One credential, one workspace": every API endpoint that takes a workspace works in the personal
 * workspace of the authenticated user and refuses every other name with one and the same 403.
 *
 * The requests go through Flow's HTTP stack (routing, firewall, controller) as an editor, so the
 * tests pin what a caller of the API gets, not only what the resolver returns.
 *
 * The second layer of the resolver (Neos' workspace permissions) has no test: Neos 9 grants the
 * owner of a workspace every permission on it, so no real state makes it refuse the personal
 * workspace, and ContentRepositoryAuthorizationService is final.
 */
class WorkspaceAccessTest extends FunctionalTestCase
{
    private const PAGE_PATH = '/sites/example/workspace-access';
    private const ORIGINAL_TITLE = 'Workspace access original';
    private const CHANGED_TITLE = 'Workspace access changed';
    /**
     * The title of the page in the editor's own workspace only: a read that shows it read there.
     */
    private const DRAFT_TITLE = 'Workspace access draft';
    private const TITLE_PREFIX = 'Workspace access';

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

    private const READ_ENDPOINTS = ['document-nodes', 'node-tree', 'search-nodes', 'getpreview', 'review-path', 'select-options'];
    private const ALL_ENDPOINTS = ['document-nodes', 'node-tree', 'search-nodes', 'getpreview', 'review-path', 'select-options', 'apply-patches'];

    protected array $siteHosts = ['example.com'];

    /**
     * Off while the base class builds the content, which an unauthenticated test may not write; on for the tests.
     */
    protected $testableSecurityEnabled = false;

    private string $pageId;
    private User $editor;
    private User $newcomer;
    private string $ownWorkspace;
    private string $otherPersonalWorkspace;

    public function setUp(): void
    {
        $this->testableSecurityEnabled = false;
        parent::setUp();
        $this->createWorkspaceMetadataTables();

        $suffix = substr(md5(uniqid('', true)), 0, 8);
        $userService = $this->objectManager->get(UserService::class);
        $workspaceService = $this->objectManager->get(WorkspaceService::class);
        $this->editor = $userService->createUser('wseditor' . $suffix, 'password', 'Workspace', 'Editor', ['Neos.Neos:Editor']);
        $otherUser = $userService->createUser('wsother' . $suffix, 'password', 'Other', 'Editor', ['Neos.Neos:Editor']);
        // Neos 9 assigns a personal workspace on the first backend login; this user never had one
        $this->newcomer = $userService->createUser('wsnew' . $suffix, 'password', 'New', 'Editor', ['Neos.Neos:Editor']);
        $this->persistenceManager->persistAll();

        $workspaceService->createPersonalWorkspaceForUserIfMissing($this->contentRepository->id, $this->editor);
        $workspaceService->createPersonalWorkspaceForUserIfMissing($this->contentRepository->id, $otherUser);
        $this->ownWorkspace = $workspaceService->getPersonalWorkspaceForUser($this->contentRepository->id, $this->editor->getId())->workspaceName->value;
        $this->otherPersonalWorkspace = $workspaceService->getPersonalWorkspaceForUser($this->contentRepository->id, $otherUser->getId())->workspaceName->value;

        // Internal: every editor may work in it. Private: only its one manager may.
        $workspaceService->createSharedWorkspace(
            $this->contentRepository->id,
            WorkspaceName::fromString(self::INTERNAL_WORKSPACE),
            WorkspaceTitle::fromString('Internal'),
            WorkspaceDescription::createEmpty(),
            WorkspaceName::forLive(),
            WorkspaceRoleAssignments::create(WorkspaceRoleAssignment::createForGroup('Neos.Neos:AbstractEditor', WorkspaceRole::COLLABORATOR))
        );
        $workspaceService->createSharedWorkspace(
            $this->contentRepository->id,
            WorkspaceName::fromString(self::PRIVATE_WORKSPACE),
            WorkspaceTitle::fromString('Private'),
            WorkspaceDescription::createEmpty(),
            WorkspaceName::forLive(),
            WorkspaceRoleAssignments::createForPrivateWorkspace($otherUser->getId())
        );
        $this->setNodeProperties($this->getNodeByPath(self::PAGE_PATH, $this->ownWorkspace), ['title' => self::DRAFT_TITLE], $this->ownWorkspace);

        // As on a real site: editors may read and publish to live
        foreach (WorkspaceRoleAssignments::createForLiveWorkspace() as $assignment) {
            $workspaceService->assignWorkspaceRole($this->contentRepository->id, WorkspaceName::forLive(), $assignment);
        }

        $this->testableSecurityEnabled = true;
        $this->setupSecurity();
        $this->authenticateAccount($this->accountOf($this->editor));
    }

    public function tearDown(): void
    {
        // The metadata tables are not part of the ORM schema, so nothing else empties them
        $connection = $this->objectManager->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('DELETE FROM neos_neos_workspace_role');
        $connection->executeStatement('DELETE FROM neos_neos_workspace_metadata');
        parent::tearDown();
    }

    protected function setUpContentInLive(): void
    {
        $page = $this->createPageWithImageNodes($this->getNodeByPath('/sites/example'), 'workspace-access', self::ORIGINAL_TITLE, []);
        $this->pageId = $page->aggregateId->value;
    }

    #[Test]
    #[DataProvider('allEndpoints')]
    public function anEmptyWorkspaceIsThePersonalWorkspace(string $endpoint): void
    {
        $this->assertWorksInWorkspace($this->ownWorkspace, $endpoint, $this->call($endpoint, ''));
    }

    #[Test]
    #[DataProvider('allEndpoints')]
    public function theNameOfThePersonalWorkspaceIsAccepted(string $endpoint): void
    {
        $this->assertWorksInWorkspace($this->ownWorkspace, $endpoint, $this->call($endpoint, $this->ownWorkspace));
    }

    #[Test]
    #[DataProvider('readEndpoints')]
    public function aReadCallWithoutTheParameterIsThePersonalWorkspace(string $endpoint): void
    {
        $this->assertWorksInWorkspace($this->ownWorkspace, $endpoint, $this->call($endpoint, null));
    }

    #[Test]
    #[DataProvider('foreignWorkspacesAtAllEndpoints')]
    public function everyOtherWorkspaceIsRefusedWithTheSameAnswer(string $endpoint, string $foreignWorkspace): void
    {
        $workspaceName = $this->foreignWorkspaceName($foreignWorkspace);

        $response = $this->call($endpoint, $workspaceName);

        self::assertSame(403, $response->getStatusCode());
        $body = (string)$response->getBody();
        self::assertSame(self::FORBIDDEN_BODY, json_decode($body, true, 512, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($workspaceName, $body);

        foreach (['live', $this->ownWorkspace, self::INTERNAL_WORKSPACE, self::PRIVATE_WORKSPACE, $this->otherPersonalWorkspace] as $existingWorkspace) {
            $expectedTitle = $existingWorkspace === $this->ownWorkspace ? self::DRAFT_TITLE : self::ORIGINAL_TITLE;
            self::assertSame($expectedTitle, $this->titleIn($existingWorkspace), 'nothing was written to ' . $existingWorkspace);
        }
        self::assertNull($this->contentRepository->findWorkspaceByName(WorkspaceName::fromString(self::MISSING_WORKSPACE)));
    }

    #[Test]
    public function applyPatchesRefusesAWorkspaceThatIsNotAString(): void
    {
        $response = $this->applyPatches(['workspace' => ['live'], 'patches' => [$this->titlePatch()]]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(self::FORBIDDEN_BODY, json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Before, such a user read the real live workspace.
     */
    #[Test]
    #[DataProvider('allEndpoints')]
    public function aMissingPersonalWorkspaceIsCreated(string $endpoint): void
    {
        $this->authenticateAccount($this->accountOf($this->newcomer));

        $response = $this->call($endpoint, '');

        $workspace = $this->objectManager->get(WorkspaceService::class)
            ->getPersonalWorkspaceForUser($this->contentRepository->id, $this->newcomer->getId());
        self::assertSame('live', $workspace->baseWorkspaceName?->value);
        self::assertNotSame('live', $workspace->workspaceName->value);
        $this->assertWorksInWorkspace($workspace->workspaceName->value, $endpoint, $response);
    }

    /**
     * A call that names a workspace never creates one, not even the caller's own.
     */
    #[Test]
    #[DataProvider('allEndpoints')]
    public function aRefusedCallOfAUserWithoutPersonalWorkspaceCreatesNone(string $endpoint): void
    {
        $this->authenticateAccount($this->accountOf($this->newcomer));

        $response = $this->call($endpoint, 'live');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(self::FORBIDDEN_BODY, json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
        $this->expectException(\RuntimeException::class);
        $this->objectManager->get(WorkspaceService::class)
            ->getPersonalWorkspaceForUser($this->contentRepository->id, $this->newcomer->getId());
    }

    #[Test]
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
            return $this->applyPatches(['workspace' => $workspace, 'dimensions' => $this->dimensions(), 'patches' => [$this->titlePatch()]]);
        }
        if ($endpoint === 'review-path') {
            $body = ['pages' => [['nodeId' => $this->pageId, 'dimensions' => (object)$this->dimensions()]]];
            if ($workspace !== null) {
                $body['workspace'] = $workspace;
            }
            return $this->post('review-path', $body);
        }

        $query = match ($endpoint) {
            'document-nodes' => [],
            'node-tree', 'getpreview' => ['nodeId' => $this->pageId],
            'search-nodes' => ['query' => self::TITLE_PREFIX],
            'select-options' => ['parentNodeId' => $this->pageId, 'nodeType' => 'NEOSidekick.AiAssistant.Testing:SelectBoxes', 'propertyName' => 'layout'],
        };
        $query['dimensions'] = json_encode((object)$this->dimensions(), JSON_THROW_ON_ERROR);
        if ($workspace !== null) {
            $query['workspace'] = $workspace;
        }

        return $this->browser->request('http://example.com/neosidekick/api/' . $endpoint . '?' . http_build_query($query));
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
        return $this->browser->request(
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
        return ['operation' => 'updateNode', 'nodeId' => $this->pageId, 'properties' => ['title' => self::CHANGED_TITLE]];
    }

    /**
     * The dimensions the fixture page was created in, as the API takes them.
     *
     * @return array<string, array<int, string>>
     */
    private function dimensions(): array
    {
        $language = $this->primaryLanguage();

        return $language === null ? [] : [$this->languageDimensionId()->value => [$language]];
    }

    /**
     * The call succeeded, and what it read, signed or wrote is the given workspace. A read
     * answer names no workspace, except inside the signed preview path and the review path.
     */
    private function assertWorksInWorkspace(string $workspaceName, string $endpoint, ResponseInterface $response): void
    {
        $body = (string)$response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        switch ($endpoint) {
            case 'getpreview':
                parse_str((string)parse_url($data['previewPath'], PHP_URL_QUERY), $signed);
                self::assertSame($workspaceName, $signed['workspace']);
                break;
            case 'apply-patches':
                self::assertTrue($data['success'], $body);
                self::assertSame(self::CHANGED_TITLE, $this->titleIn($workspaceName));
                self::assertSame(self::ORIGINAL_TITLE, $this->titleIn('live'));
                break;
            case 'review-path':
                parse_str((string)parse_url($data['reviewPath'], PHP_URL_QUERY), $query);
                self::assertSame($workspaceName, $query['moduleArguments']['workspace']);
                self::assertSame($workspaceName, json_decode($query['moduleArguments']['documents'][0], true)['workspaceName']);
                unset($data['reviewPath']);
                self::assertStringNotContainsString($workspaceName, json_encode($data, JSON_THROW_ON_ERROR));
                break;
            case 'select-options':
                // The page exists in every workspace, so this only shows that the page was found
                self::assertSame($this->pageId, $data['parentNodeId'], $body);
                self::assertStringNotContainsString($workspaceName, $body);
                break;
            default:
                self::assertSame($this->titleIn($workspaceName), $this->pageTitleInAnswer($endpoint, $data), $body);
                self::assertArrayNotHasKey('workspace', $data);
                self::assertStringNotContainsString($workspaceName, $body);
        }
    }

    /**
     * The title of the fixture page as a read endpoint answered it.
     *
     * @param array<string, mixed> $data
     */
    private function pageTitleInAnswer(string $endpoint, array $data): ?string
    {
        if ($endpoint === 'node-tree') {
            return $data['rootNode']['properties']['title'] ?? null;
        }
        foreach ($endpoint === 'document-nodes' ? $data['documents'] : $data['results'] as $entry) {
            if ($entry['identifier'] === $this->pageId) {
                return $entry['title'] ?? $entry['properties']['title'] ?? null;
            }
        }

        return null;
    }

    /**
     * The title of the fixture page as the given workspace shows it.
     */
    private function titleIn(string $workspaceName): string
    {
        $title = null;
        $this->securityContext->withoutAuthorizationChecks(function () use ($workspaceName, &$title): void {
            $title = $this->getNodeByPath(self::PAGE_PATH, $workspaceName)?->getProperty('title');
        });

        return (string)$title;
    }

    private function accountOf(User $user): Account
    {
        return $user->getAccounts()->first();
    }

    /**
     * Neos keeps the personal workspace of a user and the workspace roles in tables created by
     * Doctrine migrations, which the testable persistence does not run; the definitions are those
     * of the migrations Version20240425223900 and Version20241212000000 of Neos.Neos.
     */
    private function createWorkspaceMetadataTables(): void
    {
        $connection = $this->objectManager->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS neos_neos_workspace_metadata (content_repository_id VARCHAR(16) NOT NULL, '
            . 'workspace_name VARCHAR(255) NOT NULL, title VARCHAR(255) NOT NULL, description LONGTEXT NOT NULL, '
            . 'classification VARCHAR(255) NOT NULL, owner_user_id VARCHAR(255) DEFAULT NULL, '
            . 'UNIQUE INDEX owner (content_repository_id, owner_user_id), PRIMARY KEY(content_repository_id, workspace_name))'
        );
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS neos_neos_workspace_role (content_repository_id VARCHAR(16) NOT NULL, '
            . 'workspace_name VARCHAR(255) NOT NULL, subject_type VARCHAR(20) NOT NULL, subject VARCHAR(255) NOT NULL, '
            . 'role VARCHAR(20) NOT NULL, PRIMARY KEY(content_repository_id, workspace_name, subject_type, subject))'
        );
    }
}
