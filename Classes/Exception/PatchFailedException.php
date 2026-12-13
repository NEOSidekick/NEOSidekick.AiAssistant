<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Exception;

use Neos\Flow\Annotations as Flow;

/**
 * Exception thrown when a patch operation fails.
 *
 * @Flow\Proxy(false)
 */
class PatchFailedException extends \Exception
{
    private int $patchIndex;

    private string $operation;

    private ?string $nodeId;

    private ?string $errorCode;

    /**
     * @param string|null $errorCode A machine-readable reason, e.g. SELECT_VALUE_NOT_ALLOWED; null for most refusals
     */
    public function __construct(
        string $message,
        int $patchIndex,
        string $operation,
        ?string $nodeId = null,
        ?\Throwable $previous = null,
        ?string $errorCode = null
    ) {
        parent::__construct($message, 1735648800, $previous);
        $this->patchIndex = $patchIndex;
        $this->operation = $operation;
        $this->nodeId = $nodeId;
        $this->errorCode = $errorCode;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getPatchIndex(): int
    {
        return $this->patchIndex;
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getNodeId(): ?string
    {
        return $this->nodeId;
    }
}
