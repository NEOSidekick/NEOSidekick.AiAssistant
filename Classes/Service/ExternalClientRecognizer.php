<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\Flow\Annotations as Flow;

/**
 * Decides how the external consent screen presents the requesting application: with its own icon,
 * or with a neutral letter and a warning.
 *
 * The name is what the application registered itself (self-declared), the host is where Laravel
 * will send the browser back to (taken from the registered redirect URI). Only both together earn
 * a brand icon; a known name with a foreign host is shown as a likely impersonation.
 *
 * Both values arrive as query arguments and could be hand-crafted. That only changes what a lured
 * editor sees: the code of a lured consent is never redeemable, because Laravel binds it to the
 * consenting browser (return_key).
 *
 * @Flow\Scope("singleton")
 */
class ExternalClientRecognizer
{
    /** The name matches a known application and the host is that application's web address. */
    public const TRUST_VERIFIED = 'verified';

    /** The name matches a known application that receives the grant on this very computer. */
    public const TRUST_LOCAL = 'local';

    /** NEOSidekick does not know the name. */
    public const TRUST_UNKNOWN = 'unknown';

    /** The name matches a known application, but the host is not one of its addresses. */
    public const TRUST_MISMATCH = 'mismatch';

    /**
     * Matched against the lowercased name, longest name first, so "Claude Code" never counts as
     * "Claude". `hosts` are web addresses, `localHosts` are app-scheme hosts of desktop apps;
     * `allowsLoopback` admits localhost and 127.0.0.1 with any port.
     *
     * @var array<string, array{names: list<string>, hosts: list<string>, localHosts: list<string>, allowsLoopback: bool}>
     */
    private const KNOWN_APPLICATIONS = [
        'claude-code' => ['names' => ['claude code'], 'hosts' => [], 'localHosts' => [], 'allowsLoopback' => true],
        'vscode' => ['names' => ['visual studio code', 'vs code', 'vscode'], 'hosts' => ['vscode.dev', 'insiders.vscode.dev'], 'localHosts' => [], 'allowsLoopback' => true],
        'cursor' => ['names' => ['cursor'], 'hosts' => [], 'localHosts' => ['anysphere.cursor-mcp', 'anysphere.cursor-retrieval'], 'allowsLoopback' => true],
        'chatgpt' => ['names' => ['chatgpt', 'openai'], 'hosts' => ['chatgpt.com', 'chat.openai.com'], 'localHosts' => [], 'allowsLoopback' => false],
        'claude' => ['names' => ['claude'], 'hosts' => ['claude.ai', 'claude.com'], 'localHosts' => [], 'allowsLoopback' => false],
    ];

    /**
     * @return array{trust: string, icon: string}  icon is the key of a known application, or '' for none
     */
    public function recognize(string $clientName, string $redirectHost): array
    {
        $applicationKey = $this->matchApplication($clientName);
        if ($applicationKey === null) {
            return ['trust' => self::TRUST_UNKNOWN, 'icon' => ''];
        }

        $application = self::KNOWN_APPLICATIONS[$applicationKey];
        $host = strtolower($redirectHost);
        $hostWithoutPort = (string) preg_replace('/:\d+$/', '', $host);

        if (in_array($host, $application['hosts'], true)) {
            return ['trust' => self::TRUST_VERIFIED, 'icon' => $applicationKey];
        }

        $isLoopback = in_array($hostWithoutPort, ['localhost', '127.0.0.1', '[::1]'], true);
        if (in_array($host, $application['localHosts'], true) || ($application['allowsLoopback'] && $isLoopback)) {
            return ['trust' => self::TRUST_LOCAL, 'icon' => $applicationKey];
        }

        return ['trust' => self::TRUST_MISMATCH, 'icon' => ''];
    }

    /**
     * An exact name, or the name followed by a space and anything (clients add a server label,
     * as in "Claude Code (website)").
     */
    private function matchApplication(string $clientName): ?string
    {
        $name = mb_strtolower(trim($clientName));
        if ($name === '') {
            return null;
        }

        foreach (self::KNOWN_APPLICATIONS as $key => $application) {
            foreach ($application['names'] as $knownName) {
                if ($name === $knownName || strpos($name, $knownName . ' ') === 0) {
                    return $key;
                }
            }
        }

        return null;
    }
}
