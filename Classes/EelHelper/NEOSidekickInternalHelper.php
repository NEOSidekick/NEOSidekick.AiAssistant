<?php

namespace NEOSidekick\AiAssistant\EelHelper;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\Eel\ProtectedContextAwareInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Http\BaseUriProvider;
use Neos\Flow\Http\Exception as HttpException;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Package\Exception as PackageException;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Persistence\Doctrine\PersistenceManager;
use Neos\Flow\Security\Authorization\PrivilegeManagerInterface;
use Neos\Flow\Security\Cryptography\HashService;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Service\UserService;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use NEOSidekick\AiAssistant\Service\SiteService;
use NEOSidekick\AiAssistant\Service\AgentInstallHostCollector;
use NEOSidekick\AiAssistant\Service\AgentKeyPairService;
use Throwable;

class NEOSidekickInternalHelper implements ProtectedContextAwareInterface
{
    /**
     * @Flow\InjectConfiguration()
     * @var array
     */
    protected $settings = [];

    /**
     * @Flow\Inject
     * @var HashService
     */
    protected $hashService;

    /**
     * @Flow\Inject
     * @var UserService
     */
    protected $userService;

    /**
     * @Flow\Inject
     * @var PersistenceManager
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var DomainRepository
     */
    protected $domainRepository;

    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

    /**
     * @Flow\Inject
     * @var PrivilegeManagerInterface
     */
    protected $privilegeManager;

    /**
     * @Flow\Inject
     * @var PackageManager
     */
    protected $packageManager;

    /**
     * @Flow\Inject
     * @var BaseUriProvider
     */
    protected $baseUriProvider;

    /**
     * @Flow\Inject
     * @var AgentInstallHostCollector
     */
    protected $agentInstallHostCollector;

    /**
     * @Flow\Inject
     * @var AgentKeyPairService
     */
    protected $agentKeyPairService;

    /**
     * @Flow\InjectConfiguration(path="languageDimensionName")
     * @var string
     */
    protected $languageDimensionName;

    #[\Neos\Flow\Annotations\Inject]
    protected \NEOSidekick\AiAssistant\Service\ContentRepositoryProvider $contentRepositoryProvider;

    #[Flow\Inject]
    protected ContentDimensionResolver $contentDimensionResolver;

    #[Flow\Inject]
    protected SiteService $siteService;

    /**
     * @Flow\InjectConfiguration(package="Neos.Flow", path="session.cookie.samesite")
     * @var string|null
     */
    protected $sessionCookieSameSite;

    /**
     * Neos 9 replacement for the `Neos.Ui.ContentDimensions.contentDimensionsByName()` call in our
     * frontendConfiguration: the core helper now requires a ContentRepositoryId argument, which is
     * not available in that Eel context, so we resolve the CR ourselves and delegate.
     */
    public function contentDimensionsByName(): array
    {
        $contentRepositoryId = $this->contentRepositoryProvider->getContentRepositoryId();
        return (new \Neos\Neos\Ui\Fusion\Helper\ContentDimensionsHelper())->contentDimensionsByName($contentRepositoryId);
    }

    /**
     * The content dimensions as the assistant reads them, in the shape of the Neos 8 dimension
     * presets: with the default preset and each value's fallback chain, which the Neos UI 9 store
     * does not hold.
     *
     * @return array<string, array<string, mixed>>
     */
    public function assistantContentDimensions(ActionRequest $request): array
    {
        $site = $this->siteService->findSiteOfRequest(null, $request->getHttpRequest()->getUri()->getHost());

        return $this->contentDimensionResolver->describeConfiguration($site);
    }

    public function isEnabled(): bool
    {
        return $this->privilegeManager->isPrivilegeTargetGranted('NEOSidekick.AiAssistant:CanUse');
    }

    public function userId(): string
    {
        return sha1($this->persistenceManager->getIdentifierByObject($this->userService->getBackendUser()));
    }

    public function sessionsIsSameSite(): bool
    {
        return strtolower($this->sessionCookieSameSite ?? '') === 'strict';
    }

    public function apiDomain(): string
    {
        return $this->settings['Internal']['apiDomain'];
    }

    /**
     * The installed version of this package, forwarded to the assistant as an iframe parameter so
     * plugin rollout can be segmented server-side.
     *
     * Source and path installs DO resolve: Composer records them in composer.lock, so a checkout
     * tracking a branch reports its branch alias (e.g. `dev-main`). The empty string — on which the
     * parameter is omitted rather than sent blank — happens only when the package is not registered
     * with Composer at all.
     */
    public function pluginVersion(): string
    {
        if (!$this->packageManager->isPackageAvailable('NEOSidekick.AiAssistant')) {
            return '';
        }

        try {
            return (string)$this->packageManager->getPackage('NEOSidekick.AiAssistant')->getInstalledVersion();
        } catch (PackageException $exception) {
            return '';
        }
    }

