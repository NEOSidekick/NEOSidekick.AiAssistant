<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Service\UserService as UserDomainService;
use Neos\Neos\Service\UserService;
use NEOSidekick\AiAssistant\Exception\WorkspaceAccessDeniedException;

/**
 * Decides which workspace an API call of the agent reads or writes in.
 *
 * The rule is "one credential, one workspace": a token works in the personal workspace of its
 * user and nowhere else. A request may leave the workspace empty or name that personal workspace;
 * every other name - `live`, another user's workspace, an internal or private one, a name that
 * does not exist - is refused with one and the same answer.
 *
 * All API endpoints that take a workspace go through this class, so the rule lives in one place.
 *
 * @Flow\Scope("singleton")
 */
class WorkspaceResolver
{
    /**
     * @Flow\Inject
     * @var UserService
     */
    protected $userService;

    /**
     * @Flow\Inject
     * @var UserDomainService
     */
    protected $userDomainService;

    /**
     * @Flow\Inject
     * @var WorkspaceRepository
     */
    protected $workspaceRepository;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * The name of the workspace a read call works in.
     *
     * @param string $requestedWorkspaceName What the caller sent; empty means "my own workspace"
     * @throws WorkspaceAccessDeniedException
     */
    public function resolveForReading(string $requestedWorkspaceName): string
    {
        $workspace = $this->resolveOwnWorkspace($requestedWorkspaceName);

        // Second layer: Neos' own rule, in case the steps above ever let a wrong workspace pass
        if (!$this->userDomainService->currentUserCanReadWorkspace($workspace)) {
            throw new WorkspaceAccessDeniedException();
        }

        return $workspace->getName();
    }

    /**
     * The name of the workspace a write call works in.
     *
     * @param string $requestedWorkspaceName What the caller sent; empty means "my own workspace"
     * @throws WorkspaceAccessDeniedException
     */
    public function resolveForWriting(string $requestedWorkspaceName): string
    {
        $workspace = $this->resolveOwnWorkspace($requestedWorkspaceName);

        // Second layer: only the owner writes. Neos' currentUserCanPublishToWorkspace() is not
        // used, because it also accepts every workspace without an owner.
        $currentUser = $this->userDomainService->getCurrentUser();
        if (!$currentUser instanceof User || $workspace->getOwner() !== $currentUser) {
            throw new WorkspaceAccessDeniedException();
        }

        return $workspace->getName();
    }

    /**
     * The personal workspace of the token user, if the request asks for it or for nothing.
     *
     * The requested name is compared before anything is looked up or created. So a refused call
     * touches no workspace at all, and - because Neos 8 creates a missing workspace as soon as a
     * content context is built for its name - no foreign name ever reaches a content context.
     *
     * @throws WorkspaceAccessDeniedException
     */
    private function resolveOwnWorkspace(string $requestedWorkspaceName): Workspace
    {
        $personalWorkspaceName = $this->userService->getPersonalWorkspaceName();
        if ($personalWorkspaceName === null) {
            // A token whose account has no Neos user has no workspace of its own
            throw new WorkspaceAccessDeniedException();
        }

        if ($requestedWorkspaceName !== '' && $requestedWorkspaceName !== $personalWorkspaceName) {
            throw new WorkspaceAccessDeniedException();
        }

        $workspace = $this->workspaceRepository->findOneByName($personalWorkspaceName);
        if (!$workspace instanceof Workspace) {
            $workspace = $this->createPersonalWorkspace($personalWorkspaceName);
        }

        return $workspace;
    }

    /**
     * Creates the personal workspace as Neos does after a login
     * (BackendRedirectionService::createWorkspaceAndRootNodeIfNecessary()): owned by the user,
     * based on live.
     *
     * The workspace and the root node data it brings along are allowed explicitly and persisted
     * right away. Allowed, because the read endpoints are GET requests, in which Flow persists
     * nothing else. Right away, because a content context looks the workspace up in the database
     * and would otherwise create a second one of the same name, without an owner.
     *
     * @throws WorkspaceAccessDeniedException
     */
    private function createPersonalWorkspace(string $personalWorkspaceName): Workspace
    {
        $liveWorkspace = $this->workspaceRepository->findOneByName('live');
        $owner = $this->userDomainService->getCurrentUser();
        if (!$liveWorkspace instanceof Workspace || !$owner instanceof User) {
            // Without a base workspace or an owner there is nothing sensible to create
            throw new WorkspaceAccessDeniedException();
        }

        $workspace = new Workspace($personalWorkspaceName, $liveWorkspace, $owner);
        $this->workspaceRepository->add($workspace);
        $this->persistenceManager->allowObject($workspace);
        $this->persistenceManager->allowObject($workspace->getRootNodeData());
        $this->persistenceManager->persistAll(true);

        return $workspace;
    }
}
