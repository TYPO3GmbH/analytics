<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use T3G\Analytics\Exception\SiteProvisioningLockedException;
use TYPO3\CMS\Core\Locking\Exception as LockingException;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireException;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;

/**
 * Lets only one request at a time register, attach or detach a site or write its API key.
 * Without the lock, parallel requests can register a site two times, change the whitelisted
 * domains two times or create a second API key.
 *
 * The lock does not wait. When another request holds it, the callback does not run. A lock
 * that is not available, for example because var/lock is read-only, is an error and not a
 * parallel request.
 * SiteDataStorage uses a different lock for each write, so the callback can write the site data.
 */
final readonly class SiteProvisioningLock
{
    private const MODE = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK;

    public function __construct(
        private LockFactory $lockFactory,
    ) {
    }

    /**
     * @template CallbackResult
     * @param callable(): CallbackResult $callback
     * @return CallbackResult
     * @throws SiteProvisioningLockedException when another request holds the lock
     * @throws LockingException when the lock is not available
     */
    public function run(string $siteIdentifier, callable $callback): mixed
    {
        try {
            $locker = $this->lockFactory->createLocker('analytics-site-provisioning-' . $siteIdentifier, self::MODE);
            $acquired = $locker->acquire(self::MODE);
        } catch (LockAcquireWouldBlockException $e) {
            throw new SiteProvisioningLockedException('Another request changes site "' . $siteIdentifier . '".', 1796736947, $e);
        }
        if (!$acquired) {
            // For example, flock() is not available on the file system of var/lock.
            throw new LockAcquireException('Cannot acquire the lock of site "' . $siteIdentifier . '".', 1796736948);
        }

        try {
            return $callback();
        } finally {
            $locker->release();
        }
    }
}
