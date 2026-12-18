<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Controller;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Yaml\Yaml;
use T3G\Analytics\Backend\ModuleConfigurator;
use T3G\Analytics\Cache\TrackingCodePageCacheInterface;
use T3G\Analytics\Configuration\ApiConfiguration;
use T3G\Analytics\Configuration\SiteDataConfiguration;
use T3G\Analytics\Controller\BackendModuleController;
use T3G\Analytics\Service\AnalyticsApiClient;
use T3G\Analytics\Service\AnalyticsStatusService;
use T3G\Analytics\Service\ApiExceptionExtractor;
use T3G\Analytics\Service\ApiKeyService;
use T3G\Analytics\Service\BackendPageAccessCheckerInterface;
use T3G\Analytics\Service\CipherService;
use T3G\Analytics\Service\HmacSigner;
use T3G\Analytics\Service\InstanceRegistrationService;
use T3G\Analytics\Service\SiteDataNamespaceMigration;
use T3G\Analytics\Service\InstanceRegistrationServiceInterface;
use T3G\Analytics\Service\SiteDataProvider;
use T3G\Analytics\Service\SiteDataStorage;
use T3G\Analytics\Service\SiteProvisioningLock;
use T3G\Analytics\Service\SiteDataStorageInterface;
use T3G\Analytics\Service\SiteSettingsWriteVerifierInterface;
use T3G\Analytics\Service\TrackingCodeScript;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use T3G\Analytics\Tests\Fixtures\SiteDataSettings;
use T3G\Analytics\Tests\Functional\Bootstrap\FunctionalTestCase;
use T3G\Analytics\Tests\Functional\Fixtures\WidgetAccessUsers;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\NullFrontend;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Site\SiteSettingsFactory;
use TYPO3\CMS\Core\Site\SiteSettingsService;

/**
 * Functional tests for BackendModuleController.
 *
 * These tests boot a real TYPO3 instance and verify actions that produce
 * rendered HTML responses (the rendering paths that unit tests cannot reach
 * due to ModuleTemplate being final).
 *
 * HTTP calls are intercepted via the Guzzle MockHandler injected through
 * TYPO3_CONF_VARS['HTTP']['handler']. SiteSettingsService and SiteSettingsFactory
 * are mocked because they perform file I/O.
 */
