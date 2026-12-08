<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Unit\Service;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use T3G\Analytics\Configuration\ApiConfiguration;
use T3G\Analytics\Configuration\SiteDataConfiguration;
use T3G\Analytics\Service\AnalyticsDataClient;
use T3G\Analytics\Service\DashboardLinkBuilderInterface;
use T3G\Analytics\Service\ApiExceptionExtractor;
use T3G\Analytics\Service\CipherService;
use T3G\Analytics\Service\MetricFormatter;
use T3G\Analytics\Service\PagePerformanceBarBuilder;
use T3G\Analytics\Service\SiteDataStorage;
use T3G\Analytics\Service\TrendNote;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use T3G\Analytics\Tests\Fixtures\SiteDataSettings;
use T3G\Analytics\View\SparklineRenderer;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Cache\Frontend\NullFrontend;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Site\SiteSettingsFactory;
use TYPO3\CMS\Core\Site\SiteSettingsService;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PagePerformanceBarBuilderTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    private MockHandler $mockHandler;
    private FrontendInterface&MockObject $cache;
    private string $encryptedApiKey;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = str_repeat('a', 96);
        $this->mockHandler = new MockHandler();
        $GLOBALS['TYPO3_CONF_VARS']['HTTP'] = ['verify' => false, 'handler' => HandlerStack::create($this->mockHandler)];
        $this->cache = $this->createMock(FrontendInterface::class);
        $this->encryptedApiKey = (new CipherService())->encrypt('test-api-key');

        $languageService = $this->createMock(LanguageService::class);
        $languageService->method('sL')->willReturnArgument(0);
        $GLOBALS['LANG'] = $languageService;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP'], $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'], $GLOBALS['LANG'], $GLOBALS['BE_USER']);
        parent::tearDown();
    }

    private function buildAnalyticsClient(): AnalyticsDataClient
    {
        $extConf = $this->createMock(ExtensionConfiguration::class);
        $extConf->method('get')->willReturn('');

        return new AnalyticsDataClient(
            new RequestFactory(new GuzzleClientFactory()),
            new ApiExceptionExtractor(),
            new ApiConfiguration($extConf),
            new GuzzleClientFactory(),
        );
    }

    private function buildSubject(SiteFinder $siteFinder): PagePerformanceBarBuilder
    {
        return new PagePerformanceBarBuilder(
            new SparklineRenderer(),
            $siteFinder,
            $this->createMock(DashboardLinkBuilderInterface::class),
            $this->buildAnalyticsClient(),
            new CipherService(),
            $this->createMock(LoggerInterface::class),
            $this->cache,
            new MetricFormatter(),
            new SiteDataStorage(new SiteDataConfiguration($this->createConfiguredStub(ExtensionConfiguration::class, ['get' => ''])), $this->createMock(SiteSettingsService::class), $this->createMock(SiteSettingsFactory::class), new LockFactory(), new NullLogger(), new NullFrontend('runtime')),
        );
    }

    private function buildSite(): Site
    {
        $router = $this->createMock(RouterInterface::class);
        $router->method('generateUri')->willReturn(new Uri('https://example.com/page'));

        $site = $this->createMock(Site::class);
        $site->method('getSettings')->willReturn(new SiteSettings(SiteDataSettings::settings([
            'externalWebsiteId' => AnalyticsIds::EXTERNAL_WEBSITE_ID,
            'apiKey' => $this->encryptedApiKey,
        ]), [], []));
        $site->method('getRouter')->willReturn($router);
        $site->method('getIdentifier')->willReturn('test-site');

        return $site;
    }

    private function callLoadPageData(PagePerformanceBarBuilder $subject, int $pageId = 1, int $days = 7): mixed
    {
        $site = $subject->trySite($pageId);
        return (new \ReflectionMethod($subject, 'loadPageData'))->invoke($subject, $pageId, $site, null, $days);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function callBuildMetrics(PagePerformanceBarBuilder $subject, int $pageId = 1, int $days = 7): array
    {
        $site = $subject->trySite($pageId);
        return (new \ReflectionMethod($subject, 'buildMetrics'))->invoke($subject, $pageId, $site, null, $days);
    }

    private function pageApiResponse(int $visitCount, float $bounceRate = 0.0, float $avgDuration = 0.0): Response
    {
        return new Response(200, [], json_encode(['payload' => [[
            'visitCount' => $visitCount,
            'bounceRate' => $bounceRate,
            'averageVisitDuration' => $avgDuration,
        ]]]));
    }

    private function emptyPageApiResponse(): Response
    {
        return new Response(200, [], '{"payload":[]}');
    }

    private function emptySeriesResponse(): Response
    {
        return new Response(200, [], '{"payload":{"datasets":[{"data":[]}]}}');
    }

    private function siteFinder(): SiteFinder
    {
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByPageId')->willReturn($this->buildSite());
        return $siteFinder;
    }

    /** buildMetrics — null previous period */

    #[Test]
    public function buildMetricsComparesViewsWithZeroWhenPreviousPeriodHasNoVisits(): void
    {
        $this->mockHandler->append(
            $this->pageApiResponse(21, 50.0, 0.0),
            $this->emptyPageApiResponse(),
            $this->emptySeriesResponse(),
            $this->emptySeriesResponse(),
        );
        $this->cache->method('get')->willReturn(false);

        $metrics = $this->callBuildMetrics($this->buildSubject($this->siteFinder()));

        // No row for the previous period means no visits: 0 is a measured value for the views.
        self::assertSame('+21', $metrics[0]['trend']);
        self::assertSame('up', $metrics[0]['trendDirection']);
        self::assertNull($metrics[0]['trendNote']);
    }

    #[Test]
    public function buildMetricsBounceRateTrendIsNullWhenNoPreviousData(): void
    {
        $this->mockHandler->append(
            $this->pageApiResponse(21, 50.0, 0.0),
            $this->emptyPageApiResponse(),
            $this->emptySeriesResponse(),
            $this->emptySeriesResponse(),
        );
        $this->cache->method('get')->willReturn(false);

        $metrics = $this->callBuildMetrics($this->buildSubject($this->siteFinder()));

        // The rates of a period without visits are not measured: a note instead of a trend, not -100%.
        foreach ([1, 2, 3] as $index) {
            self::assertNull($metrics[$index]['trend']);
            self::assertSame(TrendNote::NoPreviousVisits->value, $metrics[$index]['trendNote']);
        }
    }

    #[Test]
    public function buildMetricsShowsNeutralTrendWhenValuesAreUnchanged(): void
    {
        $this->mockHandler->append(
            $this->pageApiResponse(10, 40.0, 60.0),
            $this->pageApiResponse(10, 40.0, 60.0),
            $this->emptySeriesResponse(),
            $this->emptySeriesResponse(),
        );
        $this->cache->method('get')->willReturn(false);

        $metrics = $this->callBuildMetrics($this->buildSubject($this->siteFinder()));

        self::assertSame(['±0', '±0.00%', '±0s', '±0.00%'], array_column($metrics, 'trend'));
        self::assertSame(['neutral', 'neutral', 'neutral', 'neutral'], array_column($metrics, 'trendDirection'));
    }

    #[Test]
    public function buildHtmlRendersTrendNoteWithoutOwnTooltip(): void
    {
        $this->mockHandler->append(
            $this->pageApiResponse(21, 50.0, 30.0),
            $this->emptyPageApiResponse(),
            $this->emptySeriesResponse(),
            $this->emptySeriesResponse(),
        );
        $this->cache->method('get')->willReturn(false);
        $subject = $this->buildSubject($this->siteFinder());

        $html = $subject->buildHtml(1, $subject->trySite(1), null, 7, [], '');

        // Three rates with a note: icon in the value row plus text in the tooltip and in the details panel.
        self::assertSame(3 * 3, substr_count($html, 'tx-analytics-performance-icon-circle-info'));
        self::assertSame(3 * 2, substr_count($html, 'tx-analytics-performance-tooltip-note'));
        self::assertStringNotContainsString('data-tx-analytics-tooltip', $html);
    }

    /** buildMetrics — bounce rate direction (inverted: lower bounce = better) */

    #[Test]
    public function buildMetricsBounceRateTrendDirectionIsUpWhenBounceRateDecreased(): void
    {
        $this->mockHandler->append(
            $this->pageApiResponse(21, 30.0, 0.0),
            $this->pageApiResponse(21, 70.0, 0.0),
            $this->emptySeriesResponse(),
            $this->emptySeriesResponse(),
        );
        $this->cache->method('get')->willReturn(false);

        $metrics = $this->callBuildMetrics($this->buildSubject($this->siteFinder()));

        // trendDirection(prev=70, current=30) → 70 > 30 → 'up' (lower bounce is better)
        self::assertSame('up', $metrics[1]['trendDirection']);
    }

    #[Test]
    public function buildMetricsBounceRateTrendDirectionIsDownWhenBounceRateIncreased(): void
    {
        $this->mockHandler->append(
            $this->pageApiResponse(21, 70.0, 0.0),
            $this->pageApiResponse(21, 30.0, 0.0),
            $this->emptySeriesResponse(),
            $this->emptySeriesResponse(),
        );
        $this->cache->method('get')->willReturn(false);

        $metrics = $this->callBuildMetrics($this->buildSubject($this->siteFinder()));

        // trendDirection(prev=30, current=70) → 30 < 70 → 'down' (higher bounce is worse)
        self::assertSame('down', $metrics[1]['trendDirection']);
    }

    #[Test]
    public function buildMetricsVisitTrendIsComputedWhenPreviousDataExists(): void
    {
        $this->mockHandler->append(
            $this->pageApiResponse(20, 0.0, 0.0),
            $this->pageApiResponse(10, 0.0, 0.0),
            $this->emptySeriesResponse(),
            $this->emptySeriesResponse(),
        );
        $this->cache->method('get')->willReturn(false);

        $metrics = $this->callBuildMetrics($this->buildSubject($this->siteFinder()));

        // visitCount=20, prev=10 → absolute diff = +10
        self::assertSame('+10', $metrics[0]['trend']);
        self::assertSame('up', $metrics[0]['trendDirection']);
    }

    /** loadPageData tests */

    #[Test]
    public function loadPageDataDoesNotCacheOnApiError(): void
    {
        $this->mockHandler->append(new Response(401, [], '{"error":"AUTHENTICATION_INVALID_API_KEY"}'));

        $this->cache->method('get')->willReturn(false);
        $this->cache->expects(self::never())->method('set');

        self::assertNull($this->callLoadPageData($this->buildSubject($this->siteFinder())));
    }

    #[Test]
    public function loadPageDataCachesNullWhenPageHasNoData(): void
    {
        $this->mockHandler->append(
            $this->emptyPageApiResponse(),
            $this->emptyPageApiResponse(),
        );

        $this->cache->method('get')->willReturn(false);
        $this->cache->expects(self::once())->method('set')->with(
            self::stringStartsWith('page_'),
            null,
        );

        self::assertNull($this->callLoadPageData($this->buildSubject($this->siteFinder())));
    }

    #[Test]
    public function loadPageDataReturnsZeroedCurrentWhenOnlyPreviousPeriodHasData(): void
    {
        $this->mockHandler->append(
            $this->emptyPageApiResponse(),
            $this->pageApiResponse(10, 50.0, 60.0),
            $this->emptySeriesResponse(),
            $this->emptySeriesResponse(),
        );

        $this->cache->method('get')->willReturn(false);

        $result = $this->callLoadPageData($this->buildSubject($this->siteFinder()));

        self::assertIsArray($result);
        self::assertSame(0, $result['page']['visitCount']);
        self::assertSame(0.0, $result['page']['bounceRate']);
        self::assertSame(0.0, $result['page']['averageVisitDuration']);
        self::assertSame(10, $result['previousPage']['visitCount']);
    }

    #[Test]
    public function loadPageDataReturnsCachedNullWithoutApiCall(): void
    {
        $this->cache->method('get')->willReturn(null);

        self::assertNull($this->callLoadPageData($this->buildSubject($this->siteFinder())));
        self::assertCount(0, $this->mockHandler);
    }

    #[Test]
    public function loadPageDataCachesAndReturnsDataOnSuccess(): void
    {
        $pageRow = ['visitCount' => 42, 'bounceRate' => 0.5, 'averageVisitDuration' => 120];
        $emptySeries = '{"payload":{"datasets":[{"data":[]}]}}';
        $this->mockHandler->append(
            new Response(200, [], json_encode(['payload' => [$pageRow]])),
            new Response(200, [], $emptySeries),
            new Response(200, [], $emptySeries),
            new Response(200, [], $emptySeries),
        );

        $this->cache->method('get')->willReturn(false);
        $this->cache->expects(self::once())->method('set')->with(
            self::stringStartsWith('page_'),
            self::isArray(),
        );

        $result = $this->callLoadPageData($this->buildSubject($this->siteFinder()));

        self::assertIsArray($result);
        self::assertSame($pageRow, $result['page']);
    }

    /** buildHtml — details panel */

    #[Test]
    public function buildHtmlRendersCollapsedDetailsPanelByDefault(): void
    {
        $html = $this->buildSubject($this->siteFinder())->buildHtml(5, null, null, 7, [], '');

        self::assertStringContainsString('aria-expanded="false" aria-controls="tx-analytics-performance-details-5"', $html);
        self::assertStringContainsString('<div id="tx-analytics-performance-details-5" class="tx-analytics-performance-details" hidden>', $html);
        self::assertStringNotContainsString('tx-analytics-performance-bar--expanded', $html);
        self::assertSame(4, substr_count($html, 'class="tx-analytics-performance-detail"'));
    }

    #[Test]
    public function buildHtmlLeavesChartLabelToTheSvg(): void
    {
        $html = $this->buildSubject($this->siteFinder())->buildHtml(5, null, null, 7, [], '');

        self::assertStringContainsString('<div class="tx-analytics-performance-tooltip-chart">', $html);
    }

    #[Test]
    public function buildHtmlRendersExpandedDetailsPanelWhenStoredInUserSettings(): void
    {
        $backendUser = $this->createMock(BackendUserAuthentication::class);
        $backendUser->uc = ['tx_analytics' => ['pagePerformanceExpanded' => '1']];
        $GLOBALS['BE_USER'] = $backendUser;

        $html = $this->buildSubject($this->siteFinder())->buildHtml(5, null, null, 7, [], '');

        self::assertStringContainsString('aria-expanded="true" aria-controls="tx-analytics-performance-details-5"', $html);
        self::assertStringContainsString('<div id="tx-analytics-performance-details-5" class="tx-analytics-performance-details">', $html);
        self::assertStringContainsString('tx-analytics-performance-bar--expanded', $html);
    }
}
