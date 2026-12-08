<?php

declare(strict_types=1);

use T3G\Analytics\Configuration\ApiConfiguration;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Directive;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Mutation;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\MutationCollection;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\MutationMode;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Scope;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\UriValue;
use TYPO3\CMS\Core\Type\Map;

$dashboardOrigin = new UriValue(ApiConfiguration::DASHBOARD_ORIGIN);
$frameOrigins = [$dashboardOrigin];
$frontendOrigins = [$dashboardOrigin];

$envFrameSrc = getenv('TYPO3_ANALYTICS_ADDITIONAL_FRAME_SRC');
$additionalFrameSrc = ($envFrameSrc !== false && $envFrameSrc !== '')
    ? $envFrameSrc
    : (string)($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['additionalFrameSrc'] ?? '');
foreach (array_filter(array_map('trim', explode(',', $additionalFrameSrc))) as $origin) {
    // Only accept concrete http(s) origins; reject wildcards, scheme-only and CSP keyword values.
    if (preg_match('#^https?://[a-z0-9.-]+(:\d+)?$#', $origin)) {
        $frameOrigins[] = new UriValue($origin);
        // The frontend loads scripts from these hosts on public pages. An attacker in the network can change a script that comes over http://.
        if (str_starts_with($origin, 'https://')) {
            $frontendOrigins[] = new UriValue($origin);
        }
    }
}

return Map::fromEntries(
    [
        Scope::backend(),
        new MutationCollection(
            new Mutation(MutationMode::Extend, Directive::FrameSrc, ...$frameOrigins)
        ),
    ],
    [
        // The tracking script main.js loads its chunks and styles from the dashboard host and sends its data there.
        Scope::frontend(),
        new MutationCollection(
            new Mutation(MutationMode::Extend, Directive::ScriptSrc, ...$frontendOrigins),
            new Mutation(MutationMode::Extend, Directive::StyleSrc, ...$frontendOrigins),
            new Mutation(MutationMode::Extend, Directive::ConnectSrc, ...$frontendOrigins),
        ),
    ],
);
