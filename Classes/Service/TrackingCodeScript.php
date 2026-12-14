<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

final readonly class TrackingCodeScript
{
    public function extract(string $trackingCode): ?string
    {
        if (preg_match_all('#<script>(.*?)</script>#s', $trackingCode, $matches) !== 1) {
            return null;
        }
        $script = $matches[1][0];
        return trim($script) !== '' ? $script : null;
    }
}
