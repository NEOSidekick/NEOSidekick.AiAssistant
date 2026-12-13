<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Http\Client\Browser;
use Neos\Flow\Http\Client\CurlEngine;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Media\Domain\Strategy\AssetModelMappingStrategyInterface;
use Neos\Utility\Files;
use Neos\Utility\MediaTypes;
use NEOSidekick\AiAssistant\Security\RemoteUrlGuard;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Upload media assets to the Neos media library from remote URLs.
 *
 * Uses the same internal naming semantics as Neos.Media.Browser's uploadAction.
 *
 * @Flow\Scope("singleton")
 */
class MediaAssetUploadService
{
    private const MAXIMUM_REDIRECTS = 5;

    /**
     * Used when php.ini sets no upload limit, as cURL keeps the whole download in memory.
     */
    private const FALLBACK_MAXIMUM_FILE_SIZE = 20971520;

    /**
     * @Flow\Inject
     * @var Browser
     */
    protected $browser;

    /**
     * @Flow\Inject
     * @var ResourceManager
     */
    protected $resourceManager;

    /**
     * @Flow\Inject
     * @var AssetRepository
     */
    protected $assetRepository;

    /**
     * @Flow\Inject
     * @var AssetModelMappingStrategyInterface
     */
    protected $assetModelMappingStrategy;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\InjectConfiguration(package="Neos.Flow", path="resource.extensionsBlockedFromUpload")
     * @var array<string, bool>|null
     */
    protected $extensionsBlockedFromUpload;

    /**
     * @Flow\Inject
     * @var RemoteUrlGuard
     */
    protected $remoteUrlGuard;

    /**
     * The largest file in bytes that is downloaded, see getMaximumFileSize()
     *
     * @var int|null
     */
    protected $maximumFileSize;

    /**
     * Upload an asset from a remote URL.
     *
     * @param string $sourceUrl
     * @param string|null $title Optional title to set on the asset
     * @param string|null $caption Optional caption to set on the asset
     * @return array<string, mixed>
     */
    public function uploadFromUrl(string $sourceUrl, ?string $title = null, ?string $caption = null): array
    {
        $sourceUrl = trim($sourceUrl);
        $response = $this->downloadFollowingRedirects($sourceUrl);

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new \RuntimeException(
                sprintf('Downloading the source URL failed with HTTP status %d.', $response->getStatusCode()),
                502
            );
        }

        // Flow checks blocked extensions on import, where a stream has no name yet: check before storing anything.
        $filename = $this->resolveFilename(
            $sourceUrl,
            $response->getHeaderLine('Content-Disposition'),
            $response->getHeaderLine('Content-Type')
        );
        $this->assertFilenameIsNotBlocked($filename);

        $contentLength = $response->getHeaderLine('Content-Length');
        if (ctype_digit($contentLength) && (int)$contentLength > $this->getMaximumFileSize()) {
            throw $this->createFileTooLargeException();
        }

        $responseBody = $response->getBody();
        $importStream = fopen('php://temp', 'wb+');
        if ($importStream === false) {
            throw new \RuntimeException('Could not create temporary stream for downloaded asset.', 500);
        }

        if ($responseBody->isSeekable()) {
            $responseBody->rewind();
        }
        $copiedBytes = 0;
        while (!$responseBody->eof()) {
            $chunk = $responseBody->read(8192);
            $copiedBytes += strlen($chunk);
            if ($copiedBytes > $this->getMaximumFileSize()) {
                fclose($importStream);
                throw $this->createFileTooLargeException();
            }
            fwrite($importStream, $chunk);
        }
        rewind($importStream);

        try {
            $resource = $this->resourceManager->importResource($importStream);
        } finally {
            if (is_resource($importStream)) {
                fclose($importStream);
            }
        }

        $resource->setFilename($filename);

        $existingAsset = $this->assetRepository->findOneByResourceSha1($resource->getSha1());
        $isNewAsset = !($existingAsset instanceof AssetInterface);

        if ($isNewAsset) {
            $assetModelClassName = $this->assetModelMappingStrategy->map($resource);
            $asset = new $assetModelClassName($resource);

            if (!$asset instanceof AssetInterface) {
                throw new \RuntimeException(sprintf(
                    'Mapped asset model "%s" is not a valid AssetInterface implementation.',
                    $assetModelClassName
                ));
            }
        } else {
            $asset = $existingAsset;
            $this->resourceManager->deleteResource($resource);
        }

