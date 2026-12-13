<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Neos\Flow\Http\Client\Browser;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\PersistentResource;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Media\Domain\Model\Asset;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Media\Domain\Strategy\AssetModelMappingStrategyInterface;
use NEOSidekick\AiAssistant\Security\RemoteUrlGuard;
use NEOSidekick\AiAssistant\Service\MediaAssetUploadService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Flow checks blocked filename extensions when a resource is imported, but a stream has no name
 * at that point. The upload therefore has to refuse the remote filename itself, before the body
 * is stored: every part after a dot counts, case-insensitively, trailing dots and whitespace ignored.
 *
 * The download itself must not reach internal addresses (every redirect hop is checked) and must
 * stop at the size limit. DNS is replaced by a fixed map, so example.com is public, internal.example is not.
 */
class MediaAssetUploadServiceTest extends TestCase
{
    private const BLOCKED_EXTENSIONS = [
        'htaccess' => true,
        'phar' => true,
        'php' => true,
        'pht' => true,
        'shtml' => true,
        'pdf' => false,
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function blockedFilenameProvider(): array
    {
        return [
            'x.php' => ['x.php'],
            'X.PHP' => ['X.PHP'],
            'x.php.' => ['x.php.'],
            'x.php. .' => ['x.php. .'],
            'x.php.png' => ['x.php.png'],
            'x.phar' => ['x.phar'],
            'x.pht' => ['x.pht'],
            '.htaccess' => ['.htaccess'],
            'x.shtml' => ['x.shtml'],
        ];
    }

    /**
     * @test
     * @dataProvider blockedFilenameProvider
     */
    public function aBlockedFilenameFromTheContentDispositionHeaderIsRefusedBeforeAnythingIsStored(string $filename): void
    {
        $service = $this->createServiceThatMustNotStoreAnything(new Response(
            200,
            ['Content-Disposition' => 'attachment; filename="' . $filename . '"', 'Content-Type' => 'image/png'],
            'body'
        ));

        $this->expectException(InvalidArgumentException::class);
        $service->uploadFromUrl('https://example.com/image.png');
    }

    /**
     * @test
     * @dataProvider blockedFilenameProvider
     */
    public function aBlockedFilenameFromTheUrlPathIsRefusedBeforeAnythingIsStored(string $filename): void
    {
        $service = $this->createServiceThatMustNotStoreAnything(new Response(200, ['Content-Type' => 'image/png'], 'body'));

        $this->expectException(InvalidArgumentException::class);
        $service->uploadFromUrl('https://example.com/files/' . rawurlencode($filename));
    }

    /**
     * @test
     */
    public function anEncodedContentDispositionFilenameIsCheckedInItsDecodedForm(): void
    {
        $service = $this->createServiceThatMustNotStoreAnything(new Response(
            200,
            ['Content-Disposition' => "attachment; filename*=UTF-8''x%2Ephp"],
            'body'
        ));

        $this->expectException(InvalidArgumentException::class);
        $service->uploadFromUrl('https://example.com/image.png');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function acceptedFilenameProvider(): array
    {
        return [
            'photo.jpg' => ['https://example.com/photo.jpg', 'image/jpeg', 'photo.jpg'],
            'doc.pdf, listed but not blocked' => ['https://example.com/doc.pdf', 'application/pdf', 'doc.pdf'],
            'extension from the media type' => ['https://example.com/download', 'image/png; charset=binary', 'download.png'],
        ];
    }

    /**
     * @test
     * @dataProvider acceptedFilenameProvider
     */
    public function anAllowedFilenameIsImportedAndNamed(string $sourceUrl, string $contentType, string $expectedFilename): void
    {
        $resource = $this->createMock(PersistentResource::class);
        $resource->expects(self::once())->method('setFilename')->with($expectedFilename);
        $resource->method('getSha1')->willReturn('da39a3ee5e6b4b0d3255bfef95601890afd80709');

        $resourceManager = $this->createMock(ResourceManager::class);
        $resourceManager->expects(self::once())->method('importResource')->willReturn($resource);

        $assetRepository = $this->createMock(AssetRepository::class);
        $assetRepository->method('findOneByResourceSha1')->willReturn($this->createMock(Asset::class));

        $service = $this->createService(
            new Response(200, ['Content-Type' => $contentType], 'body'),
            $resourceManager,
            $assetRepository,
            $this->createMock(PersistenceManagerInterface::class)
        );

        $result = $service->uploadFromUrl($sourceUrl);

        self::assertFalse($result['created']);
    }

    /**
     * @test
     */
    public function aRedirectToAPublicUrlIsFollowedAndImported(): void
    {
        $resource = $this->createMock(PersistentResource::class);
        $resource->method('getSha1')->willReturn('da39a3ee5e6b4b0d3255bfef95601890afd80709');
        $resourceManager = $this->createMock(ResourceManager::class);
        $resourceManager->expects(self::once())->method('importResource')->willReturn($resource);
        $assetRepository = $this->createMock(AssetRepository::class);
        $assetRepository->method('findOneByResourceSha1')->willReturn($this->createMock(Asset::class));

        $requestedUrls = [];
        $service = $this->createService(
            [
                'https://example.com/image.png' => new Response(302, ['Location' => '/cdn/image.png']),
                'https://example.com/cdn/image.png' => new Response(200, ['Content-Type' => 'image/png'], 'body'),
            ],
            $resourceManager,
            $assetRepository,
            $this->createMock(PersistenceManagerInterface::class),
            $requestedUrls
        );

        $service->uploadFromUrl('https://example.com/image.png');

        self::assertSame(['https://example.com/image.png', 'https://example.com/cdn/image.png'], $requestedUrls);
    }

    /**
     * @test
     */
    public function aRedirectFromAPublicUrlToAnInternalOneIsRefused(): void
    {
        $requestedUrls = [];
        $service = $this->createServiceThatMustNotStoreAnything(
            ['https://example.com/image.png' => new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/'])],
            $requestedUrls
        );

        try {
            $service->uploadFromUrl('https://example.com/image.png');
            self::fail('The redirect to an internal address was followed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(['https://example.com/image.png'], $requestedUrls);
        }
    }

    /**
     * @test
     */
    public function aRedirectToAHostResolvingToAnInternalAddressIsRefused(): void
    {
        $service = $this->createServiceThatMustNotStoreAnything(
            ['https://example.com/image.png' => new Response(301, ['Location' => 'https://internal.example/image.png'])]
        );

        $this->expectException(InvalidArgumentException::class);
        $service->uploadFromUrl('https://example.com/image.png');
    }

    /**
     * @test
     */
    public function aRedirectChainLongerThanFiveIsRefused(): void
    {
        $responses = [];
        for ($hop = 0; $hop <= 6; $hop++) {
            $responses['https://example.com/' . $hop] = new Response(302, ['Location' => '/' . ($hop + 1)]);
        }
        $requestedUrls = [];
        $service = $this->createServiceThatMustNotStoreAnything($responses, $requestedUrls);

        try {
            $service->uploadFromUrl('https://example.com/0');
            self::fail('The redirect chain was followed.');
        } catch (RuntimeException $exception) {
            self::assertSame(502, $exception->getCode());
            self::assertCount(6, $requestedUrls);
        }
    }

    /**
     * @test
     */
    public function aRedirectChainOfFiveIsFollowed(): void
    {
        $responses = [];
        for ($hop = 0; $hop < 5; $hop++) {
            $responses['https://example.com/' . $hop] = new Response(302, ['Location' => '/' . ($hop + 1)]);
        }
        $responses['https://example.com/5'] = new Response(200, ['Content-Type' => 'image/png'], 'body');

        $resource = $this->createMock(PersistentResource::class);
        $resource->method('getSha1')->willReturn('da39a3ee5e6b4b0d3255bfef95601890afd80709');
        $resourceManager = $this->createMock(ResourceManager::class);
        $resourceManager->expects(self::once())->method('importResource')->willReturn($resource);
        $assetRepository = $this->createMock(AssetRepository::class);
        $assetRepository->method('findOneByResourceSha1')->willReturn($this->createMock(Asset::class));

        $service = $this->createService(
            $responses,
            $resourceManager,
            $assetRepository,
            $this->createMock(PersistenceManagerInterface::class)
        );

        self::assertFalse($service->uploadFromUrl('https://example.com/0')['created']);
    }

    /**
     * @test
     */
    public function aBodyOverTheSizeLimitFailsWith413AndNothingIsStored(): void
    {
        $service = $this->createServiceThatMustNotStoreAnything(
            ['https://example.com/image.png' => new Response(200, ['Content-Type' => 'image/png'], str_repeat('x', 11))]
        );
        $this->setProperty($service, 'maximumFileSize', 10);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(413);
        $service->uploadFromUrl('https://example.com/image.png');
    }

    /**
     * @test
     */
    public function aContentLengthOverTheSizeLimitFailsWith413BeforeTheBodyIsRead(): void
    {
        $service = $this->createServiceThatMustNotStoreAnything(
            ['https://example.com/image.png' => new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '11'], 'x')]
        );
        $this->setProperty($service, 'maximumFileSize', 10);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(413);
        $service->uploadFromUrl('https://example.com/image.png');
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function iniValuesProvider(): array
    {
        return [
            'the smaller of both' => ['8M', '2M', 2097152],
            'post_max_size smaller' => ['1G', '64M', 67108864],
            'plain bytes' => ['1048576', '2097152', 1048576],
            'post_max_size unlimited' => ['0', '16M', 16777216],
            'upload_max_filesize unlimited' => ['32M', '0', 33554432],
            'both unlimited falls back to 20 MiB' => ['0', '0', 20971520],
            'negative counts as unlimited' => ['-1', '', 20971520],
        ];
    }

    /**
     * @test
     * @dataProvider iniValuesProvider
     */
    public function theMaximumFileSizeIsTheUploadLimitOfPhpIni(string $postMaxSize, string $uploadMaxFilesize, int $expected): void
    {
        self::assertSame($expected, MediaAssetUploadService::maximumFileSizeFromIniValues($postMaxSize, $uploadMaxFilesize));
    }

    /**
     * @param Response|array<string, Response> $responses
     * @param list<string> $requestedUrls
     */
    private function createServiceThatMustNotStoreAnything(Response|array $responses, array &$requestedUrls = []): MediaAssetUploadService
    {
        $resourceManager = $this->createMock(ResourceManager::class);
        $resourceManager->expects(self::never())->method('importResource');
        $resourceManager->expects(self::never())->method('importResourceFromContent');

        $assetRepository = $this->createMock(AssetRepository::class);
        $assetRepository->expects(self::never())->method('add');

        $persistenceManager = $this->createMock(PersistenceManagerInterface::class);
        $persistenceManager->expects(self::never())->method('persistAll');

        return $this->createService($responses, $resourceManager, $assetRepository, $persistenceManager, $requestedUrls);
    }

    /**
     * @param Response|array<string, Response> $responses one response for every URL, or a response per URL
     * @param list<string> $requestedUrls receives the URLs the Browser was asked for
     * @param ResourceManager&MockObject $resourceManager
     * @param AssetRepository&MockObject $assetRepository
     * @param PersistenceManagerInterface&MockObject $persistenceManager
     */
    private function createService(
        Response|array $responses,
        ResourceManager $resourceManager,
        AssetRepository $assetRepository,
        PersistenceManagerInterface $persistenceManager,
        array &$requestedUrls = []
    ): MediaAssetUploadService {
        $browser = $this->createMock(Browser::class);
        $browser->method('request')->willReturnCallback(
            static function (string $url) use ($responses, &$requestedUrls): Response {
                $requestedUrls[] = $url;
                $response = $responses instanceof Response ? $responses : ($responses[$url] ?? null);
                self::assertNotNull($response, 'Unexpected request to ' . $url);
                return $response;
            }
        );

        $remoteUrlGuard = new class extends RemoteUrlGuard {
            protected function resolveHost(string $host): array
            {
                return ['example.com' => ['93.184.215.14'], 'internal.example' => ['10.0.0.5']][$host] ?? [];
            }
        };

        $service = new MediaAssetUploadService();
        foreach (
            [
                'browser' => $browser,
                'resourceManager' => $resourceManager,
                'assetRepository' => $assetRepository,
                'assetModelMappingStrategy' => $this->createMock(AssetModelMappingStrategyInterface::class),
                'persistenceManager' => $persistenceManager,
                'extensionsBlockedFromUpload' => self::BLOCKED_EXTENSIONS,
                'remoteUrlGuard' => $remoteUrlGuard,
            ] as $propertyName => $value
        ) {
            $this->setProperty($service, $propertyName, $value);
        }

        return $service;
    }

    private function setProperty(MediaAssetUploadService $service, string $propertyName, mixed $value): void
    {
        $property = new ReflectionProperty(MediaAssetUploadService::class, $propertyName);
        $property->setAccessible(true);
        $property->setValue($service, $value);
    }
}
