<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Frontend;

use PHPUnit\Framework\Attributes\Test;
use T3G\Analytics\Tests\Fixtures\TrackingCode;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;

final class TrackingCodeFrontendWithSiteDataFileTest extends AbstractTrackingCodeFrontendTestCase
{
    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'caching' => [
                'cacheConfigurations' => [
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

    #[Test]
    public function thePageContainsTheTrackingCodeFromTheFile(): void
    {
        $this->writeSiteDataFile(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);

        self::assertPageContainsTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function thePageContainsTheTrackingCodeFromTheSettingsYamlUntilTheFileExists(): void
    {
        $this->writeSettingsYaml(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);

        self::assertPageContainsTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function theValuesInTheSettingsYamlDoNotOverrideTheFile(): void
    {
        $this->writeSettingsYaml(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);
        $this->writeSiteDataFile(['trackingCode' => TrackingCode::HTML, 'status' => 'cancelled']);

        self::assertPageDoesNotContainTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function theStatusSyncAddsTheTrackingCodeToACachedPage(): void
    {
        $this->writeSiteDataFile(['trackingCode' => TrackingCode::HTML, 'status' => 'pending']);
        self::assertPageDoesNotContainTheTrackingCode($this->fetchPage());

        $this->syncStatus('active');

        self::assertPageContainsTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function theStatusSyncRemovesTheTrackingCodeFromACachedPage(): void
    {
        $this->writeSiteDataFile(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);
        self::assertPageContainsTheTrackingCode($this->fetchPage());

        $this->syncStatus('cancelled');

        self::assertPageDoesNotContainTheTrackingCode($this->fetchPage());
    }
}