        if ($title !== null) {
            $asset->setTitle($title);
        }
        if ($caption !== null) {
            $asset->setCaption($caption);
        }

        if ($isNewAsset) {
            $this->assetRepository->add($asset);
        } elseif ($title !== null || $caption !== null) {
            $this->assetRepository->update($asset);
        }

        $this->persistenceManager->persistAll();

        $assetResource = $asset->getResource();
        $previewUrl = $assetResource !== null ? ($this->resourceManager->getPublicPersistentResourceUri($assetResource) ?? '') : '';

        return [
            'created' => $isNewAsset,
            'sourceUrl' => $sourceUrl,
            'asset' => [
                'identifier' => $asset->getIdentifier(),
                'filename' => $assetResource !== null ? $assetResource->getFilename() : '',
                'title' => $asset->getTitle() ?? '',
                'caption' => $asset->getCaption() ?? '',
                'mediaType' => $asset->getMediaType(),
                'previewUrl' => $previewUrl,
            ]
        ];
    }

    /**
     * Fetches the URL and follows redirects itself, so that every hop passes the RemoteUrlGuard:
     * otherwise a public URL could redirect to an internal one.
     *
     * @param string $sourceUrl
     * @return ResponseInterface the first response that is not a redirect
     */
    protected function downloadFollowingRedirects(string $sourceUrl): ResponseInterface
    {
        $url = $sourceUrl;
        $redirectCount = 0;
        while (true) {
            $target = $this->remoteUrlGuard->assertUrlIsAllowed($url);
            $response = $this->requestPinnedToCheckedAddress($url, $target);

            $location = $response->getHeaderLine('Location');
            if ($response->getStatusCode() < 300 || $response->getStatusCode() > 399 || $location === '') {
                return $response;
            }
            if ($redirectCount >= self::MAXIMUM_REDIRECTS) {
                throw new \RuntimeException(
                    sprintf('The source URL redirects more than %d times.', self::MAXIMUM_REDIRECTS),
                    502
                );
            }
            // A Location header may be relative to the URL that answered with it
            $url = (string)UriResolver::resolve(new Uri($url), new Uri($location));
            $redirectCount++;
        }
    }

    /**
     * Sends one GET request without following redirects. With the cURL engine, the request goes to the IP
     * address the guard checked (CURLOPT_RESOLVE), so a second DNS lookup cannot point it elsewhere, and
     * the download is aborted once it exceeds the size limit. The options are set on a copy of the engine
     * that is only used for this request, so they never apply to other requests of the Browser.
     *
     * @param string $url
     * @param array{host: string, port: int, ip: string} $target
     * @return ResponseInterface
     */
    protected function requestPinnedToCheckedAddress(string $url, array $target): ResponseInterface
    {
        $maximumFileSize = $this->getMaximumFileSize();
        $sizeLimitExceeded = false;

        $originalEngine = $this->browser->getRequestEngine();
        if ($originalEngine instanceof CurlEngine) {
            $engine = clone $originalEngine;
            $engine->setOption(CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            $engine->setOption(CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            $engine->setOption(CURLOPT_FOLLOWLOCATION, false);
            // An IP literal host is connected to directly; host names are mapped to the checked address
            if (filter_var(trim($target['host'], '[]'), FILTER_VALIDATE_IP) === false) {
                $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
                $engine->setOption(CURLOPT_RESOLVE, [sprintf('%s:%d:%s', $target['host'], $target['port'], $ip)]);
            }
            // cURL keeps the whole body in memory: stop as soon as Content-Length or the received bytes exceed the limit
            $engine->setOption(CURLOPT_NOPROGRESS, false);
            $engine->setOption(
                CURLOPT_XFERINFOFUNCTION,
                static function ($curlHandle, int $downloadTotal, int $downloaded) use (&$sizeLimitExceeded, $maximumFileSize): int {
                    if ($downloadTotal > $maximumFileSize || $downloaded > $maximumFileSize) {
                        $sizeLimitExceeded = true;
                        return 1;
                    }
                    return 0;
                }
            );
            $this->browser->setRequestEngine($engine);
        }

        $this->browser->setFollowRedirects(false);
        try {
            return $this->browser->request($url, 'GET');
        } catch (ClientExceptionInterface $exception) {
            if ($sizeLimitExceeded) {
                throw $this->createFileTooLargeException();
            }
            throw new \RuntimeException('Downloading the source URL failed: ' . $exception->getMessage(), 502, $exception);
        } finally {
            if ($originalEngine instanceof CurlEngine) {
                $this->browser->setRequestEngine($originalEngine);
            }
        }
    }

    /**
     * The same limit as for uploads in the Neos media browser: the smaller of post_max_size and
     * upload_max_filesize, so a file an editor cannot upload cannot be imported from a URL either.
     */
    protected function getMaximumFileSize(): int
    {
        return $this->maximumFileSize ??= self::maximumFileSizeFromIniValues(
            (string)ini_get('post_max_size'),
            (string)ini_get('upload_max_filesize')
        );
    }

    /**
     * A value of 0 (or below) means "no limit" in php.ini, so it is ignored; if neither value sets a limit,
     * the fallback applies.
     */
    public static function maximumFileSizeFromIniValues(string ...$iniValues): int
    {
        $limits = [];
        foreach ($iniValues as $iniValue) {
            if ((float)trim($iniValue) > 0) {
                $limits[] = (int)Files::sizeStringToBytes(trim($iniValue));
            }
        }
        return $limits === [] ? self::FALLBACK_MAXIMUM_FILE_SIZE : min($limits);
    }

    protected function createFileTooLargeException(): \RuntimeException
    {
        return new \RuntimeException(sprintf(
            'The file at the source URL is larger than the allowed %d bytes and cannot be imported.',
            $this->getMaximumFileSize()
        ), 413);
    }

    /**
     * Rejects a filename if any part after a dot is listed in Neos.Flow.resource.extensionsBlockedFromUpload,
     * e.g. "php" and "png" in "foo.php.png", "htaccess" in ".htaccess".
     *
     * @param string $filename
     * @return void
     */
    protected function assertFilenameIsNotBlocked(string $filename): void
    {
        $basename = basename(str_replace('\\', '/', rtrim($filename, ". \t\n\r\0\x0B")));
        foreach (array_slice(explode('.', $basename), 1) as $extension) {
            if (($this->extensionsBlockedFromUpload[strtolower($extension)] ?? false) === true) {
                throw new InvalidArgumentException(sprintf(
                    'Files with the extension "%s" cannot be uploaded.',
                    strip_tags($extension)
                ));
            }
        }
    }

    /**
     * @param string $sourceUrl
     * @param string $contentDispositionHeader
     * @param string $contentTypeHeader
     * @return string
     */
    protected function resolveFilename(
        string $sourceUrl,
        string $contentDispositionHeader,
        string $contentTypeHeader
    ): string {
        $filename = $this->parseContentDispositionFilename($contentDispositionHeader);

        if ($filename === null) {
            $path = parse_url($sourceUrl, PHP_URL_PATH);
            $filename = is_string($path) ? basename($path) : '';
            $filename = rawurldecode($filename);
        }

        $filename = str_replace('\\', '/', trim($filename));
        $filename = basename($filename);
        $filename = preg_replace('/[\x00-\x1F\x7F]/', '', $filename) ?? '';

        if ($filename === '' || $filename === '.' || $filename === '..') {
            $filename = 'downloaded-asset';
        }

        if (pathinfo($filename, PATHINFO_EXTENSION) === '') {
            $contentTypeParts = explode(';', $contentTypeHeader, 2);
            $mediaType = trim($contentTypeParts[0] ?? '');
            $extension = $mediaType !== '' ? MediaTypes::getFilenameExtensionFromMediaType($mediaType) : '';
            if ($extension !== '') {
                $filename .= '.' . $extension;
            }
        }

        return $filename;
    }

    /**
     * @param string $contentDispositionHeader
     * @return string|null
     */
    protected function parseContentDispositionFilename(string $contentDispositionHeader): ?string
    {
        if ($contentDispositionHeader === '') {
            return null;
        }

        if (preg_match('/filename\\*=([^;]+)/i', $contentDispositionHeader, $matches) === 1) {
            $value = trim($matches[1], " \t\n\r\0\x0B\"'");
            if (str_contains($value, "''")) {
                [, $encodedFilename] = explode("''", $value, 2);
                return rawurldecode($encodedFilename);
            }
            return rawurldecode($value);
        }

        if (preg_match('/filename="?([^\";]+)"?/i', $contentDispositionHeader, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }
}