    public function apiKey(): string
    {
        return $this->settings['apikey'];
    }

    public function domain(): string
    {
        $trustedDomain = $this->resolveTrustedDomain();
        if ($trustedDomain !== null) {
            return $trustedDomain;
        }

        // No active HTTP request (e.g. CLI) and no configured baseUri:
        // fall back to the previous globals-based behaviour as a last resort.
        $uriFromGlobals = ServerRequest::getUriFromGlobals();
        $schemeFromGlobals = $uriFromGlobals->getScheme() ?: 'http';
        return "$schemeFromGlobals://" . $uriFromGlobals->getHost();
    }

    /**
     * The site domain as derived from a Neos domain record or from Flow's configured /
     * trusted-proxy corrected base URI - null when neither exists. This is the embed's
     * `domain`, the public site host; the signing-key push labels the installation with its
     * base or request origin instead (AgentInstallHostCollector), never with a Domain record.
     *
     * Null is the case in which {@see domain()} falls back to a superglobals guess
     * (typically "http://localhost" on the CLI). That guess is fine as a display value
     * but must never be persisted anywhere as an identity.
     */
    public function resolveTrustedDomain(): ?string
    {
        $currentDomain = $this->domainRepository->findOneByActiveRequest();
        if ($currentDomain) {
            $scheme = $currentDomain->getScheme() ?: $this->schemeFromActiveRequest();
            return "$scheme://" . $currentDomain->getHostname();
        }

        // No matching Neos domain record: derive the public base URI from the
        // active HTTP request rather than the raw superglobals. ServerRequest::
        // getUriFromGlobals() bypasses Flow's trusted-proxy handling and would
        // leak the internal upstream host (e.g. "web") whenever the site runs
        // behind a reverse proxy — for example a headless / Zebra Next.js
        // frontend. BaseUriProvider honours the configured baseUri and the
        // trusted-proxy corrected request, so it returns the real public host.
        try {
            return rtrim((string)$this->baseUriProvider->getConfiguredBaseUriOrFallbackToCurrentRequest(), '/');
        } catch (HttpException $exception) {
            return null;
        }
    }

    private function schemeFromActiveRequest(): string
    {
        try {
            return $this->baseUriProvider->getConfiguredBaseUriOrFallbackToCurrentRequest()->getScheme() ?: 'https';
        } catch (HttpException $exception) {
            return ServerRequest::getUriFromGlobals()->getScheme() ?: 'http';
        }
    }

    public function siteName(): string
    {
        $currentDomain = $this->domainRepository->findOneByActiveRequest();
        if ($currentDomain !== null) {
            $currentSite = $currentDomain->getSite();
        } else {
            $currentSite = $this->siteRepository->findFirstOnline();
        }
        return $currentSite ? $currentSite->getName() : '';
    }

    /**
     * The node name of the site that owns the address this request is served on, empty when
     * that cannot be told. NEOSidekick finds a website's settings by it, so it must never name
     * a site of another address.
     *
     * One guard covers everything: the host of {@see domain()} must be the real request host,
     * a leading `www.` aside. It fails when the embed's `domain` is a Domain record that only
     * suffix-matches the request host, or a configured base URI on another host - a copy at
     * `staging.example.com` therefore never claims the site of `example.com`.
     *
     * Behind the guard it is the site of the active Domain record with the request host - the
     * records are compared here, because DomainRepository::findByHost() and findOneByHost()
     * match by suffix -, else the only online site when no record has that host. A record with
     * the exact host wins over one that differs by `www.`; records naming several sites answer
     * nothing.
     *
     * Evaluated on every Neos UI load, so it never throws.
     */
    public function addressSite(): string
    {
        try {
            $requestOrigin = $this->agentInstallHostCollector->resolveRequestOrigin();
            $requestHost = $requestOrigin === null ? null : AgentInstallHostCollector::hostOf($requestOrigin);
            if ($requestHost === null) {
                return '';
            }
            $domainHost = AgentInstallHostCollector::hostOf($this->domain());
            if ($domainHost === null || self::withoutLeadingWww($domainHost) !== self::withoutLeadingWww($requestHost)) {
                return '';
            }

            $siteNodeNames = $this->siteNodeNamesOfDomainRecordsWithHost($requestHost);
            if ($siteNodeNames !== []) {
                return count($siteNodeNames) === 1 ? $siteNodeNames[0] : '';
            }

            $onlineSites = $this->siteRepository->findOnline()->toArray();

            return count($onlineSites) === 1 ? (string)$onlineSites[0]->getNodeName() : '';
        } catch (Throwable $throwable) {
            return '';
        }
    }

