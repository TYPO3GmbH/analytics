<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

/**
 * The hosts of a site on the whitelist of a website, with the credentials to change that whitelist.
 */
final readonly class Attachment
{
    /**
     * @param list<string> $hosts
     */
    public function __construct(
        public string $siteIdentifier,
        public string $websiteId,
        public string $instanceId,
        #[\SensitiveParameter]
        public string $instanceSecret,
        public array $hosts,
    ) {
    }
}
