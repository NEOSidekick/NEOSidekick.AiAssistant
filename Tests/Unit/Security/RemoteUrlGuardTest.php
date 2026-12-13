<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Security;

use InvalidArgumentException;
use NEOSidekick\AiAssistant\Security\RemoteUrlGuard;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The guard must refuse every URL whose host is, or resolves to, a non-public address, so that the
 * server cannot be made to fetch internal services. DNS is replaced by a fixed map in these tests.
 */
class RemoteUrlGuardTest extends TestCase
{
    private const DNS = [
        'public.example' => ['93.184.215.14'],
        'public-v6.example' => ['2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
        'localhost' => ['127.0.0.1', '::1'],
        'private.example' => ['10.0.0.5'],
        'mixed.example' => ['93.184.215.14', '192.168.1.10'],
        'dam.intranet.example' => ['10.20.30.40'],
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function refusedUrlProvider(): array
    {
        return [
            'localhost' => ['http://localhost/'],
            'IPv4 loopback' => ['http://127.0.0.1/'],
            'RFC 1918 10/8' => ['http://10.1.2.3/'],
            'RFC 1918 172.16/12' => ['http://172.16.0.1/'],
            'RFC 1918 192.168/16' => ['http://192.168.1.1/'],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'],
            'CGNAT' => ['http://100.64.0.1/'],
            'this network' => ['http://0.0.0.0/'],
            'multicast' => ['http://224.0.0.1/'],
            'broadcast' => ['http://255.255.255.255/'],
            'IPv6 loopback' => ['http://[::1]/'],
            'IPv6 unique local' => ['http://[fd00::1]/'],
            'IPv6 link-local' => ['http://[fe80::1]/'],
            'IPv4-mapped IPv6 loopback' => ['http://[::ffff:127.0.0.1]/'],
            'IPv4-mapped IPv6 metadata' => ['http://[::ffff:a9fe:a9fe]/'],
            'host resolving to a private IP' => ['https://private.example/image.png'],
            'host resolving to a public and a private IP' => ['https://mixed.example/image.png'],
            'unresolvable host' => ['https://does-not-exist.example/image.png'],
            'ftp' => ['ftp://public.example/image.png'],
            'file' => ['file:///etc/passwd'],
            'not a URL' => ['image.png'],
        ];
    }

    /**
     * @test
     * @dataProvider refusedUrlProvider
     */
    public function aUrlToANonPublicAddressIsRefused(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->createGuard()->assertUrlIsAllowed($url);
    }

    /**
     * @test
     */
    public function aHostResolvingToAPublicIpIsAllowedAndPinnedToThatIp(): void
    {
        self::assertSame(
            ['host' => 'public.example', 'port' => 443, 'ip' => '93.184.215.14'],
            $this->createGuard()->assertUrlIsAllowed('https://public.example/image.png')
        );
    }

    /**
     * @test
     */
    public function aHostResolvingToAPublicIpv6AddressIsAllowed(): void
    {
        self::assertSame(
            ['host' => 'public-v6.example', 'port' => 8080, 'ip' => '2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
            $this->createGuard()->assertUrlIsAllowed('http://public-v6.example:8080/image.png')
        );
    }

    /**
     * @test
     */
    public function aPublicIpLiteralIsAllowed(): void
    {
        self::assertSame(
            ['host' => '93.184.215.14', 'port' => 80, 'ip' => '93.184.215.14'],
            $this->createGuard()->assertUrlIsAllowed('http://93.184.215.14/image.png')
        );
    }

    /**
     * @test
     */
    public function aPrivateHostListedInAllowedPrivateHostsIsAllowed(): void
    {
        self::assertSame(
            ['host' => 'dam.intranet.example', 'port' => 443, 'ip' => '10.20.30.40'],
            $this->createGuard(['DAM.intranet.example'])->assertUrlIsAllowed('https://dam.intranet.example/image.png')
        );
    }

    /**
     * @test
     */
    public function allowedPrivateHostsDoNotAllowOtherPrivateHosts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->createGuard(['dam.intranet.example'])->assertUrlIsAllowed('https://private.example/image.png');
    }

    /**
     * @param list<string> $allowedPrivateHosts
     */
    private function createGuard(array $allowedPrivateHosts = []): RemoteUrlGuard
    {
        $guard = new class (self::DNS) extends RemoteUrlGuard {
            /**
             * @param array<string, list<string>> $dns
             */
            public function __construct(private readonly array $dns)
            {
            }

            protected function resolveHost(string $host): array
            {
                return $this->dns[$host] ?? [];
            }
        };

        $property = new ReflectionProperty(RemoteUrlGuard::class, 'allowedPrivateHosts');
        $property->setAccessible(true);
        $property->setValue($guard, $allowedPrivateHosts);

        return $guard;
    }
}
