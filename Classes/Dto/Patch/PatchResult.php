<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Dto\Patch;

use JsonSerializable;
use Neos\Flow\Annotations as Flow;

/**
 * Result of applying patches.
 *
 * For createNode operations, results include a 'createdNodes' array with
 * information about all nodes that were created: the requested node plus its
 * tethered (auto-created) child nodes, recursively.
 *
 * @Flow\Proxy(false)
 */
final class PatchResult implements JsonSerializable
{
    private bool $success;

    /**
     * Results for each patch operation.
     * For createNode: includes 'createdNodes' with all created node details.
     * For other operations: just index, operation, and nodeId.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $results;

    private ?PatchError $error;

    private bool $rollbackPerformed;

    /**
     * Identifiers of the documents (pages) the batch changed: for each changed node the node
     * itself if it is a document, else its closest document ancestor. A moved node names the
     * document it left and the one it moved to. A deleted or moved document also names every
     * document below it, and createVariant names the parent variants it had to create.
     *
     * @var array<int, string>
     */
    private array $documentNodeIds;

    /**
     * Context paths of the documents the batch changed in their own right that still exist after
     * the batch, in the workspace and dimensions written in. Unlike $documentNodeIds, the documents
     * named only because they are below a deleted or moved document are left out: the review adds
     * them itself. Empty when none is left or when there are too many for a link.
     * For the controller to build `reviewPath` from; not part of the serialized answer.
     *
     * @var array<int, string>
     */
    private array $reviewDocumentContextPaths;

    /**
     * @param bool $success
     * @param array<int, array<string, mixed>> $results
     * @param PatchError|null $error
     * @param bool $rollbackPerformed
     * @param array<int, string> $documentNodeIds
     * @param array<int, string> $reviewDocumentContextPaths
     */
    private function __construct(
        bool $success,
        array $results,
        ?PatchError $error,
        bool $rollbackPerformed,
        array $documentNodeIds = [],
        array $reviewDocumentContextPaths = []
    ) {
        $this->success = $success;
        $this->results = $results;
        $this->error = $error;
        $this->rollbackPerformed = $rollbackPerformed;
        $this->documentNodeIds = $documentNodeIds;
        $this->reviewDocumentContextPaths = $reviewDocumentContextPaths;
    }

    /**
     * Create a success result.
     *
     * @param array<int, array<string, mixed>> $results
     * @param array<int, string> $documentNodeIds Identifiers of the documents the batch changed
     * @param array<int, string> $reviewDocumentContextPaths Context paths of the changed documents to review
     * @return self
     */
    public static function success(array $results, array $documentNodeIds = [], array $reviewDocumentContextPaths = []): self
    {
        return new self(
            true,
            $results,
            null,
            false,
            array_values(array_unique($documentNodeIds)),
            array_values($reviewDocumentContextPaths)
        );
    }

    /**
     * Create a failure result.
     *
     * @param PatchError $error
     * @param bool $rollbackPerformed Whether a transaction was opened and rolled back (false for a validation refusal)
     * @return self
     */
    public static function failure(PatchError $error, bool $rollbackPerformed = true): self
    {
        return new self(false, [], $error, $rollbackPerformed);
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getResults(): array
    {
        return $this->results;
    }

    public function getError(): ?PatchError
    {
        return $this->error;
    }

    public function isRollbackPerformed(): bool
    {
        return $this->rollbackPerformed;
    }

    /**
     * @return array<int, string>
     */
    public function getDocumentNodeIds(): array
    {
        return $this->documentNodeIds;
    }

    /**
     * @return array<int, string>
     */
    public function getReviewDocumentContextPaths(): array
    {
        return $this->reviewDocumentContextPaths;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = [
            'success' => $this->success,
        ];

        if ($this->success) {
            $data['results'] = $this->results;
            $data['documentNodeIds'] = $this->documentNodeIds;
        } else {
            $data['error'] = $this->error;
            $data['rollbackPerformed'] = $this->rollbackPerformed;
        }

        return $data;
    }
}
