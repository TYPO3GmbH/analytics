<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use T3G\Analytics\Service\AnalyticsStatusServiceInterface;
use T3G\Analytics\Service\SiteDataStorageInterface;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use T3G\Analytics\Tests\Fixtures\SiteDataSettings;
use T3G\Analytics\Tests\Functional\Bootstrap\FunctionalTestCase;
use TYPO3\CMS\Core\Cache\Backend\NullBackend;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * The status sync writes the externalWebsiteId from the API into the site data. Uses a real site
 * and the real site data storage.
 */
final class AnalyticsStatusServiceExternalWebsiteIdTest extends FunctionalTestCase
{
    private const SITE = 'main';

    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            // The tests write other site settings into the same site.
            'caching' => [
                'cacheConfigurations' => [
                    'core' => ['backend' => NullBackend::class],
                ],
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $siteWriter = $this->get(SiteWriter::class);
        $siteWriter->write(self::SITE, [
            'rootPageId' => 1,
            'base' => 'https://example.com/',
            'dependencies' => ['t3g/analytics'],
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => true],
            ],
        ]);
        $siteWriter->writeSettings(self::SITE, SiteDataSettings::tree(['websiteId' => AnalyticsIds::WEBSITE_ID]));
    }

    #[Test]
    public function syncSiteSettingsFromStatusStoresAnExternalWebsiteIdThatIsAUuid(): void
    {
        $this->get(AnalyticsStatusServiceInterface::class)->syncSiteSettingsFromStatus($this->site(), ['externalWebsiteId' => AnalyticsIds::EXTERNAL_WEBSITE_ID]);

        self::assertSame(AnalyticsIds::EXTERNAL_WEBSITE_ID, $this->get(SiteDataStorageInterface::class)->loadPersisted($this->site())['externalWebsiteId']);
    }

    public static function invalidExternalWebsiteIdDataProvider(): \Generator
    {
        yield 'path segment' => ['..'];
        yield 'path with query' => ['../x?y'];
        yield 'no UUID' => ['not-a-uuid'];
    }

    #[Test]
    #[DataProvider('invalidExternalWebsiteIdDataProvider')]
    public function syncSiteSettingsFromStatusIgnoresAnExternalWebsiteIdThatIsNoUuid(string $externalWebsiteId): void
    {
        $this->get(AnalyticsStatusServiceInterface::class)->syncSiteSettingsFromStatus($this->site(), ['externalWebsiteId' => $externalWebsiteId]);

        self::assertSame('', $this->get(SiteDataStorageInterface::class)->loadPersisted($this->site())['externalWebsiteId'] ?? '');
    }

    private function site(): Site
    {
        $this->get(SiteFinder::class)->getAllSites(false);
        return $this->get(SiteFinder::class)->getSiteByIdentifier(self::SITE);
    }
}
