<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use TYPO3\CMS\Core\Site\Entity\Site;

final class PageUrlFilter
{
    /**
     * Several sites can track into one website (see SiteAttachment). A query for such a site uses
     * only the bases of the site and its languages. A value starts with "://", so it matches
     * http and https, but no other host that only ends with the same name. The method leaves
     * out a value with a path when the value of its host already covers it.
     *
     * The API compares each value as "contains", and it stores the start page without a slash at
     * the end. So "://example.com" also matches "://example.com.au" when both hosts track into one
     * website. The documentation tells the editors not to attach such sites. A value also matches a
     * page URL that contains it in a query parameter, for example in a return URL.
     *
     * @return list<string>
     */
    public static function forSite(Site $site): array
    {
        $values = [];
        foreach ([$site->getBase(), ...array_map(static fn ($language) => $language->getBase(), $site->getAllLanguages())] as $base) {
            if ($base->getHost() === '') {
                continue;
            }
            $port = $base->getPort();
            $values[] = '://' . strtolower($base->getHost()) . ($port !== null ? ':' . $port : '') . rtrim($base->getPath(), '/');
        }
        $values = array_unique($values);
        sort($values);

        $filter = [];
        foreach ($values as $value) {
            foreach ($filter as $shorter) {
                if (str_starts_with($value, $shorter . '/')) {
                    continue 2;
                }
            }
            $filter[] = $value;
        }
        return $filter;
    }
}
