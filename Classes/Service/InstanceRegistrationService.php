<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\UuidV4;
use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Exception\SiteAlreadyRegisteredException;
use T3G\Analytics\Exception\SiteNotAttachedException;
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

    /**
     * Settings of the target site that the attached site copies. The site then tracks into
     * the website of the target and reads its analytics with the same credentials.
     */
    private const ATTACHED_SETTINGS = ['websiteId', 'instanceId', 'instanceSecret', 'externalWebsiteId', 'apiKeyId', 'apiKey', 'trackingCode', 'status'];

    public function attach(Site $site, Site $target): void
    {
        $this->runLocked('Attach', $site, fn () => $this->attachWhileLocked($site, $target));
    }

    private function attachWhileLocked(Site $site, Site $target): void
    {
        $siteIdentifier = $site->getIdentifier();
        // Read the disk: another request can have registered or attached the site after this request loaded the site.
        if (($this->siteDataStorage->loadPersisted($site)['websiteId'] ?? '') !== '') {
            $this->logger->warning('Attach: the site is already registered or attached.', ['siteIdentifier' => $siteIdentifier]);
            throw new SiteAlreadyRegisteredException('The site is already registered or attached.', 1796824468);
        }
        $targetData = $this->loadActiveSiteData($target);
        $websiteId = (string)($targetData['websiteId'] ?? '');
        $instanceId = (string)($targetData['instanceId'] ?? '');
        $encryptedSecret = (string)($targetData['instanceSecret'] ?? '');
        if ($websiteId === '' || $instanceId === '' || $encryptedSecret === '') {
            throw new AnalyticsApiException('The selected site has no analytics credentials.', 1796817227);
        }
        // Only a site with own analytics can take other sites; the list stays flat.
        if ((string)($targetData['attachedTo'] ?? '') !== '') {
            throw new AnalyticsApiException('The selected site is itself attached to an active site.', 1796817228);
        }
        // The API whitelists host names: the host of the site and the hosts of its languages.
        if ($site->getBase()->getHost() === '') {
            throw new AnalyticsApiException('The site has no domain in its base.', 1796817229);
        }
        $hosts = SiteAttachment::hosts($site);

        $this->writeGuard->assertDirectoryWritable($site);

        $instanceSecret = $this->decryptSecret($encryptedSecret, $siteIdentifier);
        $addHost = fn (string $host) => $this->apiClient->addWhitelistedDomain($websiteId, $instanceId, $instanceSecret, $host);
        $removeHost = fn (string $host) => $this->apiClient->removeWhitelistedDomain($websiteId, $instanceId, $instanceSecret, $host);

        $added = [];
        try {
            foreach ($hosts as $host) {
                $addHost($host);
                $added[] = $host;
            }
        } catch (AnalyticsApiException $e) {
            $this->logger->error('Attach: API request failed.', ['siteIdentifier' => $siteIdentifier, 'target' => $target->getIdentifier(), 'reason' => $e->reason]);
            $this->rollBack('Attach', $siteIdentifier, $added, $removeHost);
            throw $e;
        }

        $copied = [];
        foreach (self::ATTACHED_SETTINGS as $key) {
            $copied[$key] = $targetData[$key] ?? '';
        }
        try {
            // Detach removes the stored hosts, also when the languages of the site change later.
            $this->writeSettings($site, [...$copied, 'attachedTo' => $target->getIdentifier(), 'attachedHosts' => $hosts], ['websiteId' => $websiteId]);
        } catch (AnalyticsApiException $e) {
            // Without the settings, the site does not track into the website, so the hosts must leave the whitelist again.
            $this->logger->error('Attach: settings could not be written.', ['siteIdentifier' => $siteIdentifier, 'exception' => $e->getMessage()]);
            $this->rollBack('Attach', $siteIdentifier, $hosts, $removeHost);
            throw $e;
        }

        $this->logger->info('Site attached to an active site.', ['siteIdentifier' => $siteIdentifier, 'target' => $target->getIdentifier(), 'websiteId' => $websiteId, 'hosts' => $hosts]);
    }

    public function detach(Site $site): void
    {
        $this->runLocked('Detach', $site, fn () => $this->detachWhileLocked($site));
    }

    public function attachAgain(Site $site, Site $target): void
    {
        $this->runLocked('Attach again', $site, function () use ($site, $target): void {
            // Read the disk: another request can have detached the site or attached it again after this request loaded the site.
            $settings = $this->siteDataStorage->loadPersisted($site);
            if (($settings['attachedTo'] ?? '') !== $target->getIdentifier()
                || ($settings['websiteId'] ?? '') === ($this->loadActiveSiteData($target)['websiteId'] ?? '')) {
                return;
            }
            $this->detachWhileLocked($site);
            $this->attachWhileLocked($site, $target);
        });
    }

    private function detachWhileLocked(Site $site): void
    {
        $siteIdentifier = $site->getIdentifier();
        $settings = $this->siteDataStorage->loadPersisted($site);
        $websiteId = (string)($settings['websiteId'] ?? '');
        $instanceId = (string)($settings['instanceId'] ?? '');
        $encryptedSecret = (string)($settings['instanceSecret'] ?? '');
        if ((string)($settings['attachedTo'] ?? '') === '') {
            $this->logger->warning('Detach: the site is not attached.', ['siteIdentifier' => $siteIdentifier]);
            throw new SiteNotAttachedException('The site is not attached to an active site.', 1796826722);
        }
        if ($websiteId === '' || $instanceId === '' || $encryptedSecret === '') {
            throw new AnalyticsApiException('The attached site has no analytics credentials.', 1796817230);
        }

        $this->writeGuard->assertDirectoryWritable($site);

        // Attach stores the hosts that it added. Without stored hosts, detach removes only the settings.
        $hosts = array_values(array_filter(array_map('strval', (array)($settings['attachedHosts'] ?? [])), static fn (string $host): bool => $host !== ''));

        $instanceSecret = $this->decryptSecret($encryptedSecret, $siteIdentifier);
        $addHost = fn (string $host) => $this->apiClient->addWhitelistedDomain($websiteId, $instanceId, $instanceSecret, $host);
        $removeHost = fn (string $host) => $this->apiClient->removeWhitelistedDomain($websiteId, $instanceId, $instanceSecret, $host);

        $removed = [];
        try {
            foreach ($hosts as $host) {
                try {
                    $removeHost($host);
                } catch (AnalyticsApiException $e) {
                    if ($e->statusCode !== 404) {
                        throw $e;
                    }
                    // Without the website, its whitelist does not exist either.
                    $this->logger->warning('Detach: the website of the active site does not exist. Detach removes only the settings.', ['siteIdentifier' => $siteIdentifier, 'websiteId' => $websiteId]);
                    break;
                }
                $removed[] = $host;
            }
        } catch (AnalyticsApiException $e) {
            $this->logger->error('Detach: API request failed.', ['siteIdentifier' => $siteIdentifier, 'reason' => $e->reason]);
            $this->rollBack('Detach', $siteIdentifier, $removed, $addHost);
            throw $e;
        }

        // The storage cannot remove a value, so detach writes empty values.
        $emptied = array_fill_keys(self::ATTACHED_SETTINGS, '');
        try {
            $this->writeSettings($site, [...$emptied, 'attachedTo' => '', 'attachedHosts' => []], ['attachedTo' => '']);
        } catch (AnalyticsApiException $e) {
            // The site still tracks into the website with the old settings, so the hosts must go back on the whitelist.
            $this->logger->error('Detach: settings could not be written.', ['siteIdentifier' => $siteIdentifier, 'exception' => $e->getMessage()]);
            $this->rollBack('Detach', $siteIdentifier, $removed, $addHost);
            throw $e;
        }

        $this->logger->info('Site detached from the active site.', ['siteIdentifier' => $siteIdentifier, 'websiteId' => $websiteId, 'hosts' => $hosts]);
    }

    /**
     * @param callable(): void $callback
     * @throws AnalyticsApiException when the lock is not available
     * @throws SiteProvisioningLockedException when another request changes the site
     */
    private function runLocked(string $action, Site $site, callable $callback): void
    {
        $siteIdentifier = $site->getIdentifier();
        try {
            $this->provisioningLock->run($siteIdentifier, $callback);
        } catch (SiteProvisioningLockedException $e) {
            $this->logger->warning($action . ': another request changes the site.', ['siteIdentifier' => $siteIdentifier]);
            throw $e;
        } catch (LockingException $e) {
            $this->logger->error($action . ': the lock is not available.', ['siteIdentifier' => $siteIdentifier, 'exception' => $e]);
            throw new AnalyticsApiException('Cannot lock the site. Check the locking configuration and the file system permissions of var/lock. See the TYPO3 log for details.', 1796824469, $e);
        }
    }

    /**
     * The values of the active site can still be in the site settings, for example after an
     * administrator set siteDataPath or before the upgrade wizard ran. A write moves them into
     * the storage that loadPersisted() reads.
     *
     * @return array<string, mixed>
     * @throws AnalyticsApiException
     */
    private function loadActiveSiteData(Site $activeSite): array
    {
        $data = $this->siteDataStorage->loadPersisted($activeSite);
        if (($data['websiteId'] ?? '') === '' && $this->siteDataStorage->getString($activeSite, 'websiteId') !== '') {
            $this->writeSettings($activeSite, [], []);
            $data = $this->siteDataStorage->loadPersisted($activeSite);
        }
        return $data;
    }

    /**
     * @throws AnalyticsApiException
     */
    private function decryptSecret(#[\SensitiveParameter] string $encryptedSecret, string $siteIdentifier): string
    {
        try {
            return $this->cipherService->decrypt($encryptedSecret);
        } catch (\Throwable $e) {
            $this->logger->error('Cannot decrypt the instance secret.', ['siteIdentifier' => $siteIdentifier, 'exception' => $e]);
            throw new AnalyticsApiException('Cannot decrypt the instance secret. Check the encryption key of the TYPO3 installation.', 1796817231, $e);
        }
    }

    /**
     * Writes the site data and reads it back from the file.
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $expected
     * @throws AnalyticsApiException
     */
    private function writeSettings(Site $site, array $values, array $expected): void
    {
        try {
            $this->siteDataStorage->write($site, $values);
        } catch (SiteConfigurationWriteException) {
            throw new AnalyticsApiException('Cannot write the site data to ' . $this->siteDataStorage->getLocation($site) . '. Check the file system permissions.', 1796817232);
        }
        $this->writeGuard->assertSettingsPersisted($site, $expected);
    }

    /**
     * Undoes the whitelist changes for the given hosts. The method only logs a failed rollback, so
     * the caller can report the original error.
     *
     * @param list<string> $hosts
     * @param callable(string): mixed $undo
     */
    private function rollBack(string $action, string $siteIdentifier, array $hosts, callable $undo): void
    {
        foreach ($hosts as $host) {
            try {
                $undo($host);
                $this->logger->info($action . ': whitelist change rolled back.', ['siteIdentifier' => $siteIdentifier, 'host' => $host]);
            } catch (\Throwable $e) {
                $this->logger->error($action . ': rollback of the whitelist change failed. Correct the whitelisted domains manually.', ['siteIdentifier' => $siteIdentifier, 'host' => $host, 'exception' => $e->getMessage()]);
            }
        }
    }
}
