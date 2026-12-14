<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

readonly class DashboardLinkBuilder implements DashboardLinkBuilderInterface
{
    public function __construct(
        private SiteFinder $siteFinder,
        private BackendPageAccessCheckerInterface $pageAccessChecker,
        private UriBuilder $uriBuilder,
        private SiteDataStorageInterface $siteDataStorage,
    ) {
    }

    /**
     * A site attached to an active site has no dashboard of its own. The link opens the main dashboard
     * of the active site, filtered to the host of the attached site. The dashboard accepts only one
     * filter value in the link, so a site with more than one host gets no link.
     */
    public function build(string $siteIdentifier, array $parameters = []): string
    {
        $site = $this->findSite($siteIdentifier);
        if ($site === null) {
            return '';
        }
        $attachedTo = $this->siteDataStorage->getString($site, 'attachedTo');
        if ($attachedTo === '') {
            return $this->buildDashboardUri($site, $parameters);
        }
        $activeSite = $this->findSite($attachedTo);
        $pageUrlFilter = PageUrlFilter::forSite($site);
        if ($activeSite === null || count($pageUrlFilter) !== 1) {
            return '';
        }
        unset($parameters['dashboardPath']);
        return $this->buildDashboardUri($activeSite, [...$parameters, 'pageUrl' => $pageUrlFilter[0], 'pageUrlMatch' => 'contains']);
    }

    /**
     * For a page of a site attached to an active site, the link opens the dashboard of the active
     * site with the page filter. The dashboard shows all data of the active site, so the backend
     * user must have access to the root page of that site.
     */
    public function buildForPage(string $siteIdentifier, string $pageUrl, array $parameters = []): string
    {
        $site = $this->findSite($siteIdentifier);
        if ($site === null) {
            return '';
        }
        $attachedTo = $this->siteDataStorage->getString($site, 'attachedTo');
        $dashboardSite = $attachedTo !== '' ? $this->findSite($attachedTo) : $site;
        if ($dashboardSite === null) {
            return '';
        }
        if ($pageUrl !== '') {
            $parameters['pageUrl'] = $pageUrl;
        }
        return $this->buildDashboardUri($dashboardSite, $parameters);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function buildDashboardUri(Site $site, array $parameters): string
    {
        if (!$this->pageAccessChecker->userCanAccessPage($site->getRootPageId())) {
            return '';
        }
        try {
            return (string)$this->uriBuilder->buildUriFromRoute(
                'site_analytics.dashboard',
                ['siteIdentifier' => $site->getIdentifier(), ...$parameters]
            );
        } catch (RouteNotFoundException) {
            return '';
        }
    }

    private function findSite(string $siteIdentifier): ?Site
    {
        if ($siteIdentifier === '') {
            return null;
        }
        try {
            return $this->siteFinder->getSiteByIdentifier($siteIdentifier);
        } catch (SiteNotFoundException) {
            return null;
        }
    }
}
