<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Service;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use T3G\Analytics\Service\CipherService;
use T3G\Analytics\Service\PagePerformanceDataProvider;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use T3G\Analytics\Tests\Fixtures\SiteDataSettings;
use T3G\Analytics\Tests\Functional\Bootstrap\FunctionalTestCase;
use TYPO3\CMS\Core\Cache\Backend\NullBackend;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;

final class PagePerformanceDataProviderTest extends FunctionalTestCase
{
    private const EDITOR = 1;

    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'encryptionKey' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2',
            'caching' => [
                'cacheConfigurations' => [
                    'core' => ['backend' => NullBackend::class],
                    'tx_analytics_pages' => ['backend' => NullBackend::class],
                ],
            ],
        ],
    ];

    private MockHandler $mockHandler;
    /** @var array<int, array<string, mixed>> */
    private array $httpHistory = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockHandler = new MockHandler();
        $this->httpHistory = [];
        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->httpHistory));
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $stack;

        $this->importCSVDataSet(__DIR__ . '/Fixtures/analytics_site_provider.csv');
        $this->setUpBackendUser(self::EDITOR);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->create('default');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']);
        parent::tearDown();
    }

    #[Test]
    public function getMetricsRequestsThePageDataForAValidExternalWebsiteId(): void
    {
        $this->mockHandler->append(
            new Response(200, [], '{"payload":[]}'),
            new Response(200, [], '{"payload":[]}'),
        );

        $this->getMetrics(AnalyticsIds::EXTERNAL_WEBSITE_ID);

        self::assertNotCount(0, $this->httpHistory);
        self::assertStringContainsString('/' . AnalyticsIds::EXTERNAL_WEBSITE_ID . '/', (string)$this->httpHistory[0]['request']->getUri());
    }

    public static function invalidExternalWebsiteIdDataProvider(): \Generator
    {
        yield 'path segment' => ['..'];
        yield 'path with query' => ['../x?y'];
        yield 'no UUID' => ['not-a-uuid'];
    }

    #[Test]
    #[DataProvider('invalidExternalWebsiteIdDataProvider')]
    public function getMetricsSendsNoRequestForAStoredExternalWebsiteIdThatIsNoUuid(string $externalWebsiteId): void
    {
        $this->mockHandler->append(new Response(200, [], '{"payload":[]}'));

        $this->getMetrics($externalWebsiteId);

        self::assertCount(0, $this->httpHistory);
    }

    private function getMetrics(string $externalWebsiteId): void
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
            'apiKey' => (new CipherService())->encrypt('test-api-key'),
        ]));
        $site = $this->get(SiteFinder::class)->getSiteByIdentifier('main');

        $this->get(PagePerformanceDataProvider::class)->getMetrics(1, $site, null, 7);
    }
}
