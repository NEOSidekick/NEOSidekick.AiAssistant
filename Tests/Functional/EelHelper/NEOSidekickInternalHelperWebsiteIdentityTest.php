<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\EelHelper;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\Flow\Http\BaseUriProvider;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Flow\Tests\FunctionalTestRequestHandler;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Utility\ObjectAccess;
use NEOSidekick\AiAssistant\Domain\Repository\AgentSigningKeyRecordRepository;
use NEOSidekick\AiAssistant\EelHelper\NEOSidekickInternalHelper;
use NEOSidekick\AiAssistant\Tests\Functional\SigningKeyRecordSeeding;
use RuntimeException;

/**
 * The two values by which NEOSidekick finds a website's settings: the site that owns the address
 * a request is served on, and the installation's key id. Both are sent with every assistant
 * frame and module call, so a wrong site would hand one website the settings of another - the
 * helper answers nothing rather than guess - and both are evaluated on every Neos UI load, so
 * neither may throw.
 *
 * Against the real Domain records, the real request and Neos' own domain matching: the embed's
 * `domain` is the Domain record Neos matches BY SUFFIX, which is exactly what the guard is for.
 */
class NEOSidekickInternalHelperWebsiteIdentityTest extends FunctionalTestCase
{
    use SigningKeyRecordSeeding;

    private const FIXTURE_KID = '6a6e0a3b6e0bc7a0127a00700b3edc6a952b722c60584ce959d54e82d683c334';

    protected static $testablePersistenceEnabled = true;

