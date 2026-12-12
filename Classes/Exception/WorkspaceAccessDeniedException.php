<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Exception;

use Neos\Flow\Annotations as Flow;

/**
 * An API caller named a workspace that is not the own workspace of its token.
 *
 * Every endpoint answers this with the same 403 body. The body is one fixed text on purpose: a
 * forbidden and a non-existent workspace must not be distinguishable, and no workspace name may
 * appear in it. The agent backend passes the message to the model unchanged.
 *
 * @Flow\Proxy(false)
 */
class WorkspaceAccessDeniedException extends \Exception
{
    public const STATUS_CODE = 403;

    private const RESPONSE_MESSAGE = 'This connection can only use its own workspace, but the request named a different one. Nothing was read or changed. This is a technical error in the connection and not caused by the page or by your input, so retrying will not help. Tell the editor that a technical error occurred.';

    public function __construct()
    {
        parent::__construct(self::RESPONSE_MESSAGE, 1765500000);
    }

    /**
     * The JSON body of the 403 answer, in the error format the API endpoints share.
     *
     * @throws \JsonException
     */
    public function getResponseBody(): string
    {
        return json_encode([
            'error' => 'Forbidden',
            'message' => self::RESPONSE_MESSAGE,
        ], JSON_THROW_ON_ERROR);
    }
}
