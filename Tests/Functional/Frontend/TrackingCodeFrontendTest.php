<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Frontend;

use PHPUnit\Framework\Attributes\Test;
use T3G\Analytics\Tests\Fixtures\TrackingCode;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\SiteWriter;

final class TrackingCodeFrontendTest extends AbstractTrackingCodeFrontendTestCase
{
    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'caching' => [
                'cacheConfigurations' => [
                    'pages' => ['backend' => Typo3DatabaseBackend::class],
                ],
            ],
        ],
    ];

    #[Test]
    public function thePageContainsTheTrackingCodeFromTheSettingsYaml(): void
    {
        $this->writeSettingsYaml(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);

        self::assertPageContainsTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function thePageContainsOnlyTheScriptOfTheTrackingCode(): void
    {
        $this->writeSettingsYaml(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);

        self::assertStringNotContainsString('<!-- Tracking Code for', $this->fetchPage());
    }

    #[Test]
    public function thePageContainsTheTrackingCodeOfVersion11UntilTheUpgradeWizardRan(): void
    {
        $this->get(SiteWriter::class)->writeSettings(self::SITE, ['trackingCode' => TrackingCode::HTML, 'status' => 'active']);
        $this->get(CacheManager::class)->getCache('core')->flush();

        self::assertPageContainsTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function thePageDoesNotContainTheTrackingCodeWhenTheSiteIsNotActive(): void
    {
        $this->writeSettingsYaml(['trackingCode' => TrackingCode::HTML, 'status' => 'cancelled']);

        self::assertPageDoesNotContainTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function thePageDoesNotContainATrackingCodeWithoutAScriptElement(): void
    {
        $this->writeSettingsYaml(['trackingCode' => '<div>' . TrackingCode::LOADER . '</div>', 'status' => 'active']);

        self::assertPageDoesNotContainTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function thePageIgnoresASiteDataFileWhenSiteDataPathIsNotSet(): void
    {
        $this->writeSiteDataFile(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);

        self::assertPageDoesNotContainTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function theStatusSyncAddsTheTrackingCodeToACachedPage(): void
    {
        $this->writeSettingsYaml(['trackingCode' => TrackingCode::HTML, 'status' => 'pending']);
        self::assertPageDoesNotContainTheTrackingCode($this->fetchPage());

        $this->syncStatus('active');

        self::assertPageContainsTheTrackingCode($this->fetchPage());
    }

    #[Test]
    public function theStatusSyncRemovesTheTrackingCodeFromACachedPage(): void
    {
        $this->writeSettingsYaml(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);
        self::assertPageContainsTheTrackingCode($this->fetchPage());

        $this->syncStatus('cancelled');

        self::assertPageDoesNotContainTheTrackingCode($this->fetchPage());
    }
}
