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
     * @return list<array{identifier: string, title: string, pageName: string, domain: string, websiteId: string|null, registered: bool, status: array<string, mixed>|null, panelClass: string, trackingCodeUnusable: bool, dashboardUri: string, managePlanUri: string}>
     * @throws RouteNotFoundException
     * @throws Exception
     */
    public function fetchSites(): array
    {
        $sites = [];

        foreach ($this->siteFinder->getAllSites() as $site) {
            if (!$this->pageAccessChecker->userCanAccessPage($site->getRootPageId())) {
                continue;
            }

            $websiteId = $this->siteDataStorage->getString($site, 'websiteId') ?: null;
            $registered = $websiteId !== null;

            $status = $registered ? $this->analyticsStatusService->getStatus($site) : null;

            $sites[] = [
                'identifier' => $site->getIdentifier(),
                'title' => $site->getConfiguration()['websiteTitle'] ?? $site->getIdentifier(),
                'pageName' => $this->getRootPageTitle($site->getRootPageId()),
                'domain' => rtrim($site->getBase()->__toString(), '/'),
                'websiteId' => $websiteId,
                'registered' => $registered,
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
            if ($websiteId === null) {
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
