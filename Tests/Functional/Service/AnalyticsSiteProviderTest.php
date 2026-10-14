<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use T3G\Analytics\Service\AnalyticsSiteProviderInterface;
use T3G\Analytics\Service\CipherService;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use T3G\Analytics\Tests\Fixtures\SiteDataSettings;
use T3G\Analytics\Tests\Functional\Bootstrap\FunctionalTestCase;
use TYPO3\CMS\Core\Cache\Backend\NullBackend;
use TYPO3\CMS\Core\Configuration\SiteWriter;

/**
 * Resolves the analytics sites from real site configurations. The backend user from
 * Fixtures/analytics_site_provider.csv has the root pages of both sites as DB mounts.
 */
final class AnalyticsSiteProviderTest extends FunctionalTestCase
{
    private const EDITOR = 1;
    private const API_KEY = 'test-api-key';

    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'encryptionKey' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2',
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

        $this->importCSVDataSet(__DIR__ . '/Fixtures/analytics_site_provider.csv');
        $this->setUpBackendUser(self::EDITOR);
    }

    #[Test]
    public function resolveAnalyticsSiteReturnsTheCredentialsForAValidExternalWebsiteId(): void
    {
        $this->writeSite(AnalyticsIds::EXTERNAL_WEBSITE_ID);

        $result = $this->get(AnalyticsSiteProviderInterface::class)->resolveAnalyticsSite('main');

        self::assertNotNull($result);
        self::assertSame(AnalyticsIds::EXTERNAL_WEBSITE_ID, $result['websiteId']);
        self::assertSame(self::API_KEY, $result['apiKey']);
    }

    public static function invalidExternalWebsiteIdDataProvider(): \Generator
    {
        yield 'path segment' => ['..'];
        yield 'path with query' => ['../x?y'];
        yield 'no UUID' => ['not-a-uuid'];
    }

    #[Test]
    #[DataProvider('invalidExternalWebsiteIdDataProvider')]
    public function resolveAnalyticsSiteIgnoresAStoredExternalWebsiteIdThatIsNoUuid(string $externalWebsiteId): void
    {
        $this->writeSite($externalWebsiteId);

        self::assertNull($this->get(AnalyticsSiteProviderInterface::class)->resolveAnalyticsSite('main'));
    }

    private function writeSite(string $externalWebsiteId): void
    {
        $siteWriter = $this->get(SiteWriter::class);
        $siteWriter->write('main', [
            'rootPageId' => 1,
            'base' => 'https://example.com/',
            'dependencies' => ['t3g/analytics'],
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => true],
            ],
        ]);
        $siteWriter->writeSettings('main', SiteDataSettings::tree([
            'externalWebsiteId' => $externalWebsiteId,
            'apiKey' => (new CipherService())->encrypt(self::API_KEY),
        ]));
    }
}
