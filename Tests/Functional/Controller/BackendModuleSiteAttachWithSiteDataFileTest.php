<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\Backend\NullBackend;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Runs the tests of BackendModuleSiteAttachTest with a separate file for the site data.
 */
final class BackendModuleSiteAttachWithSiteDataFileTest extends BackendModuleSiteAttachTest
{
    private const DATA_PATH = 'analytics-data';

    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'encryptionKey' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2',
            'caching' => [
                'cacheConfigurations' => [
                    'core' => ['backend' => NullBackend::class],
                    'pages' => ['backend' => Typo3DatabaseBackend::class],
                ],
            ],
        ],
        'EXTENSIONS' => [
            'analytics' => [
                'siteDataPath' => self::DATA_PATH,
            ],
        ],
    ];

    protected function tearDown(): void
    {
        parent::tearDown();
        // The test instance keeps the files of the project path between the tests.
        GeneralUtility::rmdir(Environment::getProjectPath() . '/' . self::DATA_PATH, true);
    }

    /**
     * The extension writes the separate file atomically, so only a read-only directory stops the write.
     */
    protected function makeSettingsReadOnly(string $siteIdentifier): void
    {
        $this->makeReadOnly(Environment::getProjectPath() . '/' . self::DATA_PATH);
    }

    #[Test]
    public function attachedSiteGetsTheApiKeyOnItsNextStatusRefreshWhenTheFirstWriteFailed(): void
    {
        self::markTestSkipped('All sites share the directory of the separate files, so the write fails for the active site too.');
    }
}
