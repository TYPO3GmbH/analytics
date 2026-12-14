<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\UuidV4;
use T3G\Analytics\Cache\TrackingCodePageCacheInterface;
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
        private TrackingCodePageCacheInterface $trackingCodePageCache,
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
                // The registration sends the site base: the API keeps its host as primary domain of the website.
                'primaryHost' => SiteAttachment::normalizeHost($site->getBase()->getHost()),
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
    private const ATTACHED_SETTINGS = ['websiteId', 'instanceId', 'instanceSecret', 'externalWebsiteId', 'apiKeyId', 'apiKey', 'trackingCode', 'status', 'primaryHost'];

    public function attach(Site $site, Site $target): void
    {
        $this->runLocked('Attach', $site, function () use ($site, $target): void {
            // Read the disk: another request can have registered or attached the site after this request loaded the site.
            if (($this->siteDataStorage->loadPersisted($site)['websiteId'] ?? '') !== '') {
                $this->logger->warning('Attach: the site is already registered or attached.', ['siteIdentifier' => $site->getIdentifier()]);
                throw new SiteAlreadyRegisteredException('The site is already registered or attached.', 1796824468);
            }
            $this->attachWhileLocked('Attach', $site, $target);
        });
    }

    public function detach(Site $site): void
    {
        $this->runLocked('Detach', $site, fn () => $this->detachWhileLocked($site));
    }

    private function detachWhileLocked(Site $site): void
    {
        $attachment = $this->loadAttachment('Detach', $site);
        $this->writeGuard->assertDirectoryWritable($site);

        $removed = [];
        try {
            foreach ($attachment->hosts as $host) {
                if (!$this->removeHost('Detach', $attachment, $host)) {
                    break;
                }
                $removed[] = $host;
            }
            // The storage cannot remove a value, so detach writes empty values.
            $this->writeSettings($site, [...array_fill_keys(self::ATTACHED_SETTINGS, ''), 'attachedTo' => '', 'whitelistedHosts' => [], 'syncedHosts' => []], ['attachedTo' => '']);
            $this->trackingCodePageCache->flush($site);
        } catch (AnalyticsApiException $e) {
            $this->logger->error('Detach failed.', ['siteIdentifier' => $attachment->siteIdentifier, 'reason' => $e->reason]);
            $this->rollBack('Detach', $attachment, $removed, fn (string $host) => $this->apiClient->addWhitelistedDomain($attachment->websiteId, $attachment->instanceId, $attachment->instanceSecret, $host));
            throw $e;
        }

        $this->logger->info('Site detached from the active site.', ['siteIdentifier' => $attachment->siteIdentifier, 'websiteId' => $attachment->websiteId, 'hosts' => $attachment->hosts]);
    }

    /**
     * The site moves to the new website before it leaves the old one. If the move fails, the site
     * stays attached with the old website, and the next status refresh of the target tries again.
     */
    public function attachAgain(Site $site, Site $target): void
    {
        $this->runLocked('Attach again', $site, function () use ($site, $target): void {
            // Read the disk: another request can have detached the site or attached it again after this request loaded the site.
            $settings = $this->siteDataStorage->loadPersisted($site);
            if (($settings['attachedTo'] ?? '') !== $target->getIdentifier()
                || ($settings['websiteId'] ?? '') === ($this->loadActiveSiteData($target)['websiteId'] ?? '')) {
                return;
            }
            $old = $this->loadAttachment('Attach again', $site);
            // The hosts can already be on the new website, for example after a manual change of the websiteId of the site.
            $this->attachWhileLocked('Attach again', $site, $target, $old->hosts);

            // The site already tracks into the new website, so a failure here does not undo the move.
            foreach ($old->hosts as $host) {
                try {
                    if (!$this->removeHost('Attach again', $old, $host)) {
                        break;
                    }
                } catch (AnalyticsApiException $e) {
                    $this->logger->error('Attach again: the host could not be removed from the whitelist of the old website. Remove it manually.', ['siteIdentifier' => $old->siteIdentifier, 'websiteId' => $old->websiteId, 'host' => $host, 'reason' => $e->reason]);
                }
            }
        });
    }

    /**
     * Whitelists the hosts of the site for the website of the target and copies the credentials of
     * the target to the site. The site stores only the hosts that it added or already owns, so detach
     * does not remove a host that was on the whitelist before.
     *
     * @param list<string> $ownedHosts hosts that the site added at an earlier attach
     * @throws AnalyticsApiException
     */
    private function attachWhileLocked(string $action, Site $site, Site $target, array $ownedHosts = []): void
    {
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

        $this->writeGuard->assertDirectoryWritable($site);

        // The API rejects the primary domain of the website, so the site does not send it.
        $hosts = SiteAttachment::whitelistHosts($site, SiteAttachment::primaryHost($site, (string)($targetData['primaryHost'] ?? ''), true));
        $attachment = new Attachment($site->getIdentifier(), $websiteId, $instanceId, $this->decryptSecret($encryptedSecret, $site->getIdentifier()), $hosts);
        $added = [];
        $stored = [];
        try {
            $whitelisted = array_map(SiteAttachment::normalizeHost(...), $this->apiClient->listWhitelistedDomains($attachment->websiteId, $attachment->instanceId, $attachment->instanceSecret));
            foreach ($attachment->hosts as $host) {
                if (in_array($host, $whitelisted, true)) {
                    if (in_array($host, $ownedHosts, true)) {
                        $stored[] = $host;
                    }
                    continue;
                }
                // Before the request: a lost answer can hide a host that the API added.
                $added[] = $host;
                $stored[] = $host;
                $this->apiClient->addWhitelistedDomain($attachment->websiteId, $attachment->instanceId, $attachment->instanceSecret, $host);
            }
            $copied = [];
            foreach (self::ATTACHED_SETTINGS as $key) {
                $copied[$key] = $targetData[$key] ?? '';
            }
            $this->writeSettings($site, [...$copied, 'attachedTo' => $target->getIdentifier(), 'whitelistedHosts' => $stored, 'syncedHosts' => $hosts], ['websiteId' => $websiteId]);
            $this->trackingCodePageCache->flush($site);
        } catch (AnalyticsApiException $e) {
            $this->logger->error($action . ' failed.', ['siteIdentifier' => $attachment->siteIdentifier, 'target' => $target->getIdentifier(), 'reason' => $e->reason]);
            $this->rollBack($action, $attachment, $added, fn (string $host) => $this->apiClient->removeWhitelistedDomain($attachment->websiteId, $attachment->instanceId, $attachment->instanceSecret, $host));
            throw $e;
        }

        $this->logger->info('Site attached to an active site.', ['siteIdentifier' => $attachment->siteIdentifier, 'target' => $target->getIdentifier(), 'websiteId' => $websiteId, 'hosts' => $stored]);
    }

    /**
     * @throws SiteNotAttachedException
     * @throws AnalyticsApiException
     */
    private function loadAttachment(string $action, Site $site): Attachment
    {
        $siteIdentifier = $site->getIdentifier();
        $settings = $this->siteDataStorage->loadPersisted($site);
        if ((string)($settings['attachedTo'] ?? '') === '') {
            $this->logger->warning($action . ': the site is not attached.', ['siteIdentifier' => $siteIdentifier]);
            throw new SiteNotAttachedException('The site is not attached to an active site.', 1796826722);
        }
        $websiteId = (string)($settings['websiteId'] ?? '');
        $instanceId = (string)($settings['instanceId'] ?? '');
        $encryptedSecret = (string)($settings['instanceSecret'] ?? '');
        if ($websiteId === '' || $instanceId === '' || $encryptedSecret === '') {
            throw new AnalyticsApiException('The attached site has no analytics credentials.', 1796817230);
        }
        // Attach stores the hosts that it added. Without stored hosts, detach removes only the settings.
        return new Attachment($siteIdentifier, $websiteId, $instanceId, $this->decryptSecret($encryptedSecret, $siteIdentifier), self::storedHosts($settings, 'whitelistedHosts'));
    }

    /**
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    private static function storedHosts(array $settings, string $key): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (mixed $host): string => SiteAttachment::normalizeHost((string)$host), (array)($settings[$key] ?? [])), static fn (string $host): bool => $host !== '')));
    }

    public function syncWhitelistedHosts(Site $site, array $hostsOfOtherSites = [], bool $removeObsoleteHosts = true): void
    {
        $this->runLocked('Whitelist sync', $site, fn () => $this->syncWhitelistedHostsWhileLocked($site, $hostsOfOtherSites, $removeObsoleteHosts));
    }

    /**
     * Adds the hosts of the site that are not on the whitelist. Removes the hosts that the
     * extension added and that the site no longer has. A host that was on the whitelist before
     * stays there. A host that another site of the website needs also stays there.
     *
     * @param list<string> $hostsOfOtherSites
     * @throws AnalyticsApiException
     */
    private function syncWhitelistedHostsWhileLocked(Site $site, array $hostsOfOtherSites, bool $removeObsoleteHosts): void
    {
        $siteIdentifier = $site->getIdentifier();
        // Read the disk: another request can have detached the site after this request loaded the site.
        $settings = $this->loadActiveSiteData($site);
        $websiteId = (string)($settings['websiteId'] ?? '');
        if ($websiteId === '') {
            return;
        }
        $instanceId = (string)($settings['instanceId'] ?? '');
        $encryptedSecret = (string)($settings['instanceSecret'] ?? '');
        if ($instanceId === '' || $encryptedSecret === '') {
            throw new AnalyticsApiException('The site has no analytics credentials.', 1796893511);
        }

        $attached = (string)($settings['attachedTo'] ?? '') !== '';
        $hosts = SiteAttachment::whitelistHosts($site, SiteAttachment::primaryHost($site, (string)($settings['primaryHost'] ?? ''), $attached));
        $owned = self::storedHosts($settings, 'whitelistedHosts');
        // The site keeps a host that another site of the website needs. It removes the host when the other site no longer needs it.
        $kept = array_values(array_intersect(array_diff($owned, $hosts), $hostsOfOtherSites));
        $obsolete = array_values(array_diff($owned, $hosts, $kept));
        $synced = $hosts;
        if (!$removeObsoleteHosts && $obsolete !== []) {
            // The hosts stay owned, and the "Domains changed" badge stays until a status refresh removes them.
            $kept = array_values(array_diff($owned, $hosts));
            $obsolete = [];
            $synced = self::storedHosts($settings, 'syncedHosts');
        }
        if ($hosts === [] && $obsolete === []) {
            if (self::storedHosts($settings, 'syncedHosts') !== $synced || $owned !== $kept) {
                $this->writeSettings($site, ['whitelistedHosts' => $kept, 'syncedHosts' => $synced], ['websiteId' => $websiteId, 'whitelistedHosts' => $kept, 'syncedHosts' => $synced]);
            }
            return;
        }
        $attachment = new Attachment($siteIdentifier, $websiteId, $instanceId, $this->decryptSecret($encryptedSecret, $siteIdentifier), $hosts);

        $added = [];
        try {
            $whitelisted = array_map(SiteAttachment::normalizeHost(...), $this->apiClient->listWhitelistedDomains($websiteId, $instanceId, $attachment->instanceSecret));
            $missing = array_values(array_diff($hosts, $whitelisted));
            if ($obsolete !== [] || $missing !== []) {
                $this->writeGuard->assertDirectoryWritable($site);
            }
            foreach ($obsolete as $host) {
                if ($this->apiClient->removeWhitelistedDomain($websiteId, $instanceId, $attachment->instanceSecret, $host) === WhitelistRemoval::WebsiteNotFound) {
                    throw new AnalyticsApiException('The website of the site does not exist.', 1796893512);
                }
            }
            foreach ($missing as $host) {
                // Before the request: a lost answer can hide a host that the API added.
                $added[] = $host;
                $this->apiClient->addWhitelistedDomain($websiteId, $instanceId, $attachment->instanceSecret, $host);
            }
            $stored = array_values(array_unique([...array_intersect($owned, $hosts), ...$kept, ...$added]));
            if ($stored !== $owned || $synced !== self::storedHosts($settings, 'syncedHosts')) {
                $this->writeSettings($site, ['whitelistedHosts' => $stored, 'syncedHosts' => $synced], ['websiteId' => $websiteId, 'whitelistedHosts' => $stored, 'syncedHosts' => $synced]);
            }
        } catch (AnalyticsApiException $e) {
            $this->logger->error('Whitelist sync failed.', ['siteIdentifier' => $siteIdentifier, 'reason' => $e->reason]);
            $this->rollBack('Whitelist sync', $attachment, $added, fn (string $host) => $this->apiClient->removeWhitelistedDomain($websiteId, $instanceId, $attachment->instanceSecret, $host));
            throw $e;
        }

        if ($obsolete !== [] || $added !== []) {
            $this->logger->info('Whitelisted hosts synchronized.', ['siteIdentifier' => $siteIdentifier, 'websiteId' => $websiteId, 'added' => $added, 'removed' => $obsolete]);
        }
    }

    /**
     * @return bool false when the website does not exist; then its whitelist does not exist either
     * @throws AnalyticsApiException
     */
    private function removeHost(string $action, Attachment $attachment, string $host): bool
    {
        if ($this->apiClient->removeWhitelistedDomain($attachment->websiteId, $attachment->instanceId, $attachment->instanceSecret, $host) === WhitelistRemoval::WebsiteNotFound) {
            $this->logger->warning($action . ': the website does not exist. Only the settings change.', ['siteIdentifier' => $attachment->siteIdentifier, 'websiteId' => $attachment->websiteId]);
            return false;
        }
        return true;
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
     * @param array<string, mixed> $expected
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
    private function rollBack(string $action, Attachment $attachment, array $hosts, callable $undo): void
    {
        foreach ($hosts as $host) {
            try {
                $undo($host);
                $this->logger->info($action . ': whitelist change rolled back.', ['siteIdentifier' => $attachment->siteIdentifier, 'host' => $host]);
            } catch (\Throwable $e) {
                $this->logger->error($action . ': rollback of the whitelist change failed. Correct the whitelisted domains manually.', ['siteIdentifier' => $attachment->siteIdentifier, 'host' => $host, 'exception' => $e->getMessage()]);
            }
        }
    }
}
