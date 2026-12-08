<?php

namespace NEOSidekick\AiAssistant\Service;

use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Exception as NeosException;
use Neos\Neos\Routing\Exception\NoSiteException;

/**
 * @Flow\Scope("singleton")
 */
class SiteService
{
    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

    /**
     * @Flow\Inject
     * @var DomainRepository
     */
    protected $domainRepository;

    /**
     * @copyright Taken from: Neos\Neos\Routing\FrontendNodeRoutePartHandler::getSiteByHostname()
     *
     * Returns a site matching the given $hostName
     *
     * @param string $hostName
     *
     * @return Site
     * @throws NoSiteException
     */
    public function getSiteByHostName(string $hostName): Site
    {
        $domain = $this->domainRepository->findOneByHost($hostName, true);
        if ($domain !== null) {
            return $domain->getSite();
        }
        try {
            $defaultSite = $this->siteRepository->findDefault();
            if ($defaultSite === null) {
                throw new NoSiteException('Failed to determine current site because no default site is configured', 1604929674);
            }
        } catch (NeosException $exception) {
            throw new NoSiteException(sprintf('Failed to determine current site because no domain is specified matching host of "%s" and no default site could be found: %s', $hostName, $exception->getMessage()), 1604860219, $exception);
        }
        return $defaultSite;
    }

    /**
     * The site an agent API request works in: the site with the given node name, else the site
     * matching the request host (Neos's default site if no domain matches). Null when neither is
     * given or nothing is found.
     */
    public function findSiteOfRequest(?string $siteNodeName, ?string $hostName): ?Site
    {
        if ($siteNodeName !== null) {
            return $this->siteRepository->findOneByNodeName(strtolower($siteNodeName));
        }
        if ($hostName === null) {
            return null;
        }
        try {
            return $this->getSiteByHostName($hostName);
        } catch (NoSiteException) {
            return null;
        }
    }
}
