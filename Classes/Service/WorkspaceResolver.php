<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;
use NEOSidekick\AiAssistant\Exception\WorkspaceAccessDeniedException;

/**
 * Decides which workspace an API call of the agent reads or writes in.
 *
 * The rule is "one credential, one workspace": a token works in the personal workspace of its
 * user and nowhere else. A request may leave the workspace empty or name that personal workspace;
 * every other name - `live`, another user's workspace, a shared one, a name that does not
 * exist - is refused with one and the same answer.
 *
 * All API endpoints that take a workspace go through this class, so the rule lives in one place.
 *
 * @Flow\Scope("singleton")
 */
class WorkspaceResolver
{
    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected WorkspaceService $workspaceService;

    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    #[Flow\Inject]
    protected SecurityContext $securityContext;

    #[Flow\Inject]
    protected ContentRepositoryProvider $contentRepositoryProvider;

    /**
     * The name of the workspace a read call works in.
     *
     * @param string $requestedWorkspaceName What the caller sent; empty means "my own workspace"
     * @throws WorkspaceAccessDeniedException
     */
    public function resolveForReading(string $requestedWorkspaceName): string
    {
        return $this->resolve($requestedWorkspaceName, false);
    }

    /**
     * The name of the workspace a write call works in.
     *
     * @param string $requestedWorkspaceName What the caller sent; empty means "my own workspace"
     * @throws WorkspaceAccessDeniedException
     */
    public function resolveForWriting(string $requestedWorkspaceName): string
    {
        return $this->resolve($requestedWorkspaceName, true);
    }

    /**
     * @throws WorkspaceAccessDeniedException
     */
    private function resolve(string $requestedWorkspaceName, bool $forWriting): string
    {
        $user = $this->userService->getCurrentUser();
        if (!$user instanceof User) {
            // A token whose account has no Neos user has no workspace of its own
            throw new WorkspaceAccessDeniedException();
        }

        $personalWorkspaceName = $this->findPersonalWorkspaceName($user);
        if ($requestedWorkspaceName !== '') {
            // A request that names a workspace never creates one: without a personal workspace
            // there is no name it could rightfully have sent
            if ($personalWorkspaceName === null || $requestedWorkspaceName !== $personalWorkspaceName->value) {
                throw new WorkspaceAccessDeniedException();
            }
        } elseif ($personalWorkspaceName === null) {
            // Neos 9 assigns the personal workspace on the first backend login; a user who never
            // logged in gets it here instead of a fallback to the live workspace
            try {
                $this->workspaceService->createPersonalWorkspaceForUserIfMissing(
                    $this->contentRepositoryProvider->getContentRepositoryId(),
                    $user
                );
            } catch (\DomainException) {
                // The user's workspace metadata points to a workspace that is gone
                throw new WorkspaceAccessDeniedException();
            }
            $personalWorkspaceName = $this->findPersonalWorkspaceName($user);
            if ($personalWorkspaceName === null) {
                throw new WorkspaceAccessDeniedException();
            }
        }

        // Second layer: Neos' own permissions, in case the steps above ever let a wrong
        // workspace pass
        $permissions = $this->authorizationService->getWorkspacePermissions(
            $this->contentRepositoryProvider->getContentRepositoryId(),
            $personalWorkspaceName,
            $this->securityContext->getRoles(),
            $user->getId()
        );
        if ($forWriting ? !$permissions->write : !$permissions->read) {
            throw new WorkspaceAccessDeniedException();
        }

        return $personalWorkspaceName->value;
    }

    /**
     * The personal workspace Neos has assigned to the user, or null when there is none (yet) or
     * its metadata points to a workspace that is gone.
     */
    private function findPersonalWorkspaceName(User $user): ?WorkspaceName
    {
        try {
            return $this->workspaceService->getPersonalWorkspaceForUser(
                $this->contentRepositoryProvider->getContentRepositoryId(),
                $user->getId()
            )->workspaceName;
        } catch (\RuntimeException | \DomainException) {
            return null;
        }
    }
}
