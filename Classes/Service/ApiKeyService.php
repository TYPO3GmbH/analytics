<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Psr\Log\LoggerInterface;
use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Exception\SiteProvisioningLockedException;
use TYPO3\CMS\Core\Configuration\Exception\SiteConfigurationWriteException;
use TYPO3\CMS\Core\Locking\Exception as LockingException;
use TYPO3\CMS\Core\Site\Entity\Site;

readonly class ApiKeyService implements ApiKeyServiceInterface
{
    public function __construct(
        private AnalyticsApiClientInterface $apiClient,
        private CipherServiceInterface $cipherService,
        private SiteDataStorageInterface $siteDataStorage,
        private SiteSettingsWriteVerifierInterface $writeGuard,
        private LoggerInterface $logger,
        private SiteProvisioningLock $provisioningLock,
    ) {
    }

    /**
     * Creates and stores a TYPO3 Analytics API key for the site when it is active, and
     * no key has been provisioned yet. The apiKey value is only returned once
     * by the API and is stored encrypted in the site data.
     *
     * @param array<string, mixed> $currentStatus the freshly fetched status response
     */
    public function provisionIfNeeded(Site $site, array $currentStatus): void
    {
        $siteIdentifier = $site->getIdentifier();

        if (($currentStatus['status'] ?? '') !== 'active') {
            return;
        }

        $websiteId = $this->siteDataStorage->getString($site, 'websiteId');
        $instanceId = $this->siteDataStorage->getString($site, 'instanceId');
        $encryptedSecret = $this->siteDataStorage->getString($site, 'instanceSecret');
        $apiKeyId = $this->siteDataStorage->getString($site, 'apiKeyId');

        if ($websiteId === '' || $instanceId === '' || $encryptedSecret === '' || $apiKeyId !== '') {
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
    }
}
