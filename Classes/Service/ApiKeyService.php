<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Psr\Log\LoggerInterface;
use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Exception\SiteProvisioningLockedException;
use TYPO3\CMS\Core\Configuration\Exception\SiteConfigurationWriteException;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Locking\Exception as LockingException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

readonly class ApiKeyService implements ApiKeyServiceInterface
{
    public function __construct(
        private AnalyticsApiClientInterface $apiClient,
        private CipherServiceInterface $cipherService,
        private SiteDataStorageInterface $siteDataStorage,
        private SiteSettingsWriteVerifierInterface $writeGuard,
        private LoggerInterface $logger,
        private SiteProvisioningLock $provisioningLock,
        private SiteFinder $siteFinder,
    ) {
    }

    /**
     * Creates and stores a TYPO3 Analytics API key for the site when it is active, and
     * no key has been provisioned yet. The apiKey value is only returned once
     * by the API and is stored encrypted in the site data.
     *
     * A site attached to an active site uses the key of the active site and never creates a key.
     * When the active site gets a key, its attached sites get the same key. When this write
     * failed, the next call for the active site or for the attached site copies the key. An
     * attached site with a different key also gets the key of the active site.
     *
     * @param array<string, mixed> $currentStatus the freshly fetched status response
     */
    public function provisionIfNeeded(Site $site, array $currentStatus): void
    {
        $siteIdentifier = $site->getIdentifier();

        if (($currentStatus['status'] ?? '') !== 'active') {
            return;
        }
        if ($this->siteDataStorage->getString($site, 'attachedTo') !== '') {
            $this->copyApiKeyOfActiveSite($site);
            return;
        }

        $websiteId = $this->siteDataStorage->getString($site, 'websiteId');
        $instanceId = $this->siteDataStorage->getString($site, 'instanceId');
        $encryptedSecret = $this->siteDataStorage->getString($site, 'instanceSecret');
        $apiKeyId = $this->siteDataStorage->getString($site, 'apiKeyId');

        if ($apiKeyId !== '') {
            $this->copyToAttachedSites($site);
            return;
        }
        if ($websiteId === '' || $instanceId === '' || $encryptedSecret === '') {
            return;
        }

        try {
            $instanceSecret = $this->cipherService->decrypt($encryptedSecret);
        } catch (\Throwable $e) {
            $this->logger->error('ApiKeyService: Failed to decrypt instanceSecret.', [
                'siteIdentifier' => $siteIdentifier,
                'exception' => $e,
            ]);
            return;
        }

        try {
            $this->provisioningLock->run($siteIdentifier, function () use ($site, $websiteId, $instanceId, $instanceSecret): void {
                // Read the disk: another request can have created a key after this request loaded the site.
                if (($this->siteDataStorage->loadPersisted($site)['apiKeyId'] ?? '') !== '') {
                    return;
                }
                $this->createAndStoreApiKey($site, $websiteId, $instanceId, $instanceSecret);
            });
        } catch (SiteProvisioningLockedException) {
            $this->logger->info('ApiKeyService: skipped, another request creates the API key.', ['siteIdentifier' => $siteIdentifier]);
        } catch (LockingException $e) {
            $this->logger->error('ApiKeyService: the lock is not available. Check the locking configuration and the file system permissions of var/lock.', [
                'siteIdentifier' => $siteIdentifier,
                'exception' => $e,
            ]);
        }
    }

    private function createAndStoreApiKey(Site $site, string $websiteId, string $instanceId, #[\SensitiveParameter] string $instanceSecret): void
    {
        $siteIdentifier = $site->getIdentifier();

        try {
            $result = $this->apiClient->createApiKey($websiteId, $instanceId, $instanceSecret);
        } catch (AnalyticsApiException $e) {
            $this->logger->error('ApiKeyService: API key creation failed.', [
                'siteIdentifier' => $siteIdentifier,
                'reason' => $e->reason,
            ]);
            return;
        }

        if ($result['apiKeyId'] === '' || $result['apiKey'] === '') {
            $this->logger->error('ApiKeyService: API response is missing id or apiKey.', [
                'siteIdentifier' => $siteIdentifier,
            ]);
            return;
        }

        try {
            $encryptedApiKey = $this->cipherService->encrypt($result['apiKey']);
        } catch (\Throwable $e) {
            $this->logger->error('ApiKeyService: Failed to encrypt API key.', [
                'siteIdentifier' => $siteIdentifier,
                'exception' => $e,
            ]);
            return;
        }

        try {
            $this->siteDataStorage->write($site, [
                'apiKeyId' => $result['apiKeyId'],
                'apiKey' => $encryptedApiKey,
            ]);
        } catch (SiteConfigurationWriteException $e) {
            $this->logger->error('ApiKeyService: Failed to write the API key to the site data.', [
                'siteIdentifier' => $siteIdentifier,
                'exception' => $e->getMessage(),
            ]);
            return;
        }

        try {
            $this->writeGuard->assertSettingsPersisted($site, ['apiKeyId' => $result['apiKeyId']]);
        } catch (AnalyticsApiException $e) {
            $this->logger->error('ApiKeyService: API key could not be persisted.', [
                'siteIdentifier' => $siteIdentifier,
                'apiKeyId' => $result['apiKeyId'],
            ]);
            return;
        }

        $this->logger->info('ApiKeyService: API key provisioned.', [
            'siteIdentifier' => $siteIdentifier,
            'apiKeyId' => $result['apiKeyId'],
        ]);

        $this->shareWithAttachedSites($site, ['apiKeyId' => $result['apiKeyId'], 'apiKey' => $encryptedApiKey]);
    }

    /**
     * @param array{apiKeyId: string, apiKey: string} $apiKeySettings
     */
    private function shareWithAttachedSites(Site $activeSite, array $apiKeySettings): void
    {
        foreach ($this->siteFinder->getAllSites() as $attachedSite) {
            if ($this->siteDataStorage->getString($attachedSite, 'attachedTo') === $activeSite->getIdentifier()) {
                $this->writeApiKeyOfActiveSite($attachedSite, $activeSite, $apiKeySettings);
            }
        }
    }

    private function copyToAttachedSites(Site $activeSite): void
    {
        foreach ($this->siteFinder->getAllSites() as $attachedSite) {
            if ($this->siteDataStorage->getString($attachedSite, 'attachedTo') === $activeSite->getIdentifier()) {
                $this->copyApiKeyOfActiveSite($attachedSite);
            }
        }
    }

    private function copyApiKeyOfActiveSite(Site $attachedSite): void
    {
        try {
            $activeSite = $this->siteFinder->getSiteByIdentifier($this->siteDataStorage->getString($attachedSite, 'attachedTo'));
        } catch (SiteNotFoundException) {
            return;
        }
        $activeData = $this->loadActiveSiteData($activeSite);
        $apiKeyId = (string)($activeData['apiKeyId'] ?? '');
        $apiKey = (string)($activeData['apiKey'] ?? '');
        if ($apiKeyId === '' || $apiKey === '' || $apiKeyId === ($this->siteDataStorage->loadPersisted($attachedSite)['apiKeyId'] ?? '')) {
            return;
        }
        $this->writeApiKeyOfActiveSite($attachedSite, $activeSite, ['apiKeyId' => $apiKeyId, 'apiKey' => $apiKey]);
    }

    /**
     * The values of the active site can still be in the site settings, for example after an
     * administrator set siteDataPath or before the upgrade wizard ran. A write moves them into
     * the storage that loadPersisted() reads.
     *
     * @return array<string, mixed>
     */
    private function loadActiveSiteData(Site $activeSite): array
    {
        $data = $this->siteDataStorage->loadPersisted($activeSite);
        if (($data['websiteId'] ?? '') === '' && $this->siteDataStorage->getString($activeSite, 'websiteId') !== '') {
            try {
                $this->siteDataStorage->write($activeSite, []);
            } catch (SiteConfigurationWriteException $e) {
                $this->logger->error('ApiKeyService: Failed to move the site data of the active site.', [
                    'siteIdentifier' => $activeSite->getIdentifier(),
                    'exception' => $e->getMessage(),
                ]);
                return [];
            }
            $data = $this->siteDataStorage->loadPersisted($activeSite);
        }
        return $data;
    }

    /**
     * The method reads the data back to find a failed write.
     *
     * @param array{apiKeyId: string, apiKey: string} $apiKeySettings
     */
    private function writeApiKeyOfActiveSite(Site $attachedSite, Site $activeSite, array $apiKeySettings): void
    {
        $context = ['siteIdentifier' => $attachedSite->getIdentifier(), 'activeSiteIdentifier' => $activeSite->getIdentifier()];
        try {
            $this->provisioningLock->run($attachedSite->getIdentifier(), fn () => $this->writeApiKeyOfActiveSiteWhileLocked($attachedSite, $activeSite, $apiKeySettings));
        } catch (SiteProvisioningLockedException) {
            $this->logger->info('ApiKeyService: skipped an attached site, another request changes it. The next status refresh of the active site tries again.', $context);
        } catch (LockingException $e) {
            $this->logger->error('ApiKeyService: the lock is not available. Check the locking configuration and the file system permissions of var/lock.', [...$context, 'exception' => $e]);
        }
    }

    /**
     * @param array{apiKeyId: string, apiKey: string} $apiKeySettings
     */
    private function writeApiKeyOfActiveSiteWhileLocked(Site $attachedSite, Site $activeSite, array $apiKeySettings): void
    {
        // The status refresh of the active site attaches a site with a different website again.
        if (($this->siteDataStorage->loadPersisted($attachedSite)['websiteId'] ?? '') !== ($this->siteDataStorage->loadPersisted($activeSite)['websiteId'] ?? '')) {
            return;
        }
        try {
            $this->siteDataStorage->write($attachedSite, $apiKeySettings);
            $this->writeGuard->assertSettingsPersisted($attachedSite, ['apiKeyId' => $apiKeySettings['apiKeyId']]);
        } catch (SiteConfigurationWriteException|AnalyticsApiException $e) {
            $this->logger->error('ApiKeyService: Failed to write the API key to an attached site. The next status refresh of the active site tries again.', [
                'siteIdentifier' => $attachedSite->getIdentifier(),
                'activeSiteIdentifier' => $activeSite->getIdentifier(),
                'exception' => $e->getMessage(),
            ]);
            return;
        }
        $this->logger->info('ApiKeyService: API key of the active site written to an attached site.', [
            'siteIdentifier' => $attachedSite->getIdentifier(),
            'activeSiteIdentifier' => $activeSite->getIdentifier(),
        ]);
    }
}
