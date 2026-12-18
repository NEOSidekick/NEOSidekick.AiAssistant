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

    private bool $dryRun;

    /**
     * Results for each patch operation; on failure only those of the patches executed before
     * the failing one.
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
     * Whether a failed batch passed validation and its execution began: then even with no patch
     * applied, the failing first patch may have written part of its change.
     */
    private bool $executionStarted;

    /**
     * Serialized node addresses of the documents the batch acted on that still exist after the
     * batch, in the workspace and dimensions written in. Unlike documentNodeIds, a document named
     * only because it is below a moved or deleted document is left out: the workspace review
     * decides which other pages are published with the ones named, and the pages below a moved
     * page follow it there. Empty when none is left or when there are too many for a link. For the
     * controller to build `reviewPath` from; not part of the serialized answer.
     *
     * @var array<int, string>
     */
    private array $reviewDocuments;

    /**
     * @param bool $success
     * @param bool $dryRun
     * @param array<int, array<string, mixed>> $results
     * @param PatchError|null $error
     * @param bool $rollbackPerformed
     * @param array<int, string> $documentNodeIds
     * @param bool $executionStarted
     * @param array<int, string> $reviewDocuments
     */
    private function __construct(
        bool $success,
        bool $dryRun,
        array $results,
        ?PatchError $error,
        bool $rollbackPerformed,
        array $documentNodeIds = [],
        bool $executionStarted = false,
        array $reviewDocuments = []
    ) {
        $this->success = $success;
        $this->dryRun = $dryRun;
        $this->results = $results;
        $this->error = $error;
        $this->rollbackPerformed = $rollbackPerformed;
        $this->documentNodeIds = $documentNodeIds;
        $this->executionStarted = $executionStarted;
        $this->reviewDocuments = $reviewDocuments;
    }

    /**
     * Create a success result.
     *
     * @param bool $dryRun
     * @param array<int, array<string, mixed>> $results
     * @param array<int, string> $documentNodeIds Identifiers of the documents the batch changed
     * @param array<int, string> $reviewDocuments Serialized node addresses of the documents the batch acted on, to review
     * @return self
     */
    public static function success(bool $dryRun, array $results, array $documentNodeIds = [], array $reviewDocuments = []): self
    {
        return new self(true, $dryRun, $results, null, false, array_values(array_unique($documentNodeIds)), false, array_values($reviewDocuments));
    }

    /**
     * Create a failure result.
     *
     * @param bool $dryRun
     * @param PatchError $error
     * @param bool $rollbackPerformed
     * @param array<int, array<string, mixed>> $appliedResults Results of the patches executed before the failing one
     * @param array<int, string> $documentNodeIds Identifiers of the documents the executed patches changed, including the one the failing patch may have changed in part
     * @param bool $executionStarted Whether the batch passed validation and its execution began
     * @return self
     */
    public static function failure(
        bool $dryRun,
        PatchError $error,
        bool $rollbackPerformed = false,
        array $appliedResults = [],
        array $documentNodeIds = [],
        bool $executionStarted = false
    ): self {
        return new self(false, $dryRun, $appliedResults, $error, $rollbackPerformed, array_values(array_unique($documentNodeIds)), $executionStarted);
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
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

    public function isExecutionStarted(): bool
    {
        return $this->executionStarted;
    }

    /**
     * Number of patches executed before the failing one; on success the number of results.
     */
    public function getAppliedPatchCount(): int
    {
        return count($this->results);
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
    public function getReviewDocuments(): array
    {
        return $this->reviewDocuments;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = [
            'success' => $this->success,
            'dryRun' => $this->dryRun,
        ];

        if ($this->success) {
            $data['results'] = $this->results;
            $data['documentNodeIds'] = $this->documentNodeIds;
        } else {
            $data['error'] = $this->error;
            $data['rollbackPerformed'] = $this->rollbackPerformed;
            $data['appliedPatchCount'] = $this->getAppliedPatchCount();
            $data['results'] = $this->results;
            $data['documentNodeIds'] = $this->documentNodeIds;
            $data['executionStarted'] = $this->executionStarted;
        }

        return $data;
    }
}
