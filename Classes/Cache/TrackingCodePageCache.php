<?php

declare(strict_types=1);

namespace T3G\Analytics\Cache;

use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * The page cache contains the tracking code. Each page of a site gets the tag
 * of its site, also when the tracking is not active. A change of the tracking
 * code or of the status then removes all pages of the site.
 */
final readonly class TrackingCodePageCache implements TrackingCodePageCacheInterface
{
    public function __construct(
        private CacheManager $cacheManager,
    ) {
    }

    public function getTag(Site $site): string
    {
        return 'tx_analytics_tracking_' . md5($site->getIdentifier());
    }

    public function flush(Site $site): void
    {
        $this->cacheManager->flushCachesInGroupByTag('pages', $this->getTag($site));
    }
}
