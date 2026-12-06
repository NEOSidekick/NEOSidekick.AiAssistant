<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Security\Authorization\Privilege\Node\CreateNodePrivilege;
use Neos\ContentRepository\Security\Authorization\Privilege\Node\CreateNodePrivilegeSubject;
use Neos\ContentRepository\Security\Authorization\Privilege\Node\EditNodePrivilege;
use Neos\ContentRepository\Security\Authorization\Privilege\Node\NodePrivilegeSubject;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Authorization\PrivilegeManagerInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Security\Authorization\Privilege\NodeTreePrivilege;

/**
 * Rights checks for the two writes Neos 8 has no privilege for: moving a node and creating a
 * dimension variant.
 *
 * Node privileges are method privileges on `Node::set*()`, `remove*()` and `createNode()`. A move and
 * a new variant are only checked where they happen to call such a setter, which leaves the new
 * parent of a move and every reorder unchecked. The Neos UI closes these gaps in the browser; a
 * caller of the API has no browser, so the same rules are applied here. An installation without
 * node privileges is not affected: a privilege type nobody configured grants everything.
 *
 * Sites are no boundary of their own. Only the privileges of the current account decide.
 *
 * @Flow\Scope("singleton")
 */
class NodeWritePermissionGuard
{
    /**
     * @Flow\Inject
     * @var PrivilegeManagerInterface
     */
    protected $privilegeManager;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * Why the current account may not move the node below the given parent, or null if it may.
     *
     * The rule is the one of cut and paste in the Neos UI: the edit privilege on the moved node
     * (cut needs `canEdit`) and the create privilege for its node type on the new parent (paste
     * targets are filtered by `disallowedNodeTypes`), also for a reorder below the same parent. The
     * new parent must also pass the NodeTreePrivilege, because the UI does not show a hidden page
     * as a target.
     */
    public function findMoveRefusal(NodeInterface $node, NodeInterface $newParentNode): ?string
    {
        if ($this->securityContext->areAuthorizationChecksDisabled()) {
            return null;
        }

        // NodeTreePrivilege extends EditNodePrivilege, so this also covers a node hidden from the tree
        if (!$this->privilegeManager->isGranted(EditNodePrivilege::class, new NodePrivilegeSubject($node))) {
            return sprintf('the editor may not edit node "%s", so it cannot be moved', $node->getIdentifier());
        }

        if (!$this->privilegeManager->isGranted(NodeTreePrivilege::class, new NodePrivilegeSubject($newParentNode))) {
            return sprintf(
                'the editor may not edit node "%s", so node "%s" cannot be moved there',
                $newParentNode->getIdentifier(),
                $node->getIdentifier()
            );
        }

        if (!$this->privilegeManager->isGranted(CreateNodePrivilege::class, new CreateNodePrivilegeSubject($newParentNode, $node->getNodeType()))) {
            return sprintf(
                'the editor may not create nodes of type "%s" in node "%s", so node "%s" cannot be moved there',
                $node->getNodeType()->getName(),
                $newParentNode->getIdentifier(),
                $node->getIdentifier()
            );
        }

        return null;
    }

    /**
     * Whether the current account may edit the given node, here: a variant that was just created.
     *
     * The node is checked in its own context, so a privilege limited to a dimension preset
     * (`isInDimensionPreset`) is judged against the dimensions of the new variant.
     */
    public function mayEdit(NodeInterface $node): bool
    {
        return $this->securityContext->areAuthorizationChecksDisabled()
            || $this->privilegeManager->isGranted(EditNodePrivilege::class, new NodePrivilegeSubject($node));
    }
}
