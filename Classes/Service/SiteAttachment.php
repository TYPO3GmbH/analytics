<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

/**
 * A site attached to an active site tracks into the website of that site. It has the credentials
 * of the active site, but no own analytics, so the site lists offer only the active site.
 * The site data value "attachedTo" contains the identifier of the active site.
 */
final class SiteAttachment
{
    /**
     * Returns the hosts of the base of the site and of the bases of all its languages, in lower case.
     *
     * @return list<string>
     */
    public static function hosts(Site $site): array
    {
        $hosts = [];
        foreach ([$site->getBase(), ...array_map(static fn (SiteLanguage $language) => $language->getBase(), $site->getAllLanguages())] as $base) {
            $host = strtolower($base->getHost());
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }
        return array_keys($hosts);
    }

    /**
     * Returns the hosts of the site that belong on the whitelist of its website, in the form that
     * the API compares: ASCII (punycode), lower case, without a trailing dot. The API rejects the
     * primary domain of the website and hosts without a dot or with an IP address, so the list
     * does not contain them.
     *
     * @param string $primaryHost the primary domain of the website; empty for an attached site
     * @return list<string>
     */
    public static function whitelistHosts(Site $site, string $primaryHost): array
    {
        $primaryHost = self::normalizeHost($primaryHost);
        $hosts = [];
        foreach (self::hosts($site) as $host) {
            $host = self::normalizeHost($host);
            if ($host === $primaryHost || !str_contains($host, '.') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
                continue;
            }
            $hosts[$host] = true;
        }
        return array_keys($hosts);
    }

    /**
     * The registration sends the host of the site base as primary domain of the website and stores it.
     * Attach copies it to the attached site. Data from before version 1.2 have no stored host: then an
     * active site uses its current base host, and an attached site uses none.
     */
    public static function primaryHost(Site $site, string $storedPrimaryHost, bool $attached): string
    {
        if ($storedPrimaryHost !== '') {
            return self::normalizeHost($storedPrimaryHost);
        }
        return $attached ? '' : self::normalizeHost($site->getBase()->getHost());
    }

    public static function normalizeHost(string $host): string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host !== '' && preg_match('/[^\x00-\x7F]/', $host) === 1) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $host = $ascii === false ? $host : $ascii;
        }
        return $host;
    }
}
