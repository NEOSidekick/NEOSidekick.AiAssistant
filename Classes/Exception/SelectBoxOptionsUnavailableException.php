<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Exception;

use Neos\Flow\Annotations as Flow;

/**
 * The options of a select box could not be loaded. The error code tells the caller why.
 *
 * @Flow\Proxy(false)
 */
class SelectBoxOptionsUnavailableException extends \Exception
{
    public const DATA_SOURCE_FORBIDDEN = 'DATA_SOURCE_FORBIDDEN';
    public const UNSUPPORTED_SOURCE = 'UNSUPPORTED_SOURCE';
    public const UNKNOWN_DATA_SOURCE = 'UNKNOWN_DATA_SOURCE';
    public const DATA_SOURCE_FAILED = 'DATA_SOURCE_FAILED';

    public function __construct(private readonly string $errorCode, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 1765640001, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
