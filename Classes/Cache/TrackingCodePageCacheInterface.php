<?php

declare(strict_types=1);

namespace T3G\Analytics\Cache;

use TYPO3\CMS\Core\Site\Entity\Site;

interface TrackingCodePageCacheInterface
{
    public function getTag(Site $site): string;

    public function flush(Site $site): void;
}
