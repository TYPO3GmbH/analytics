<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\UuidV4;
use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Exception\SiteAlreadyRegisteredException;
use T3G\Analytics\Exception\SiteProvisioningLockedException;
use TYPO3\CMS\Core\Configuration\Exception\SiteConfigurationWriteException;
use TYPO3\CMS\Core\Locking\Exception as LockingException;
use TYPO3\CMS\Core\Site\Entity\Site;

readonly class InstanceRegistrationService implements InstanceRegistrationServiceInterface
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
     * Registers a site instance with the Analytics API and persists the
     * returned credentials to the site data.
     *
     * @throws AnalyticsApiException when the API call fails or the response is incomplete
     * @throws SiteProvisioningLockedException when another request registers the site
     * @throws SiteAlreadyRegisteredException when the site data already contain a websiteId
     */
    public function register(Site $site, string $email): void
    {
        $siteIdentifier = $site->getIdentifier();

        $this->writeGuard->assertDirectoryWritable($site);

        try {
            $websiteId = $this->provisioningLock->run($siteIdentifier, fn (): string => $this->registerWhileLocked($site, $email));
        } catch (SiteProvisioningLockedException $e) {
            $this->logger->warning('Registration: another request registers the site.', ['siteIdentifier' => $siteIdentifier]);
            throw $e;
        } catch (LockingException $e) {
            $this->logger->error('Registration: the lock is not available.', ['siteIdentifier' => $siteIdentifier, 'exception' => $e]);
            throw new AnalyticsApiException('Cannot lock the registration. Check the locking configuration and the file system permissions of var/lock. See the TYPO3 log for details.', 1796807259, $e);
        }

        $this->logger->info('Site successfully registered.', ['siteIdentifier' => $siteIdentifier, 'websiteId' => $websiteId]);
    }

    private function registerWhileLocked(Site $site, string $email): string
    {
        $siteIdentifier = $site->getIdentifier();

        // Read the disk: another request can have registered the site after this request loaded the site.
        // getString() also finds a websiteId of version 1.1 and earlier, as the site list does.
        if (($this->siteDataStorage->loadPersisted($site)['websiteId'] ?? '') !== '' || $this->siteDataStorage->getString($site, 'websiteId') !== '') {
            $this->logger->warning('Registration: the site is already registered.', ['siteIdentifier' => $siteIdentifier]);
            throw new SiteAlreadyRegisteredException('The site is already registered.', 1796736949);
        }

        try {
            $data = $this->apiClient->registerInstance($site, $email);
        } catch (AnalyticsApiException $e) {
            $this->logger->error('Registration: API request failed.', ['siteIdentifier' => $siteIdentifier, 'reason' => $e->reason]);
            throw $e;
        }

        $instanceId = (string)($data['instanceId'] ?? '');
        $websiteId = (string)($data['websiteId'] ?? '');
        $instanceSecret = (string)($data['instanceSecret'] ?? '');

        if ($websiteId === '' || $instanceId === '') {
            // Log only the response shape, never the values — $data may still hold the plaintext instanceSecret.
            $this->logger->error('Registration: API response incomplete.', ['siteIdentifier' => $siteIdentifier, 'receivedKeys' => array_keys($data)]);
            throw new AnalyticsApiException('API response is missing websiteId or instanceId.', 1796738163);
        }

        if (!UuidV4::isValid($websiteId) || !UuidV4::isValid($instanceId)) {
            $this->logger->error('Registration: API response contains an invalid websiteId or instanceId.', [
                'siteIdentifier' => $siteIdentifier,
                'websiteId' => $websiteId,
                'instanceId' => $instanceId,
            ]);
            throw new AnalyticsApiException('API response contains an invalid websiteId or instanceId.', 1796738164);
        }

        $encryptedSecret = $instanceSecret !== '' ? $this->cipherService->encrypt($instanceSecret) : '';

        try {
            $this->siteDataStorage->write($site, [
                'websiteId' => $websiteId,
                'instanceId' => $instanceId,
                'instanceSecret' => $encryptedSecret,
            ]);
        } catch (SiteConfigurationWriteException $e) {
            $this->logger->error('Registration: writeSettings threw.', ['siteIdentifier' => $siteIdentifier, 'location' => $this->siteDataStorage->getLocation($site), 'exception' => $e->getMessage()]);
            throw new AnalyticsApiException('Settings could not be written. Check file system permissions. See the TYPO3 log for details.', 1796738165);
        }

        try {
            $this->writeGuard->assertSettingsPersisted($site, ['websiteId' => $websiteId]);
        } catch (AnalyticsApiException $e) {
            $this->logger->error('Registration: settings could not be persisted.', ['siteIdentifier' => $siteIdentifier]);
            throw $e;
        }

        return $websiteId;
    }
}
