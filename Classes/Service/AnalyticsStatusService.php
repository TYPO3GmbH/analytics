<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use T3G\Analytics\Cache\TrackingCodePageCacheInterface;
use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Exception\SiteProvisioningLockedException;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Configuration\Exception\SiteConfigurationWriteException;
use TYPO3\CMS\Core\Locking\Exception as LockingException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

readonly class AnalyticsStatusService implements AnalyticsStatusServiceInterface
{
    private const CREDIT_WARNING_REMAINING_RATIO = 0.25;
    public const STATUS_CACHE_LIFETIME = 86400;

    public function __construct(
        private FrontendInterface $cache,
        private AnalyticsApiClientInterface $apiClient,
        private CipherServiceInterface $cipherService,
        private LoggerInterface $logger,
        private SiteDataStorageInterface $siteDataStorage,
        private SiteSettingsWriteVerifierInterface $writeGuard,
        private SiteFinder $siteFinder,
        private InstanceRegistrationServiceInterface $instanceRegistrationService,
        private SiteProvisioningLock $provisioningLock,
        private TrackingCodePageCacheInterface $trackingCodePageCache,
    ) {
    }

    /**
     * Returns the cached status for the given site, fetching from the API if
     * the cache is empty or $forceRefresh is true.
     *
     * Returns null when the site is not fully registered or the API call fails.
     *
     * @return array<string, mixed>|null
     */
    public function getStatus(Site $site, bool $forceRefresh = false): ?array
    {
        $cacheKey = $this->cacheKey($site);

        if (!$forceRefresh && $this->cache->has($cacheKey)) {
            /** @var array<string, mixed> $cached */
            $cached = $this->cache->get($cacheKey);
            return $cached;
        }

        $status = $this->fetchFromApi($site);
        $prepared = $this->prepareStatus($status);

        if ($prepared !== null) {
            $this->cache->set($cacheKey, $prepared, [], self::STATUS_CACHE_LIFETIME);
        }

        return $prepared;
    }

    public function clearCache(Site $site): void
    {
        $this->cache->remove($this->cacheKey($site));
    }

    /**
     * Persists trackingCode and status from a status API response to the site data.
     * Must be called explicitly after a successful status fetch — not on every read.
     *
     * The attached sites of an active site get the same values, because they track with its tracking code.
     * An attached site with a different website than the active site keeps its values. See attachAgainWithOtherWebsite().
     *
     * @param array<string, mixed> $data
     */
    public function syncSiteSettingsFromStatus(Site $site, array $data): void
    {
        $this->writeSettingsFromStatus($site, $data);
        $websiteId = $this->siteDataStorage->getString($site, 'websiteId');
        foreach ($this->findAttachedSites($site) as $attachedSite) {
            if ($this->siteDataStorage->getString($attachedSite, 'websiteId') !== $websiteId) {
                $this->logger->warning(
                    'syncSiteSettingsFromStatus: the attached site has a different website than the active site. The status refresh of the active site attaches the site again.',
                    ['siteIdentifier' => $attachedSite->getIdentifier(), 'activeSiteIdentifier' => $site->getIdentifier()]
                );
                continue;
            }
            $this->writeSettingsToAttachedSite($attachedSite, $site, $websiteId, $data);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeSettingsToAttachedSite(Site $attachedSite, Site $activeSite, string $websiteId, array $data): void
    {
        $context = ['siteIdentifier' => $attachedSite->getIdentifier(), 'activeSiteIdentifier' => $activeSite->getIdentifier()];
        try {
            $this->provisioningLock->run($attachedSite->getIdentifier(), function () use ($attachedSite, $activeSite, $websiteId, $data): void {
                // Read the disk: another request can have detached the site after this request loaded the site.
                $settings = $this->siteDataStorage->loadPersisted($attachedSite);
                if (($settings['attachedTo'] ?? '') === $activeSite->getIdentifier() && ($settings['websiteId'] ?? '') === $websiteId) {
                    $this->writeSettingsFromStatus($attachedSite, $data);
                }
            });
        } catch (SiteProvisioningLockedException) {
            $this->logger->info('syncSiteSettingsFromStatus: skipped an attached site, another request changes it. The next status refresh of the active site tries again.', $context);
        } catch (LockingException $e) {
            $this->logger->error('syncSiteSettingsFromStatus: the lock is not available. Check the locking configuration and the file system permissions of var/lock.', [...$context, 'exception' => $e]);
        }
    }

    /**
     * Moves each attached site with a different website than the active site to the website of the active site.
     * Only the status refresh calls this method, because it changes the whitelisted domains.
     *
     * @return list<string> the identifiers of the sites that the method could not attach again
     */
    public function attachAgainWithOtherWebsite(Site $activeSite): array
    {
        $websiteId = $this->siteDataStorage->getString($activeSite, 'websiteId');
        $failed = [];
        foreach ($this->findAttachedSites($activeSite) as $attachedSite) {
            if ($this->siteDataStorage->getString($attachedSite, 'websiteId') === $websiteId) {
                continue;
            }
            try {
                $this->instanceRegistrationService->attachAgain($attachedSite, $activeSite);
            } catch (AnalyticsApiException|SiteProvisioningLockedException $e) {
                $this->logger->error(
                    'attachAgainWithOtherWebsite: the attached site has a different website than the active site. The move to the website of the active site failed.',
                    ['siteIdentifier' => $attachedSite->getIdentifier(), 'activeSiteIdentifier' => $activeSite->getIdentifier(), 'reason' => $e->getMessage()]
                );
                $failed[] = $attachedSite->getIdentifier();
            }
        }
        return $failed;
    }

    /**
     * Synchronizes the whitelisted hosts of the active site and of its attached sites with the same website.
     * Only the status refresh and the command call this method, because it changes the whitelisted domains.
     *
     * @return list<string> the identifiers of the sites whose whitelisted hosts the method could not synchronize
     */
    public function syncWhitelistedHosts(Site $activeSite, bool $removeObsoleteHosts = true): array
    {
        // Read the disk: the registration does not change the loaded site. Values of version 1.1 and earlier are only in the loaded site.
        $websiteId = (string)($this->siteDataStorage->loadPersisted($activeSite)['websiteId'] ?? '') ?: $this->siteDataStorage->getString($activeSite, 'websiteId');
        if ($websiteId === '') {
            return [];
        }
        $sites = [$activeSite, ...array_filter(
            $this->findAttachedSites($activeSite),
            // Read the disk: the move of an attached site to the website of the active site does not change the loaded site.
            fn (Site $site): bool => ($this->siteDataStorage->loadPersisted($site)['websiteId'] ?? '') === $websiteId
        )];
        $hostsPerSite = [];
        foreach ($sites as $site) {
            $hostsPerSite[$site->getIdentifier()] = SiteAttachment::whitelistHosts(
                $site,
                SiteAttachment::primaryHost($site, $this->siteDataStorage->getString($site, 'primaryHost'), $site !== $activeSite)
            );
        }
        $failed = [];
        foreach ($sites as $site) {
            $hostsOfOtherSites = array_merge([], ...array_values(array_diff_key($hostsPerSite, [$site->getIdentifier() => true])));
            try {
                $this->instanceRegistrationService->syncWhitelistedHosts($site, array_values(array_unique($hostsOfOtherSites)), $removeObsoleteHosts);
            } catch (SiteProvisioningLockedException) {
                $this->logger->info('syncWhitelistedHosts: skipped a site, another request changes it. The next status refresh tries again.', ['siteIdentifier' => $site->getIdentifier()]);
            } catch (AnalyticsApiException $e) {
                $this->logger->error(
                    'syncWhitelistedHosts: the whitelisted hosts of the site could not be synchronized.',
                    ['siteIdentifier' => $site->getIdentifier(), 'activeSiteIdentifier' => $activeSite->getIdentifier(), 'reason' => $e->getMessage()]
                );
                $failed[] = $site->getIdentifier();
            }
        }
        return $failed;
    }

    /**
     * @return list<Site>
     */
    private function findAttachedSites(Site $activeSite): array
    {
        if ($this->siteDataStorage->getString($activeSite, 'attachedTo') !== '') {
            return [];
        }
        return array_values(array_filter(
            $this->siteFinder->getAllSites(),
            fn (Site $site): bool => $this->siteDataStorage->getString($site, 'attachedTo') === $activeSite->getIdentifier()
        ));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeSettingsFromStatus(Site $site, array $data): void
    {
        $trackingCode = (string)($data['maxPrivacyModeTrackingCode'] ?? '');
        $newStatus = (string)($data['status'] ?? '');
        $newExternalWebsiteId = (string)($data['externalWebsiteId'] ?? '');
        $existingTrackingCode = $this->siteDataStorage->getString($site, 'trackingCode');
        $existingStatus = $this->siteDataStorage->getString($site, 'status');
        $existingExternalWebsiteId = $this->siteDataStorage->getString($site, 'externalWebsiteId');

        $update = [];
        if ($trackingCode !== '' && $trackingCode !== $existingTrackingCode) {
            // @todo probably a custom HTML sanitizer instance shall be used here
            $update['trackingCode'] = $trackingCode;
        }
        if ($newStatus !== '' && $newStatus !== $existingStatus) {
            $update['status'] = $newStatus;
        }
        if ($newExternalWebsiteId !== '' && !Uuid::isValid($newExternalWebsiteId)) {
            $this->logger->warning('syncSiteSettingsFromStatus: ignored invalid externalWebsiteId.', [
                'siteIdentifier' => $site->getIdentifier(),
                'externalWebsiteId' => $newExternalWebsiteId,
            ]);
        } elseif ($newExternalWebsiteId !== '' && $newExternalWebsiteId !== $existingExternalWebsiteId) {
            $update['externalWebsiteId'] = $newExternalWebsiteId;
        }

        if ($update === []) {
            return;
        }

        try {
            $this->siteDataStorage->write($site, $update);
        } catch (SiteConfigurationWriteException $e) {
            $this->logger->warning(
                'syncSiteSettingsFromStatus: writeSettings threw. Check file system permissions.',
                ['siteIdentifier' => $site->getIdentifier(), 'exception' => $e->getMessage()]
            );
            return;
        }

        try {
            $this->writeGuard->assertSettingsPersisted($site, $update);
        } catch (AnalyticsApiException) {
            $this->logger->warning(
                'syncSiteSettingsFromStatus: settings could not be persisted. Check file system permissions.',
                ['siteIdentifier' => $site->getIdentifier()]
            );
            return;
        }

        if (isset($update['trackingCode']) || isset($update['status'])) {
            $this->trackingCodePageCache->flush($site);
        }

        $this->logger->info(
            'Site settings updated from status response.',
            ['siteIdentifier' => $site->getIdentifier(), 'update' => $update]
        );
    }

    /**
     * Fetches a fresh manage plan iframe URL from the API.
     * The returned JWT is short-lived, so this is never cached.
     */
    public function getManagePlanUrl(Site $site): ?string
    {
        $credentials = $this->resolveCredentials($site);
        if ($credentials === null) {
            return null;
        }
        [$websiteId, $instanceId, $instanceSecret] = $credentials;
        try {
            return $this->apiClient->fetchCheckoutUrl($websiteId, $instanceId, $instanceSecret);
        } catch (AnalyticsApiException $e) {
            $this->logger->error('getManagePlanUrl: API request failed.', ['websiteId' => $websiteId, 'reason' => $e->reason]);
            return null;
        }
    }

    /**
     * Fetches a fresh dashboard iframe URL from the API.
     * The returned JWT is short-lived (~300 s), so this is never cached.
     */
    public function getDashboardUrl(Site $site, bool $watcher = false): ?string
    {
        $credentials = $this->resolveCredentials($site);
        if ($credentials === null) {
            return null;
        }
        [$websiteId, $instanceId, $instanceSecret] = $credentials;
        try {
            return $this->apiClient->fetchDashboardUrl($websiteId, $instanceId, $instanceSecret, $watcher);
        } catch (AnalyticsApiException $e) {
            $this->logger->error('getDashboardUrl: API request failed.', ['websiteId' => $websiteId, 'reason' => $e->reason]);
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchFromApi(Site $site): ?array
    {
        $credentials = $this->resolveCredentials($site);
        if ($credentials === null) {
            return null;
        }
        [$websiteId, $instanceId, $instanceSecret] = $credentials;
        try {
            $data = $this->apiClient->fetchStatus($websiteId, $instanceId, $instanceSecret);
            $data['_fetchedAt'] = time();
            return $data;
        } catch (AnalyticsApiException $e) {
            $this->logger->error('fetchFromApi: API request failed.', ['websiteId' => $websiteId, 'reason' => $e->reason]);
            return null;
        }
    }

    /**
     * Reads and decrypts credentials from the site data.
     *
     * @return array{0: string, 1: string, 2: string}|null  [websiteId, instanceId, instanceSecret]
     */
    private function resolveCredentials(Site $site): ?array
    {
        $siteIdentifier = $site->getIdentifier();
        $websiteId = $this->siteDataStorage->getString($site, 'websiteId');
        $instanceId = $this->siteDataStorage->getString($site, 'instanceId');
        $encryptedSecret = $this->siteDataStorage->getString($site, 'instanceSecret');

        if ($websiteId === '' || $instanceId === '' || $encryptedSecret === '') {
            return null;
        }

        try {
            $instanceSecret = $this->cipherService->decrypt($encryptedSecret);
        } catch (\Throwable $e) {
            $this->logger->error('resolveCredentials: failed to decrypt instanceSecret.', ['siteIdentifier' => $siteIdentifier, 'exception' => $e]);
            return null;
        }

        return [$websiteId, $instanceId, $instanceSecret];
    }

    /**
     * @param array<string, mixed>|null $status
     * @return array<string, mixed>|null
     */
    private function prepareStatus(?array $status): ?array
    {
        if (!is_array($status['consumption'] ?? null)) {
            return $status;
        }

        $consumption = $status['consumption'];
        $hasLimit = array_key_exists('stpLimit', $consumption);
        $limit = $hasLimit ? (int)$consumption['stpLimit'] : 0;

        if ($limit === -1) {
            $consumption['limited'] = false;
            $consumption['exhausted'] = false;
            $consumption['stpRemaining'] = PHP_INT_MAX;
            $consumption['warning'] = false;
        } else {
            $remaining = array_key_exists('stpRemaining', $consumption)
                ? (int)$consumption['stpRemaining']
                : max(0, $limit - (int)($consumption['stpConsumed'] ?? 0));
            $exhausted = (bool)($consumption['exhausted'] ?? false);

            $consumption['limited'] = $hasLimit;
            $consumption['stpRemaining'] = $remaining;
            $consumption['exhausted'] = $exhausted;
            $consumption['warning'] = $hasLimit && !$exhausted && $limit > 0
                && ($remaining / $limit) <= self::CREDIT_WARNING_REMAINING_RATIO;
        }

        $status['consumption'] = $consumption;
        return $status;
    }

    private function cacheKey(Site $site): string
    {
        return 'status_' . sha1($site->getIdentifier());
    }
}
