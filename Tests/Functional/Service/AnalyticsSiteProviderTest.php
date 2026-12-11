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

    /** @var array<string, string> */
    private array $credentials = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/analytics_site_provider.csv');
        $this->setUpBackendUser(self::EDITOR);
        $this->credentials = [
            'externalWebsiteId' => AnalyticsIds::EXTERNAL_WEBSITE_ID,
            'apiKey' => (new CipherService())->encrypt(self::API_KEY),
        ];
    }

    /** siteOptions */

    #[Test]
    public function siteOptionsListsSitesWithCredentials(): void
    {
        $this->writeSite('main', 1, 'https://example.com/', settings: $this->credentials, websiteTitle: 'Main');
        $this->writeSite('unregistered', 2, 'https://unregistered.example.com/');

        self::assertSame(['main' => 'Main (main)'], $this->subject()->siteOptions());
    }

    #[Test]
    public function siteOptionsListsSitesAttachedToAnActiveSite(): void
    {
        $this->writeSite('main', 1, 'https://example.com/', settings: $this->credentials, websiteTitle: 'Main');
        $this->writeSite('second', 2, 'https://second.example.com/', settings: [...$this->credentials, 'attachedTo' => 'main'], websiteTitle: 'Second');

        self::assertSame(['main' => 'Main (main)', 'second' => 'Second (second)'], $this->subject()->siteOptions());
    }

    /** resolveAnalyticsSite */

    #[Test]
    public function resolveAnalyticsSiteReturnsTheCredentialsWithoutPageUrlFilterForASiteWithoutAttachedSites(): void
    {
        $this->writeSite('main', 1, 'https://example.com/', settings: $this->credentials);

        $result = $this->subject()->resolveAnalyticsSite('main');

        self::assertNotNull($result);
        self::assertSame('main', $result['site']->getIdentifier());
        self::assertSame(AnalyticsIds::EXTERNAL_WEBSITE_ID, $result['websiteId']);
        self::assertSame(self::API_KEY, $result['apiKey']);
        self::assertSame([], $result['pageUrlFilter']);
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
        $this->writeSite('main', 1, 'https://example.com/', settings: [...$this->credentials, 'externalWebsiteId' => $externalWebsiteId]);

        self::assertNull($this->subject()->resolveAnalyticsSite('main'));
    }

    #[Test]
    public function resolveAnalyticsSiteLimitsAnActiveSiteWithAttachedSitesToItsOwnHost(): void
    {
        $this->writeSite('main', 1, 'https://example.com/', settings: $this->credentials);
        $this->writeSite('second', 2, 'https://second.example.com/', settings: [...$this->credentials, 'attachedTo' => 'main']);

        self::assertSame(['://example.com'], $this->subject()->resolveAnalyticsSite('main')['pageUrlFilter'] ?? null);
    }

    #[Test]
    public function resolveAnalyticsSiteLimitsAnAttachedSiteToItsOwnHost(): void
    {
        $this->writeSite('main', 1, 'https://example.com/', settings: $this->credentials);
        $this->writeSite('second', 2, 'https://second.example.com/', settings: [...$this->credentials, 'attachedTo' => 'main']);

        $result = $this->subject()->resolveAnalyticsSite('second');

        self::assertNotNull($result);
        self::assertSame(AnalyticsIds::EXTERNAL_WEBSITE_ID, $result['websiteId']);
        self::assertSame(['://second.example.com'], $result['pageUrlFilter']);
    }

    #[Test]
    public function resolveAnalyticsSiteReturnsNoDataForAnAttachedSiteWithoutHost(): void
    {
        $this->writeSite('main', 1, 'https://example.com/', settings: $this->credentials);
        $this->writeSite('second', 2, '/', settings: [...$this->credentials, 'attachedTo' => 'main']);

        self::assertNull($this->subject()->resolveAnalyticsSite('second'));
    }

    #[Test]
    public function resolveAnalyticsSiteReturnsNoDataForAnActiveSiteWithoutHostThatHasAttachedSites(): void
    {
        $this->writeSite('main', 1, '/', settings: $this->credentials);
        $this->writeSite('second', 2, 'https://second.example.com/', settings: [...$this->credentials, 'attachedTo' => 'main']);

        self::assertNull($this->subject()->resolveAnalyticsSite('main'));
    }

    /**
     * @return \Generator<string, array{string, string, list<string>}>
     */
    public static function pageUrlFilterProvider(): \Generator
    {
        yield 'language with a path on the same host' => ['https://example.com/', 'https://example.com/de/', ['://example.com']];
        yield 'language with a relative base' => ['https://example.com/', '/de/', ['://example.com']];
        yield 'language on another host' => ['https://example.com/', 'https://example.ch/', ['://example.ch', '://example.com']];
        yield 'site with a path' => ['https://example.com/shop/', 'https://example.com/shop/de/', ['://example.com/shop']];
        yield 'host with a port' => ['https://example.com/', 'https://example.com:8080/', ['://example.com', '://example.com:8080']];
        yield 'host in upper case' => ['https://Shop.Example.com/', 'https://shop.example.com/de/', ['://shop.example.com']];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('pageUrlFilterProvider')]
    public function resolveAnalyticsSiteBuildsThePageUrlFilterFromAllBases(string $base, string $languageBase, array $expected): void
    {
        $this->writeSite('main', 1, $base, $languageBase, $this->credentials);
        $this->writeSite('second', 2, 'https://second.example.org/', settings: [...$this->credentials, 'attachedTo' => 'main']);

        self::assertSame($expected, $this->subject()->resolveAnalyticsSite('main')['pageUrlFilter'] ?? null);
    }

    /** Helpers */

    private function subject(): AnalyticsSiteProviderInterface
    {
        return $this->get(AnalyticsSiteProviderInterface::class);
    }

    /**
     * @param array<string, string> $settings
     */
    private function writeSite(string $identifier, int $rootPageId, string $base, ?string $secondLanguageBase = null, array $settings = [], string $websiteTitle = ''): void
    {
        $languages = [
            ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => true],
        ];
        if ($secondLanguageBase !== null) {
            $languages[] = ['languageId' => 1, 'title' => 'German', 'locale' => 'de_DE.UTF-8', 'base' => $secondLanguageBase, 'enabled' => true];
        }
        $siteWriter = $this->get(SiteWriter::class);
        $siteWriter->write($identifier, [
            'rootPageId' => $rootPageId,
            'base' => $base,
            'websiteTitle' => $websiteTitle,
            'dependencies' => ['t3g/analytics'],
            'languages' => $languages,
        ]);
        if ($settings !== []) {
            $siteWriter->writeSettings($identifier, SiteDataSettings::tree($settings));
        }
    }
}
