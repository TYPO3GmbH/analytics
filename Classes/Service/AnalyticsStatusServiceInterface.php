<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use TYPO3\CMS\Core\Site\Entity\Site;

interface AnalyticsStatusServiceInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function getStatus(Site $site, bool $forceRefresh = false): ?array;

    public function clearCache(Site $site): void;

    /**
     * @param array<string, mixed> $data
     */
    public function syncSiteSettingsFromStatus(Site $site, array $data): void;

    /**
     * @return list<string> the identifiers of the sites that the method could not attach again
     */
    public function attachAgainWithOtherWebsite(Site $activeSite): array;

    /**
     * @param bool $removeObsoleteHosts false to only add hosts, see InstanceRegistrationServiceInterface::syncWhitelistedHosts()
     * @return list<string> the identifiers of the sites whose whitelisted hosts the method could not synchronize
     */
    public function syncWhitelistedHosts(Site $activeSite, bool $removeObsoleteHosts = true): array;

    public function getManagePlanUrl(Site $site): ?string;

    public function getDashboardUrl(Site $site, bool $watcher = false): ?string;
}
