<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Rights checks for the writes the content repository does not check fully: moving a node and
 * creating a dimension variant.
 *
 * The content repository checks every command against the edit right on one node
 * (ContentRepositoryAuthProvider): for a move the moved node, for a new variant the node it is
 * varied from. The new parent of a move and the new variant are not checked, although the node
 * takes over the subtree tags of its new parent there, so the editor might not be able to edit it
 * afterwards. A batch has no rollback, so the checks run before anything is written.
 *
 * Sites are no boundary of their own. Only the privileges of the current account decide.
 *
 * @Flow\Scope("singleton")
 */
class NodeWritePermissionGuard
{
    /**
     * @Flow\Inject
     * @var ContentRepositoryAuthorizationService
     */
    protected $contentRepositoryAuthorizationService;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * Why the current account may not move the node, or null if it may: the move needs the edit right
     * on the moved node, as the content repository checks it, also for a reorder.
     */
    public function findMoveRefusal(Node $node): ?string
    {
        return $this->mayEdit($node)
            ? null
            : self::describeRefusal(sprintf('the editor may not edit node "%s", so it cannot be moved', $node->aggregateId->value));
    }

    /**
     * Why the current account may not move a node into the given parent, or null if it may: the move
     * needs the edit right on the new parent, as the content repository checks it for creating a node
     * there. Neos 9 has no privilege for creating a node type in a parent.
     *
     * @param string $movedNodeLabel For the message, e.g. `node "<id>"` or `"$<ref>"`
     */
    public function findMoveIntoRefusal(Node $newParentNode, string $movedNodeLabel): ?string
    {
        return $this->mayEdit($newParentNode)
            ? null
            : self::describeRefusal(sprintf(
                'the editor may not edit node "%s", so %s cannot be moved into it',
                $newParentNode->aggregateId->value,
                $movedNodeLabel
            ));
    }

    /**
     * Whether the current account may edit the given node, judged by its subtree tags.
     */
    public function mayEdit(Node $node): bool
    {
        return $this->securityContext->areAuthorizationChecksDisabled()
            || $this->contentRepositoryAuthorizationService->getNodePermissions($node, $this->securityContext->getRoles())->edit;
    }

    /**
     * The failure message for a change the editor's Neos permissions do not allow. It tells the
     * agent that resending cannot help, unlike a refusal caused by the batch itself.
     */
    public static function describeRefusal(string $reason): string
    {
        return sprintf(
            'Not applied, because the Neos permissions of the editor do not allow it: %s. '
            . 'Do not retry this change; tell the editor that their permissions do not cover it.',
            $reason
        );
    }
}
