<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Information\Typo3Version;

require_once __DIR__ . '/../vendor/autoload.php';

// TYPO3 v13 does not have some APIs that the extension uses on TYPO3 v14 and later.
// Thus v13 reports other errors and gets its own baseline.
$baseline = __DIR__ . '/' . ((new Typo3Version())->getMajorVersion() === 13 ? 'phpstan-baseline-v13.neon' : 'phpstan-baseline.neon');

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    echo $baseline;
    return;
}

return [
    'includes' => [
        $baseline,
    ],
];