    /**
     * Flow's configured `http.baseUri` as the test process found it, put back after each test.
     */
    private ?string $configuredBaseUriToRestore = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->configuredBaseUriToRestore = ObjectAccess::getProperty($this->objectManager->get(BaseUriProvider::class), 'configuredBaseUri', true);
        $this->configureBaseUri(null);
    }

    public function tearDown(): void
    {
        $this->configureBaseUri($this->configuredBaseUriToRestore);
        $this->clearSigningKeyRecord();
        parent::tearDown();
    }

    /** @test */
    public function theSiteOfTheDomainRecordWithTheRequestHostOwnsTheAddress(): void
    {
        $this->addSite('first', 'example.com');
        $this->addSite('second', 'example2.com');

        self::assertSame('second', $this->addressSiteOn('example2.com'));
        self::assertSame('first', $this->addressSiteOn('example.com'));
    }

    /**
     * `www.<host>` and `<host>` are one address to NEOSidekick. Neos matches the first direction
     * by suffix and the second not at all, so with two sites online only the record itself can
     * have named the site.
     *
     * @test
     */
    public function aLeadingWwwOnEitherSideStillNamesTheSiteOfTheRecord(): void
    {
        $this->addSite('first', 'example.com');
        $this->addSite('second', 'www.example2.com');

        self::assertSame('first', $this->addressSiteOn('www.example.com'), 'the request carries the www');
        self::assertSame('second', $this->addressSiteOn('example2.com'), 'the record carries the www');
    }

    /** @test */
    public function aRecordWithTheExactHostWinsOverOneThatDiffersByWww(): void
    {
        $this->addSite('bare', 'example.com');
        $this->addSite('www', 'www.example.com');

        self::assertSame('www', $this->addressSiteOn('www.example.com'));
        self::assertSame('bare', $this->addressSiteOn('example.com'));
    }

    /**
     * The staging copy of a production database: Neos serves `staging.example.com` with
     * production's Domain record, and the embed's `domain` is production's address. Naming
     * production's site there would hand the copy production's settings - also when it is the
     * only site, where the fallback would otherwise name it.
     *
     * @test
     */
    public function aHostThatOnlySuffixMatchesADomainRecordOwnsNoSite(): void
    {
        $this->addSite('production', 'example.com');

        self::assertSame('', $this->addressSiteOn('staging.example.com'));
        self::assertSame('https://example.com', $this->helper()->domain(), 'the suffix-matched record is what the embed sends');
    }

    /**
     * A backend host without a Domain record of its own (a tunnel, a ddev host) is the address of
     * the only site there is. An offline site does not count, an inactive record matches nothing.
     *
     * @test
     */
    public function withoutAMatchingDomainRecordTheOnlyOnlineSiteOwnsTheAddress(): void
    {
        $this->addSite('only', 'example.com');
        $this->addSite('offline', 'offline.example', false);
        $this->addSite('prepared', 'tunnel.example', false, false);

        self::assertSame('only', $this->addressSiteOn('tunnel.example'));
    }

    /** @test */
    public function withoutAMatchingDomainRecordAndSeveralOnlineSitesNoSiteOwnsTheAddress(): void
    {
        $this->addSite('first', 'example.com');
        $this->addSite('second', 'example2.com');
        $this->addSite('third', 'tunnel.example', true, false);

        self::assertSame('', $this->addressSiteOn('tunnel.example'), 'an inactive record names no site either');
    }

    /**
     * The copy that kept production's `http.baseUri`: without a matching record the embed's
     * `domain` is that base URI, so the request host is not the address the settings are found by.
     *
     * @test
     */
    public function aConfiguredBaseUriOnAnotherHostOwnsNoSite(): void
    {
        $this->addSite('only');
        $this->configureBaseUri('https://www.example.com/');

        self::assertSame('', $this->addressSiteOn('staging.example.net'));
    }

    /** @test */
    public function aConfiguredBaseUriOnTheWwwVariantOfTheRequestHostIsTheSameAddress(): void
    {
        $this->addSite('only');
        $this->configureBaseUri('https://www.example.com/');

        self::assertSame('only', $this->addressSiteOn('example.com'));
    }

    /** @test */
    public function theInstallKeyIdIsTheKidOfTheLiveKeyAndEmptyWithoutAUsableKeypair(): void
    {
        self::assertSame('', $this->helper()->installKeyId(), 'a keyless installation');
        self::assertSame(0, $this->countSigningKeyRecords(), 'and asking mints no key');

        $this->seedSigningKeyRecord();
        self::assertSame(self::FIXTURE_KID, $this->helper()->installKeyId());

        $this->seedSigningKeyRecord('not a private key');
        self::assertSame('', $this->helper()->installKeyId(), 'a pair that cannot sign identifies nothing');
    }

    /**
     * The key id is part of the frontend configuration of every Neos UI load: a database that
     * cannot be read must cost the selector, never the Neos UI.
     *
     * @test
     */
    public function theInstallKeyIdIsEmptyInsteadOfFailingWhenTheKeyCannotBeRead(): void
    {
        $failingRepository = $this->createMock(AgentSigningKeyRecordRepository::class);
        $failingRepository->method('findInstallRecord')->willThrowException(new RuntimeException('the database has gone away'));

        $originalRepository = $this->replaceSigningKeyRecordRepository($failingRepository);
        try {
            self::assertSame('', $this->helper()->installKeyId());
        } finally {
            $this->replaceSigningKeyRecordRepository($originalRepository);
        }
    }

    private function helper(): NEOSidekickInternalHelper
    {
        return $this->objectManager->get(NEOSidekickInternalHelper::class);
    }

    /**
     * What the helper answers while the given host is the active HTTP request of this process,
     * the way Neos serves a backend there.
     */
    private function addressSiteOn(string $host): string
    {
        /** @var FunctionalTestRequestHandler $requestHandler */
        $requestHandler = self::$bootstrap->getActiveRequestHandler();
        $requestHandler->setHttpRequest(new ServerRequest('GET', 'https://' . $host . '/neos/content'));

        return $this->helper()->addressSite();
    }

    /**
     * @param string|null $host The hostname of the site's Domain record, null for a site without one
     */
    private function addSite(string $nodeName, ?string $host = null, bool $online = true, bool $domainActive = true): void
    {
        $site = new Site($nodeName);
        $site->setSiteResourcesPackageKey('NEOSidekick.AiAssistant');
        $site->setState($online ? Site::STATE_ONLINE : Site::STATE_OFFLINE);
        $this->objectManager->get(SiteRepository::class)->add($site);

        if ($host !== null) {
            $domain = new Domain();
            $domain->setSite($site);
            $domain->setScheme('https');
            $domain->setHostname($host);
            $domain->setActive($domainActive);
            $this->objectManager->get(DomainRepository::class)->add($domain);
        }

        $this->persistenceManager->persistAll();
    }

    /**
     * Sets Flow's `http.baseUri` for the embed's `domain`, the way a Settings.yaml would.
     */
    private function configureBaseUri(?string $baseUri): void
    {
        $baseUriProvider = $this->objectManager->get(BaseUriProvider::class);
        ObjectAccess::setProperty($baseUriProvider, 'configuredBaseUri', $baseUri, true);
    }
}
