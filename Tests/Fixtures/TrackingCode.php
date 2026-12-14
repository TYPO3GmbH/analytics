<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Fixtures;

use T3G\Analytics\Configuration\ApiConfiguration;

/**
 * The tracking code in the format that the status API sends.
 */
final class TrackingCode
{
    public const LOADER = '(function(v,i,s,a,t){v[t]=v[t]||function(){(v[t].v=v[t].v||[]).push(arguments)};'
        . "var b=i.getElementsByTagName('body')[0];var p=i.createElement('script');p.defer=1;p.async=1;"
        . "p.src=s+'?s='+a;b.appendChild(p)})(window,document,'" . ApiConfiguration::DASHBOARD_ORIGIN
        . "/analytics/main.js','" . AnalyticsIds::EXTERNAL_WEBSITE_ID . "','va')";

    public const HTML = '<!-- Tracking Code for https://example.com --><script>' . self::LOADER
        . '</script><!-- Tracking Code for https://example.com -->';
}
