<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Service;

use NEOSidekick\AiAssistant\Service\ExternalClientRecognizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ExternalClientRecognizerTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function clientProvider(): array
    {
        return [
            'Claude on its web address' => ['Claude', 'claude.ai', 'verified', 'claude'],
            'ChatGPT on its web address' => ['ChatGPT', 'chatgpt.com', 'verified', 'chatgpt'],
            'Claude Code with a server label on loopback' => ['Claude Code (website)', '127.0.0.1:33418', 'local', 'claude-code'],
            'Cursor on its app scheme' => ['Cursor', 'anysphere.cursor-mcp', 'local', 'cursor'],
            'Visual Studio Code on loopback' => ['Visual Studio Code', 'localhost:4711', 'local', 'vscode'],
            'Claude Code is not Claude' => ['Claude Code', 'claude.ai', 'mismatch', ''],
            'a web app on loopback' => ['Claude', 'localhost:3000', 'mismatch', ''],
            'a known name on a foreign host' => ['ChatGPT', 'chatgpt-login.net', 'mismatch', ''],
            'a name that only starts like a known one' => ['Claudette', 'claude.ai', 'unknown', ''],
            'an unknown name' => ['Content Helper Pro', 'app.contenthelper.io', 'unknown', ''],
            'no name' => ['', 'claude.ai', 'unknown', ''],
        ];
    }

    #[Test]
    #[DataProvider('clientProvider')]
    public function recognizesOnlyAKnownNameOnOneOfItsAddresses(string $name, string $host, string $trust, string $icon): void
    {
        self::assertSame(['trust' => $trust, 'icon' => $icon], (new ExternalClientRecognizer())->recognize($name, $host));
    }
}