final class BackendModuleControllerTest extends FunctionalTestCase
{
    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'encryptionKey' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2',
        ],
    ];

    private MockHandler $mockHandler;
    private array $httpHistory = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockHandler = new MockHandler();
        $this->httpHistory = [];
        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->httpHistory));
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $stack;

        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->create('default');

        $GLOBALS['BE_USER'] = $this->buildManagerUser();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']);
        parent::tearDown();
    }

    /** indexAction */

    #[Test]
    public function indexActionRendersHtmlResponseWithNoSites(): void
    {
        $controller = $this->buildController();
        $request = $this->buildModuleRequest('GET', '/module/site/analytics');

        $response = $controller->indexAction($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function indexActionRemindsTheUserToRunTheUpgradeWizardForASiteWithValuesOnTheTopLevel(): void
    {
        $this->writeSite('legacy', "status: inactive\n");
        $this->writeSite('current', Yaml::dump(SiteDataSettings::tree(['status' => 'inactive']), 99, 2));

        $body = (string)$this->buildController()->indexAction($this->buildModuleRequest('GET', '/module/site/analytics'))->getBody();

        self::assertStringContainsString('These sites store the analytics data in an old format or in settings.yaml instead of the separate file: legacy.', $body);
    }

    #[Test]
    public function indexActionDoesNotShowTheUpgradeWizardMessageWithoutValuesOnTheTopLevel(): void
    {
        $this->writeSite('current', Yaml::dump(SiteDataSettings::tree(['status' => 'inactive']), 99, 2));

        $body = (string)$this->buildController()->indexAction($this->buildModuleRequest('GET', '/module/site/analytics'))->getBody();

        self::assertStringNotContainsString('old format', $body);
    }

    /** dashboardAction – happy path */

    #[Test]
    public function dashboardActionRendersResponseContainingDashboardUrl(): void
    {
        $dashboardUrl = 'https://app-3as.visitor-analytics.io?intpc_token=jwt&externalWebsiteId=w-123';
        $this->mockHandler->append(new Response(200, [], json_encode(['dashboardUrl' => $dashboardUrl])));

        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildRegisteredSiteMock('main', AnalyticsIds::WEBSITE_ID, AnalyticsIds::INSTANCE_ID));

        $controller = $this->buildController(siteFinder: $siteFinder);

        $request = $this->buildModuleRequest('GET', '/module/site/analytics/dashboard')
            ->withQueryParams(['siteIdentifier' => 'main']);

        $response = $controller->dashboardAction($request);

        self::assertSame(200, $response->getStatusCode());
        $body = (string)$response->getBody();
        self::assertStringContainsString(htmlspecialchars($dashboardUrl, ENT_QUOTES), $body);
        self::assertStringContainsString('SUBSCRIPTION_UPGRADED', $body);
    }

    /** managePlanAction */

    #[Test]
    public function managePlanActionRendersResponseContainingManagePlanUrl(): void
    {
        $managePlanUrl = 'https://checkout.visitor-analytics.io/plan?token=abc123';
        $this->mockHandler->append(new Response(200, [], json_encode(['checkoutUrl' => $managePlanUrl])));

        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildRegisteredSiteMock('main', AnalyticsIds::WEBSITE_ID, AnalyticsIds::INSTANCE_ID));

        $controller = $this->buildController(siteFinder: $siteFinder);

        $request = $this->buildModuleRequest('GET', '/module/site/analytics/manage-plan')
            ->withQueryParams(['siteIdentifier' => 'main']);

        $response = $controller->managePlanAction($request);

        self::assertSame(200, $response->getStatusCode());
        $body = (string)$response->getBody();
        self::assertStringContainsString(htmlspecialchars($managePlanUrl, ENT_QUOTES), $body);
    }

    #[Test]
    public function managePlanActionRedirectsWhenSiteIdentifierMissing(): void
    {
        $controller = $this->buildController();
        $request = $this->buildModuleRequest('GET', '/module/site/analytics/manage-plan')
            ->withQueryParams([]);

        $response = $controller->managePlanAction($request);

        self::assertSame(302, $response->getStatusCode());
    }

    #[Test]
    public function managePlanActionRedirectsWhenManagePlanUrlUnavailable(): void
    {
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildSiteMock('main'));

        $controller = $this->buildController(siteFinder: $siteFinder);

        $request = $this->buildModuleRequest('GET', '/module/site/analytics/manage-plan')
            ->withQueryParams(['siteIdentifier' => 'main']);

        $response = $controller->managePlanAction($request);

        self::assertSame(302, $response->getStatusCode());
    }

    #[Test]
    public function dashboardActionRendersIframeOriginWithLowercaseHostAndPort(): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['dashboardUrl' => 'https://App.Example.com:8443/dashboard?token=jwt'], JSON_THROW_ON_ERROR)));
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildRegisteredSiteMock('main', AnalyticsIds::WEBSITE_ID, AnalyticsIds::INSTANCE_ID));

        $response = $this->buildController($siteFinder)->dashboardAction(
            $this->buildModuleRequest('GET', '/module/site/analytics/dashboard')->withQueryParams(['siteIdentifier' => 'main'])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(
            'var iframeOrigin = ' . json_encode('https://app.example.com:8443') . ';',
            (string)$response->getBody()
        );
    }

    public static function dashboardPathDataProvider(): \Generator
    {
        yield 'pages' => ['dashboard/pages'];
        yield 'traffic share' => ['traffic/share'];
        yield 'devices' => ['devices'];
        yield 'visitor locations' => ['visitors/locations'];
    }

    #[Test]
    #[DataProvider('dashboardPathDataProvider')]
    public function dashboardActionOpensAnAllowedDashboardPath(string $dashboardPath): void
    {
        $response = $this->renderDashboardWithPath($dashboardPath);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(htmlspecialchars('https://app.example.com/' . $dashboardPath . '?token=jwt', ENT_QUOTES), (string)$response->getBody());
    }

    public static function unknownDashboardPathDataProvider(): \Generator
    {
        yield 'unknown path' => ['settings'];
        yield 'path traversal' => ['../settings'];
        yield 'other host' => ['//evil.example.com'];
    }

    #[Test]
    #[DataProvider('unknownDashboardPathDataProvider')]
    public function dashboardActionOpensTheMainDashboardForAnUnknownPath(string $dashboardPath): void
    {
        $response = $this->renderDashboardWithPath($dashboardPath);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(htmlspecialchars('https://app.example.com/dashboard?token=jwt', ENT_QUOTES), (string)$response->getBody());
    }

    private function renderDashboardWithPath(string $dashboardPath): ResponseInterface
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['dashboardUrl' => 'https://app.example.com/dashboard?token=jwt'], JSON_THROW_ON_ERROR)));
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildRegisteredSiteMock('main', AnalyticsIds::WEBSITE_ID, AnalyticsIds::INSTANCE_ID));

        return $this->buildController($siteFinder)->dashboardAction(
            $this->buildModuleRequest('GET', '/module/site/analytics/dashboard')
                ->withQueryParams(['siteIdentifier' => 'main', 'dashboardPath' => $dashboardPath])
        );
    }

    public static function urlThatIsNotHttpsDataProvider(): \Generator
    {
        foreach (['dashboardAction' => 'dashboardUrl', 'managePlanAction' => 'checkoutUrl'] as $action => $responseKey) {
            yield $action . ' with http' => [$action, $responseKey, 'http://example.com/dashboard?token=jwt'];
            yield $action . ' with javascript' => [$action, $responseKey, 'javascript:alert(1)'];
            yield $action . ' with protocol-relative URL' => [$action, $responseKey, '//example.com/dashboard?token=jwt'];
            yield $action . ' with relative URL' => [$action, $responseKey, '/dashboard?token=jwt'];
        }
    }

    #[Test]
    #[DataProvider('urlThatIsNotHttpsDataProvider')]
    public function iframeActionRedirectsWithErrorWhenUrlIsNotHttps(string $action, string $responseKey, string $url): void
    {
        $this->importCSVDataSet(WidgetAccessUsers::CSV);
        $this->setUpBackendUser(WidgetAccessUsers::ADMIN);
        $this->mockHandler->append(new Response(200, [], json_encode([$responseKey => $url], JSON_THROW_ON_ERROR)));
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildRegisteredSiteMock('main', AnalyticsIds::WEBSITE_ID, AnalyticsIds::INSTANCE_ID));
        $flashMessageQueue = $this->get(FlashMessageService::class)->getMessageQueueByIdentifier();
        $flashMessageQueue->getAllMessagesAndFlush();

        $response = $this->buildController($siteFinder)->$action(
            $this->buildModuleRequest('GET', '/module/site/analytics')->withQueryParams(['siteIdentifier' => 'main'])
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame((string)$this->get(UriBuilder::class)->buildUriFromRoute('site_analytics'), $response->getHeaderLine('Location'));
        self::assertCount(1, $flashMessageQueue->getAllMessagesAndFlush());
        self::assertCount(1, $this->httpHistory);
    }

    /** invalidateStatusCacheAction */

    #[Test]
    public function invalidateStatusCacheActionReturnsJsonSuccess(): void
    {
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildSiteMock('main'));

        $controller = $this->buildController(siteFinder: $siteFinder);

        $request = (new ServerRequest(
            new Uri('https://example.com/module/site/analytics/invalidate-status-cache'),
            'POST',
        ))->withQueryParams(['siteIdentifier' => 'main']);

        $response = $controller->invalidateStatusCacheAction($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        $data = json_decode((string)$response->getBody(), true);
        self::assertTrue($data['success']);
    }

    /** statusAction */

    #[Test]
    public function statusActionReturnsSuccessJsonAfterSuccessfulRefresh(): void
    {
        $this->mockHandler->append(new Response(200, [], '{"status":"active","consumption":{}}'));
        // provisionIfNeeded triggers createApiKey when status is active and no apiKeyId is set
        $this->mockHandler->append(new Response(200, [], '{"apiKeyId":"key-uuid","apiKey":"key-value"}'));

        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildRegisteredSiteMock('main', AnalyticsIds::WEBSITE_ID, AnalyticsIds::INSTANCE_ID));

        $controller = $this->buildController(siteFinder: $siteFinder);

        $request = (new ServerRequest(new Uri('https://example.com/module/site/analytics'), 'POST'))
            ->withParsedBody(['siteIdentifier' => 'main']);

        $response = $controller->statusAction($request);

        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string)$response->getBody(), true);
        self::assertTrue($data['success']);
    }

    /** Access control: non-manager users are denied protected actions */

    #[Test]
    public function registerActionReturnsForbiddenForNonManagerUser(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonManagerUser();

        $controller = $this->buildController();
        $request = (new ServerRequest(new Uri('https://example.com/module/site/analytics/register'), 'POST'))
            ->withParsedBody(['siteIdentifier' => 'main', 'email' => 'test@example.com']);

        $response = $controller->registerAction($request);

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function statusActionReturnsForbiddenForNonManagerUser(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonManagerUser();

        $controller = $this->buildController();
        $request = (new ServerRequest(new Uri('https://example.com/module/site/analytics'), 'POST'))
            ->withParsedBody(['siteIdentifier' => 'main']);

        $response = $controller->statusAction($request);

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function managePlanActionRedirectsForNonManagerUser(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonManagerUser();

        $controller = $this->buildController();
        $request = $this->buildModuleRequest('GET', '/module/site/analytics/manage-plan')
            ->withQueryParams(['siteIdentifier' => 'main']);

        $response = $controller->managePlanAction($request);

        self::assertSame(302, $response->getStatusCode());
    }

    #[Test]
    public function invalidateStatusCacheActionReturnsForbiddenForNonManagerUser(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonManagerUser();

        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildSiteMock('main'));

        $controller = $this->buildController(siteFinder: $siteFinder);
        $request = (new ServerRequest(
            new Uri('https://example.com/module/site/analytics/invalidate-status-cache'),
            'POST',
        ))->withQueryParams(['siteIdentifier' => 'main']);

        $response = $controller->invalidateStatusCacheAction($request);

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function indexActionRendersIsManagerTrueForAdminUser(): void
    {
        $controller = $this->buildController();
        $request = $this->buildModuleRequest('GET', '/module/site/analytics');

        $response = $controller->indexAction($request);

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function indexActionRendersSuccessfullyForNonManagerUser(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonManagerUser();

        $controller = $this->buildController();
        $request = $this->buildModuleRequest('GET', '/module/site/analytics');

        $response = $controller->indexAction($request);

        self::assertSame(200, $response->getStatusCode());
    }

    /** Access control: non-admin users with Analytics Manager permission get full access */

    #[Test]
    public function statusActionAllowsNonAdminWithManagerPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonAdminManagerUser();

        $this->mockHandler->append(new Response(200, [], '{"status":"active","consumption":{}}'));
        $this->mockHandler->append(new Response(200, [], '{"apiKeyId":"key-uuid","apiKey":"key-value"}'));

        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildRegisteredSiteMock('main', AnalyticsIds::WEBSITE_ID, AnalyticsIds::INSTANCE_ID));

        $controller = $this->buildController(siteFinder: $siteFinder);
        $request = (new ServerRequest(new Uri('https://example.com/module/site/analytics'), 'POST'))
            ->withParsedBody(['siteIdentifier' => 'main']);

        $response = $controller->statusAction($request);

        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string)$response->getBody(), true);
        self::assertTrue($data['success']);
    }

    #[Test]
    public function managePlanActionAllowsNonAdminWithManagerPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonAdminManagerUser();

        $managePlanUrl = 'https://checkout.visitor-analytics.io/plan?token=abc123';
        $this->mockHandler->append(new Response(200, [], json_encode(['checkoutUrl' => $managePlanUrl])));

        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildRegisteredSiteMock('main', AnalyticsIds::WEBSITE_ID, AnalyticsIds::INSTANCE_ID));

        $controller = $this->buildController(siteFinder: $siteFinder);
        $request = $this->buildModuleRequest('GET', '/module/site/analytics/manage-plan')
            ->withQueryParams(['siteIdentifier' => 'main']);

        $response = $controller->managePlanAction($request);

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function invalidateStatusCacheActionAllowsNonAdminWithManagerPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonAdminManagerUser();

        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getSiteByIdentifier')->willReturn($this->buildSiteMock('main'));

        $controller = $this->buildController(siteFinder: $siteFinder);
        $request = (new ServerRequest(
            new Uri('https://example.com/module/site/analytics/invalidate-status-cache'),
            'POST',
        ))->withQueryParams(['siteIdentifier' => 'main']);

        $response = $controller->invalidateStatusCacheAction($request);

        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string)$response->getBody(), true);
        self::assertTrue($data['success']);
    }

    #[Test]
    public function registerActionAllowsNonAdminWithManagerPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->buildNonAdminManagerUser();

        $controller = $this->buildController();
        $request = (new ServerRequest(new Uri('https://example.com/module/site/analytics/register'), 'POST'))
            ->withParsedBody(['siteIdentifier' => '', 'email' => 'test@example.com']);

        $response = $controller->registerAction($request);

        // Reaches the action logic (not blocked by 403) — missing siteIdentifier yields 400
        self::assertSame(400, $response->getStatusCode());
    }

    /** Helpers */

    private function writeSite(string $identifier, string $settingsYaml): void
    {
        $this->get(SiteWriter::class)->write($identifier, [
            'rootPageId' => 1,
            'base' => 'https://' . $identifier . '.example.com/',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => true],
            ],
        ]);
        file_put_contents(Environment::getConfigPath() . '/sites/' . $identifier . '/settings.yaml', $settingsYaml);
    }

    private function buildController(
        ?SiteFinder $siteFinder = null,
    ): BackendModuleController {
        $resolvedSiteFinder = $siteFinder ?? $this->get(SiteFinder::class);

        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['apiBaseUrl'] = '';
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['verifySsl'] = '0';
        $apiClient = new AnalyticsApiClient(
            new RequestFactory(new GuzzleClientFactory()),
            new ApiConfiguration(),
            new HmacSigner(),
            new ApiExceptionExtractor(),
        );

        $cipherService = new CipherService();
        $statusService = new AnalyticsStatusService(
            $this->get(CacheManager::class)->getCache('tx_analytics_status'),
            $apiClient,
            $cipherService,
            new NullLogger(),
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->createMock(SiteSettingsService::class), $this->createMock(SiteSettingsFactory::class), $this->get(LockFactory::class), new NullLogger(), new NullFrontend('runtime')),
            $this->createMock(SiteSettingsWriteVerifierInterface::class),
            $this->get(SiteFinder::class),
            $this->get(InstanceRegistrationServiceInterface::class),
            $this->get(SiteProvisioningLock::class),
            $this->get(TrackingCodePageCacheInterface::class),
        );

        $pageAccessChecker = $this->createMock(BackendPageAccessCheckerInterface::class);
        $pageAccessChecker->method('userCanAccessPage')->willReturn(true);

        $siteDataProvider = new SiteDataProvider(
            $resolvedSiteFinder,
            $statusService,
            $pageAccessChecker,
            $this->get(ConnectionPool::class),
            $this->get(UriBuilder::class),
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->createMock(SiteSettingsService::class), $this->createMock(SiteSettingsFactory::class), $this->get(LockFactory::class), new NullLogger(), new NullFrontend('runtime')),
            new TrackingCodeScript(),
        );

        $moduleHelper = new ModuleConfigurator(
            $this->get(UriBuilder::class),
            $siteDataProvider,
        );

        $registrationService = new InstanceRegistrationService(
            $apiClient,
            $cipherService,
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->createMock(SiteSettingsService::class), $this->createMock(SiteSettingsFactory::class), $this->get(LockFactory::class), new NullLogger(), new NullFrontend('runtime')),
            $this->createMock(SiteSettingsWriteVerifierInterface::class),
            new NullLogger(),
            $this->get(SiteProvisioningLock::class),
            $this->get(TrackingCodePageCacheInterface::class),
        );

        $apiKeyService = new ApiKeyService(
            $apiClient,
            $cipherService,
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->createMock(SiteSettingsService::class), $this->createMock(SiteSettingsFactory::class), $this->get(LockFactory::class), new NullLogger(), new NullFrontend('runtime')),
            $this->createMock(SiteSettingsWriteVerifierInterface::class),
            new NullLogger(),
            $this->get(SiteProvisioningLock::class),
            $this->get(SiteFinder::class),
        );

        return new BackendModuleController(
            $this->get(ModuleTemplateFactory::class),
            $this->get(UriBuilder::class),
            $this->get(FlashMessageService::class),
            $resolvedSiteFinder,
            $registrationService,
            $statusService,
            $apiKeyService,
            $moduleHelper,
            $siteDataProvider,
            $this->createMock(LoggerInterface::class),
            $pageAccessChecker,
            new SiteDataNamespaceMigration($this->get(SiteDataStorageInterface::class), $this->get(SiteDataConfiguration::class), $this->get(SiteWriter::class)),
            $this->get(SiteDataStorageInterface::class),
        );
    }

    private function buildModuleRequest(string $method, string $path): ServerRequest
    {
        $route = new Route($path, ['packageName' => 't3g/analytics']);

        $request = (new ServerRequest(
            new Uri('https://example.com' . $path),
            $method,
            'php://input',
            [],
            ['HTTP_HOST' => 'example.com', 'HTTPS' => 'on', 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php'],
        ))
            ->withAttribute('route', $route)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);

        return $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
    }

    private function buildManagerUser(): BackendUserAuthentication
    {
        $user = $this->getMockBuilder(BackendUserAuthentication::class)
            ->disableOriginalConstructor()
            ->getMock();
        $user->method('getModuleData')->willReturn([]);
        $user->method('isAdmin')->willReturn(true);
        return $user;
    }

    private function buildNonManagerUser(): BackendUserAuthentication
    {
        $user = $this->getMockBuilder(BackendUserAuthentication::class)
            ->disableOriginalConstructor()
            ->getMock();
        $user->method('getModuleData')->willReturn([]);
        $user->method('isAdmin')->willReturn(false);
        $user->method('check')->willReturn(false);
        return $user;
    }

    private function buildNonAdminManagerUser(): BackendUserAuthentication
    {
        $user = $this->getMockBuilder(BackendUserAuthentication::class)
            ->disableOriginalConstructor()
            ->getMock();
        $user->method('getModuleData')->willReturn([]);
        $user->method('isAdmin')->willReturn(false);
        $user->method('check')
            ->with('custom_options', 'tx_analytics:manager')
            ->willReturn(true);
        return $user;
    }

    private function buildRegisteredSiteMock(string $identifier, string $websiteId, string $instanceId): Site
    {
        $encryptedSecret = (new CipherService())->encrypt('test-instance-secret');

        $siteSettings = new SiteSettings(SiteDataSettings::settings(['websiteId' => $websiteId, 'instanceId' => $instanceId, 'instanceSecret' => $encryptedSecret]), [], []);

        $site = $this->createMock(Site::class);
        $site->method('getIdentifier')->willReturn($identifier);
        $site->method('getBase')->willReturn(new Uri('https://example.com'));
        $site->method('getConfiguration')->willReturn(['websiteTitle' => 'Example']);
        $site->method('getRootPageId')->willReturn(1);
        $site->method('getSettings')->willReturn($siteSettings);
        return $site;
    }

    private function buildSiteMock(string $identifier): Site
    {
        $site = $this->createMock(Site::class);
        $site->method('getIdentifier')->willReturn($identifier);
        $site->method('getBase')->willReturn(new Uri('https://example.com'));
        $site->method('getConfiguration')->willReturn(['websiteTitle' => 'Example']);
        $site->method('getRootPageId')->willReturn(1);
        $site->method('getSettings')->willReturn(new SiteSettings(SiteDataSettings::settings([]), [], []));
        return $site;
    }
}