    /**
     * The sites of the active Domain records with exactly the given host; without one, of
     * those whose host differs from it only by a leading `www.`.
     *
     * @return array<int, string> Distinct site node names
     */
    private function siteNodeNamesOfDomainRecordsWithHost(string $host): array
    {
        $exactMatches = [];
        $wwwMatches = [];
        foreach ($this->domainRepository->findAll()->toArray() as $domain) {
            if (!$domain instanceof Domain || !$domain->getActive() || $domain->getSite() === null) {
                continue;
            }
            $recordHost = strtolower(trim((string)$domain->getHostname()));
            $siteNodeName = (string)$domain->getSite()->getNodeName();
            if ($recordHost === $host) {
                $exactMatches[$siteNodeName] = $siteNodeName;
            } elseif (self::withoutLeadingWww($recordHost) === self::withoutLeadingWww($host)) {
                $wwwMatches[$siteNodeName] = $siteNodeName;
            }
        }

        return array_values($exactMatches !== [] ? $exactMatches : $wwwMatches);
    }

    private static function withoutLeadingWww(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * The key id of this installation's live signing key, empty without a usable keypair or
     * when the key cannot be read. NEOSidekick maps it to the installation; it is public and
     * proves nothing. Evaluated on every Neos UI load, so it never throws and never creates a
     * key.
     */
    public function installKeyId(): string
    {
        try {
            return $this->agentKeyPairService->getKeyId();
        } catch (Throwable $throwable) {
            return '';
        }
    }

    public function referrer(): ?string
    {
        return $this->settings['referrer'] ?? null;
    }

    public function defaultLanguage(): ?string
    {
        return $this->settings['defaultLanguage'] ?? null;
    }

    public function chatSidebarEnabled(): bool
    {
        return $this->settings['chatSidebarEnabled'] ?? false;
    }

    public function altTextGeneratorModuleConfiguration(): ?array
    {
        return $this->settings['altTextGeneratorModule'] ?? null;
    }

    public function recommendNeosAssetCachePackage(): bool
    {
        return !$this->packageManager->isPackageAvailable('Webandco.AssetUsageCache');
    }

    /**
     * The name of the content dimension that holds the language, so the UI and the assistant read
     * the active language from it instead of assuming the dimension is called `language`.
     */
    public function languageDimensionName(): string
    {
        return $this->languageDimensionName ?: 'language';
    }

    public function languageDimensionValues(): array
    {
        $languageDimension = $this->getLanguageDimension();
        if ($languageDimension === null) {
            return [];
        }

        return array_keys($languageDimension->values->values);
    }

    /**
     * Sitegeist.LostInTranslation allows automatic transcription into different languages
     * with `translationStrategy: 'sync'`. We do not want to write automatically synced properties,
     * but we want to show an explanation in the UI.
     *
     * @return array
     */
    public function languageDimensionSyncPresets(): array
    {
        $languageDimension = $this->getLanguageDimension();
        if ($languageDimension === null) {
            return [];
        }
        $result = [];
        foreach ($languageDimension->values->values as $valueIdentifier => $dimensionValue) {
            if ($dimensionValue->getConfigurationValue('options.translationStrategy') === 'sync') {
                $result[] = $valueIdentifier;
            }
        }
        return $result;
    }

    /**
     * Sitegeist.LostInTranslation allows automatic transcription into different languages
     * with `translationStrategy: 'sync'`. We do not want to write automatically synced properties.
     *
     * @return array
     */
    public function languageDimensionValuesEnabledForEditing(): array
    {
        $languageDimension = $this->getLanguageDimension();
        if ($languageDimension === null) {
            return [];
        }
        $result = [];
        foreach ($languageDimension->values->values as $valueIdentifier => $dimensionValue) {
            if ($dimensionValue->getConfigurationValue('options.translationStrategy') !== 'sync') {
                $result[] = $valueIdentifier;
            }
        }
        return $result;
    }

    /**
     * The `Neos.ContentRepository.contentDimensions` configuration is gone in Neos 9;
     * dimension values (formerly "presets") now come from the content repository's
     * dimension source.
     *
     * NOTE (Neos 9 migration decision): Neos 8 preset identifiers could differ from dimension
     * values and carry `options` config; in Neos 9 the dimension VALUES are the identifiers
     * and per-value configuration is read from the value's `configuration` array
     * (Neos.ContentRepositoryRegistry.contentRepositories.default.contentDimensions.<dim>.values.<value>).
     */
    private function getLanguageDimension(): ?\Neos\ContentRepository\Core\Dimension\ContentDimension
    {
        if (!isset($this->languageDimensionName) || $this->languageDimensionName === '') {
            return null;
        }
        $contentRepository = $this->contentRepositoryProvider->getContentRepository();

        return $contentRepository->getContentDimensionSource()->getDimension(
            new \Neos\ContentRepository\Core\Dimension\ContentDimensionId($this->languageDimensionName)
        );
    }

    /**
     * @inheritDoc
     */
    public function allowsCallOfMethod($methodName): bool
    {
        return true;
    }
}
