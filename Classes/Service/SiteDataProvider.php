<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Doctrine\DBAL\Exception;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

readonly class SiteDataProvider implements SiteDataProviderInterface
{
    public function __construct(
        private SiteFinder $siteFinder,
        private AnalyticsStatusServiceInterface $analyticsStatusService,
        private BackendPageAccessCheckerInterface $pageAccessChecker,
        private ConnectionPool $connectionPool,
        private UriBuilder $uriBuilder,
        private SiteDataStorageInterface $siteDataStorage,
        private TrackingCodeScript $trackingCodeScript,
    ) {
    }

    /**
     * @return list<array{identifier: string, title: string, pageName: string, domain: string, websiteId: string|null, registered: bool, attachedTo: string, attachable: bool, hostsChanged: bool, status: array<string, mixed>|null, panelClass: string, trackingCodeUnusable: bool, dashboardUri: string, managePlanUri: string}>
     * @throws RouteNotFoundException
     * @throws Exception
     */
    public function fetchSites(): array
    {
        $sites = [];
        $hostCounts = $this->countHosts();

        foreach ($this->siteFinder->getAllSites() as $site) {
            if (!$this->pageAccessChecker->userCanAccessPage($site->getRootPageId())) {
                continue;
            }

            $websiteId = $this->siteDataStorage->getString($site, 'websiteId') ?: null;
            $registered = $websiteId !== null;
            $attachedTo = $this->siteDataStorage->getString($site, 'attachedTo');

            $status = $registered ? $this->analyticsStatusService->getStatus($site) : null;

            $sites[] = [
                'identifier' => $site->getIdentifier(),
                'title' => $site->getConfiguration()['websiteTitle'] ?? $site->getIdentifier(),
                'pageName' => $this->getRootPageTitle($site->getRootPageId()),
                'domain' => rtrim($site->getBase()->__toString(), '/'),
                'websiteId' => $websiteId,
                'registered' => $registered,
                'attachedTo' => $attachedTo,
                'attachable' => self::hasOwnHost($site, $hostCounts),
                'hostsChanged' => $registered && $this->hostsChanged($site, $attachedTo !== ''),
                'status' => $status,
                'panelClass' => $this->resolvePanelClass($status),
                'trackingCodeUnusable' => $this->isTrackingCodeUnusable($site),
                'dashboardUri' => $registered ? (string)$this->uriBuilder->buildUriFromRoute(
                    'site_analytics.dashboard',
                    ['siteIdentifier' => $site->getIdentifier()]
                ) : '',
                'managePlanUri' => $registered ? (string)$this->uriBuilder->buildUriFromRoute(
                    'site_analytics.manage_plan',
                    ['siteIdentifier' => $site->getIdentifier()]
                ) : '',
            ];
        }

        return $sites;
    }

    /**
     * @return list<array{identifier: string, label: string}>
     * @throws Exception
     */
    public function registeredSiteOptions(): array
    {
        $sites = [];

        foreach ($this->siteFinder->getAllSites() as $site) {
            if (!$this->pageAccessChecker->userCanAccessPage($site->getRootPageId())) {
                continue;
            }

            $websiteId = $this->siteDataStorage->getString($site, 'websiteId') ?: null;
            // A site attached to an active site has no own analytics, so the list offers only the active site.
            if ($websiteId === null || $this->siteDataStorage->getString($site, 'attachedTo') !== '') {
                continue;
            }

            $sites[] = [
                'identifier' => $site->getIdentifier(),
                'label' => $this->siteLabel(
                    $this->getRootPageTitle($site->getRootPageId()),
                    $site->getIdentifier()
                ),
            ];
        }

        return $sites;
    }

    public function isAttachable(Site $site): bool
    {
        return self::hasOwnHost($site, $this->countHosts());
    }

    /**
     * @param array<string, int> $hostCounts
     */
    private static function hasOwnHost(Site $site, array $hostCounts): bool
    {
        if ($site->getBase()->getHost() === '' || !in_array($site->getBase()->getPath(), ['', '/'], true)) {
            return false;
        }
        foreach (SiteAttachment::hosts($site) as $host) {
            if (($hostCounts[$host] ?? 0) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Counts the sites per host. The hosts of a site include the hosts of its languages. The count
     * includes all sites, also the sites that the user cannot access.
     *
     * @return array<string, int>
     */
    private function countHosts(): array
    {
        $counts = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            foreach (SiteAttachment::hosts($site) as $host) {
                $counts[$host] = ($counts[$host] ?? 0) + 1;
            }
        }
        return $counts;
    }

    /**
     * Compares the hosts of the site with the hosts at the last change of the whitelisted domains.
     * The status refresh brings the whitelist in line.
     */
    private function hostsChanged(Site $site, bool $attached): bool
    {
        $synced = array_map('strval', (array)($this->siteDataStorage->get($site, 'syncedHosts') ?? []));
        $primaryHost = SiteAttachment::primaryHost($site, $this->siteDataStorage->getString($site, 'primaryHost'), $attached);
        $hosts = SiteAttachment::whitelistHosts($site, $primaryHost);
        sort($synced);
        sort($hosts);
        return $synced !== $hosts;
    }

    /**
     * @throws Exception
     */
    public function getRootPageTitle(int $pageUid): string
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $row = $queryBuilder
            ->select('title')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq(
                    'uid',
                    $queryBuilder->createNamedParameter($pageUid, Connection::PARAM_INT)
                )
            )
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? (string)$row['title'] : '';
    }

    public function siteLabel(string $pageName, string $siteIdentifier): string
    {
        $pageName = trim($pageName);
        if ($pageName === '') {
            return $siteIdentifier;
        }

        return $pageName . ' (' . $siteIdentifier . ')';
    }

    private function isTrackingCodeUnusable(Site $site): bool
    {
        $trackingCode = $this->siteDataStorage->getString($site, 'trackingCode');
        return $trackingCode !== ''
            && $this->siteDataStorage->getString($site, 'status') === 'active'
            && $this->trackingCodeScript->extract($trackingCode) === null;
    }

    /** @param array<string, mixed>|null $status */
    public function resolvePanelClass(?array $status): string
    {
        if (!is_array($status['consumption'] ?? null)) {
            return 'panel-default';
        }

        $consumption = $status['consumption'];
        if (($consumption['limited'] ?? false) && ($consumption['exhausted'] ?? false)) {
            return 'panel-danger';
        }

        if ($consumption['warning'] ?? false) {
            return 'panel-warning';
        }

        return 'panel-default';
    }
}
