<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Security;

use InvalidArgumentException;
use Neos\Flow\Annotations as Flow;

/**
 * Decides whether the server may fetch a remote URL on behalf of a caller (SSRF protection).
 *
 * A URL is accepted only if it uses http or https and every address its host resolves to is public.
 * The caller must then connect to the returned IP address, not resolve the host again: otherwise a
 * DNS server could answer with a public address here and with an internal one for the real request.
 *
 * @Flow\Scope("singleton")
 */
class RemoteUrlGuard
{
    /**
     * Ranges filter_var() does not flag with FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE.
     */
    private const ADDITIONAL_BLOCKED_RANGES = [
        '0.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
    ];

    /**
     * Host names a site explicitly allows even though they resolve to non-public addresses.
     *
     * @Flow\InjectConfiguration(path="mediaUpload.allowedPrivateHosts")
     * @var array<int|string, string>|null
     */
    protected $allowedPrivateHosts;

    /**
     * @param string $url
     * @return array{host: string, port: int, ip: string}
     * @throws InvalidArgumentException if the URL must not be fetched
     */
    public function assertUrlIsAllowed(string $url): array
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('The "url" field must be a valid URL.');
        }

        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only "http" and "https" URLs are supported.');
        }

        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            throw new InvalidArgumentException('The URL must contain a host name.');
        }
        $port = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80);

        // parse_url() keeps the brackets around IPv6 literals, e.g. "[::1]"
        $hostWithoutBrackets = trim($host, '[]');
        $addresses = filter_var($hostWithoutBrackets, FILTER_VALIDATE_IP) !== false
            ? [$hostWithoutBrackets]
            : $this->resolveHost($host);
        if ($addresses === []) {
            throw new InvalidArgumentException(sprintf('The host "%s" could not be resolved.', $host));
        }

        if (!$this->isAllowedPrivateHost($host)) {
            foreach ($addresses as $address) {
                if (!$this->isPublicIpAddress($address)) {
                    throw new InvalidArgumentException(
                        'The URL points to a private or internal address and cannot be imported.'
                    );
                }
            }
        }

        return ['host' => $host, 'port' => (int)$port, 'ip' => $addresses[0]];
    }

    /**
     * Returns all IPv4 and IPv6 addresses of a host, IPv4 first. Empty if the host does not resolve.
     *
     * gethostbynamel() uses the system resolver, so /etc/hosts entries such as "localhost" are included.
     *
     * @param string $host
     * @return list<string>
     */
    protected function resolveHost(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        $ipv6Records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($ipv6Records as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($addresses));
    }

    protected function isAllowedPrivateHost(string $host): bool
    {
        foreach ($this->allowedPrivateHosts ?? [] as $allowedHost) {
            if (is_string($allowedHost) && strtolower(trim($allowedHost)) === $host) {
                return true;
            }
        }
        return false;
    }

    protected function isPublicIpAddress(string $address): bool
    {
        $packedAddress = @inet_pton($address);
        if ($packedAddress === false) {
            return false;
        }

        // An IPv4-mapped IPv6 address (::ffff:a.b.c.d) reaches the embedded IPv4 address, so judge that one
        if (strlen($packedAddress) === 16 && str_starts_with($packedAddress, str_repeat("\0", 10) . "\xff\xff")) {
            $packedAddress = substr($packedAddress, 12);
            $address = (string)inet_ntop($packedAddress);
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        foreach (self::ADDITIONAL_BLOCKED_RANGES as $range) {
            if ($this->isInRange($packedAddress, $range)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Compares the first prefix-length bits of a packed address with those of a CIDR range.
     */
    private function isInRange(string $packedAddress, string $range): bool
    {
        [$network, $prefixLength] = explode('/', $range);
        $packedNetwork = (string)inet_pton($network);
        if (strlen($packedNetwork) !== strlen($packedAddress)) {
            return false;
        }

        $prefixLength = (int)$prefixLength;
        $fullBytes = intdiv($prefixLength, 8);
        if (substr($packedAddress, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }

        $remainingBits = $prefixLength % 8;
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xff << (8 - $remainingBits)) & 0xff;
        return (ord($packedAddress[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }
}
