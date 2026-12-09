<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Rights checks for every write of a batch, run before anything is written: a batch has no rollback.
 *
 * The content repository checks every command against the edit right on one node
 * (ContentRepositoryAuthProvider), but only when it handles the command, after the patches before
 * it are written. For a move it checks the moved node, for a new variant the node it is varied
 * from. The new parent of a move and the new variant are not checked, although the node takes over
 * the subtree tags of its new parent there, so the editor might not be able to edit it afterwards.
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
     * Why the current account may not change, delete or move the node, or null if it may: each needs the
     * edit right on the node, as the content repository checks it, a move also for a reorder.
     *
     * @param string $verb "changed", "deleted" or "moved", for the message
     */
    public function findEditRefusal(Node $node, string $verb): ?string
    {
        return $this->mayEdit($node)
            ? null
            : self::describeRefusal(sprintf('the editor may not edit node "%s", so it cannot be %s', $node->aggregateId->value, $verb));
    }

    /**
     * Why the current account may not create a node in the given parent, or null if it may: the content
     * repository checks the edit right on the parent.
     */
    public function findCreateIntoRefusal(Node $parentNode): ?string
    {
        return $this->mayEdit($parentNode)
            ? null
            : self::describeRefusal(sprintf('the editor may not edit node "%s", so no node can be created in it', $parentNode->aggregateId->value));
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
