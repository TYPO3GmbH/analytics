<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Unit\Controller;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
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
use T3G\Analytics\Service\SiteSettingsWriteVerifierInterface;
use T3G\Analytics\Service\TrackingCodeScript;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use T3G\Analytics\Tests\Fixtures\SiteDataSettings;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\Frontend\NullFrontend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Messaging\FlashMessageQueue;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Site\SiteSettingsFactory;
use TYPO3\CMS\Core\Site\SiteSettingsService;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Unit tests for BackendModuleController.
 *
 * HTTP calls are intercepted via the Guzzle MockHandler injected through
 * TYPO3_CONF_VARS['HTTP']['handler']. All other internal services run as real
 * instances. SiteSettingsService and SiteSettingsFactory are mocked because
 * they perform file I/O.
 *
 * ModuleTemplateFactory is final in TYPO3 and cannot be mocked with PHPUnit.
 * Actions that successfully render a template (indexAction / dashboardAction
 * happy path) are therefore covered by functional tests instead.
 */
final class BackendModuleControllerTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    private MockHandler $mockHandler;
    private array $httpHistory = [];
    private SiteSettingsService&MockObject $siteSettingsService;
    private SiteSettingsFactory&MockObject $siteSettingsFactory;
    private UriBuilder&MockObject $uriBuilder;
    private FlashMessageService&MockObject $flashMessageService;
    private FlashMessageQueue&MockObject $flashMessageQueue;
    private SiteFinder&MockObject $siteFinder;
    private LoggerInterface&MockObject $logger;
    private AnalyticsStatusService $analyticsStatusService;
    private bool $userCanAccessPage = true;

    private string $encryptedTestSecret;

    private BackendModuleController $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['siteDataPath'] = '';

        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = str_repeat('a', 96);

        $this->mockHandler = new MockHandler();
        $this->httpHistory = [];
        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->httpHistory));
        $GLOBALS['TYPO3_CONF_VARS']['HTTP'] = ['verify' => false, 'handler' => $stack];

        $languageService = $this->createMock(LanguageService::class);
        $languageService->method('sL')->willReturnArgument(0);
        $GLOBALS['LANG'] = $languageService;

        $backendUser = $this->createMock(BackendUserAuthentication::class);
        $backendUser->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $backendUser;

        $this->siteSettingsService = $this->createMock(SiteSettingsService::class);
        $this->siteSettingsFactory = $this->createMock(SiteSettingsFactory::class);
        $this->uriBuilder = $this->createMock(UriBuilder::class);
        $this->flashMessageService = $this->createMock(FlashMessageService::class);
        $this->flashMessageQueue = $this->createMock(FlashMessageQueue::class);
        $this->siteFinder = $this->createMock(SiteFinder::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->flashMessageService
            ->method('getMessageQueueByIdentifier')
            ->willReturn($this->flashMessageQueue);

        $cipherService = new CipherService();
        $this->encryptedTestSecret = $cipherService->encrypt('test-instance-secret');

        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['apiBaseUrl'] = '';
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['verifySsl'] = '0';
        $apiClient = new AnalyticsApiClient(
            new RequestFactory(new GuzzleClientFactory()),
            new ApiConfiguration(),
            new HmacSigner(),
            new ApiExceptionExtractor(),
        );

        // TransientMemoryBackend dropped the $context parameter in TYPO3 v14.
        $backend = (new Typo3Version())->getMajorVersion() >= 14
            ? new TransientMemoryBackend() // @phpstan-ignore argument.count
            : new TransientMemoryBackend('production');
        $statusCache = new VariableFrontend('analytics_status', $backend);
        $this->userCanAccessPage = true;
        $analyticsStatusService = new AnalyticsStatusService(
            $statusCache,
            $apiClient,
            $cipherService,
            new NullLogger(),
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->siteSettingsService, $this->siteSettingsFactory, new LockFactory(), new NullLogger(), new NullFrontend('runtime')),
            $this->createMock(SiteSettingsWriteVerifierInterface::class),
            $this->siteFinder,
            $this->createMock(InstanceRegistrationServiceInterface::class),
            new SiteProvisioningLock(new LockFactory()),
            $this->createStub(TrackingCodePageCacheInterface::class),
        );
        $this->analyticsStatusService = $analyticsStatusService;

        $registrationService = new InstanceRegistrationService(
            $apiClient,
            $cipherService,
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->siteSettingsService, $this->siteSettingsFactory, new LockFactory(), new NullLogger(), new NullFrontend('runtime')),
            $this->createMock(SiteSettingsWriteVerifierInterface::class),
            new NullLogger(),
            new SiteProvisioningLock(new LockFactory()),
            $this->createStub(TrackingCodePageCacheInterface::class),
        );

        $apiKeyService = new ApiKeyService(
            $apiClient,
            $cipherService,
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->siteSettingsService, $this->siteSettingsFactory, new LockFactory(), new NullLogger(), new NullFrontend('runtime')),
            $this->createMock(SiteSettingsWriteVerifierInterface::class),
            new NullLogger(),
            new SiteProvisioningLock(new LockFactory()),
            $this->createMock(SiteFinder::class),
        );

        $expressionBuilder = $this->createMock(ExpressionBuilder::class);
        $expressionBuilder->method('eq')->willReturn('uid = :dcValue1');

        $result = $this->createMock(\Doctrine\DBAL\Result::class);
        $result->method('fetchAssociative')->willReturn(false);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn(':dcValue1');

        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $siteDataProvider = new SiteDataProvider(
            $this->siteFinder,
            $analyticsStatusService,
            $this->createMock(BackendPageAccessCheckerInterface::class),
            $connectionPool,
            $this->uriBuilder,
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->createMock(SiteSettingsService::class), $this->createMock(SiteSettingsFactory::class), new LockFactory(), new NullLogger(), new NullFrontend('runtime')),
            new TrackingCodeScript(),
        );

        $moduleHelper = new ModuleConfigurator(
            $this->uriBuilder,
            $siteDataProvider,
        );

        $siteDataConfiguration = new SiteDataConfiguration($this->createStub(ExtensionConfiguration::class));

        $moduleTemplateFactory = (new \ReflectionClass(ModuleTemplateFactory::class))
            ->newInstanceWithoutConstructor();

        $this->subject = new BackendModuleController(
            $moduleTemplateFactory,
            $this->uriBuilder,
            $this->flashMessageService,
            $this->siteFinder,
            $registrationService,
            $analyticsStatusService,
            $apiKeyService,
            $moduleHelper,
            $siteDataProvider,
            $this->logger,
            $this->buildPageAccessChecker(),
            new SiteDataNamespaceMigration(
                new SiteDataStorage($siteDataConfiguration, $this->siteSettingsService, $this->siteSettingsFactory, new LockFactory(), new NullLogger(), new NullFrontend('runtime')),
                $siteDataConfiguration,
                $this->createMock(SiteWriter::class),
            ),
            new SiteDataStorage($siteDataConfiguration, $this->siteSettingsService, $this->siteSettingsFactory, new LockFactory(), new NullLogger(), new NullFrontend('runtime')),
        );
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']);
        unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']);
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']);
        unset($GLOBALS['LANG']);
        parent::tearDown();
    }

    /** registerAction */

    #[Test]
    public function registerActionReturnsErrorJsonWhenBodyIsMissingSiteIdentifier(): void
    {
        $this->siteFinder->expects(self::never())->method('getSiteByIdentifier');

        $response = $this->subject->registerAction($this->buildRequest(['siteIdentifier' => '', 'email' => 'user@example.com']));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
    }

    #[Test]
    public function registerActionReturnsErrorJsonWhenBodyIsMissingEmail(): void
    {
        $this->siteFinder->expects(self::never())->method('getSiteByIdentifier');

        $response = $this->subject->registerAction($this->buildRequest(['siteIdentifier' => 'main', 'email' => '']));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
    }

    public static function invalidEmailDataProvider(): \Generator
    {
        yield 'no at sign' => ['not-an-email'];
        yield 'no domain' => ['user@'];
        yield 'no local part' => ['@example.com'];
        yield 'space' => ['user @example.com'];
        yield 'markup' => ['user@example.com<script>'];
    }

    #[Test]
    #[DataProvider('invalidEmailDataProvider')]
    public function registerActionReturnsErrorJsonWhenEmailIsInvalid(string $email): void
    {
        $this->siteFinder->expects(self::never())->method('getSiteByIdentifier');

        $response = $this->subject->registerAction($this->buildRequest(['siteIdentifier' => 'main', 'email' => $email]));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
        self::assertCount(0, $this->httpHistory);
    }

    #[Test]
    public function registerActionReturnsErrorJsonWhenSiteNotFound(): void
    {
        $this->siteFinder->method('getSiteByIdentifier')->willThrowException(new SiteNotFoundException('not found', 1));

        $response = $this->subject->registerAction(
            $this->buildRequest(['siteIdentifier' => 'unknown', 'email' => 'user@example.com'])
        );

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
    }

    #[Test]
    public function registerActionReturnsErrorJsonWhenApiCallFails(): void
    {
        $site = $this->buildSiteMock('main', 'https://example.com');
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($site);
        $this->mockHandler->append(new \RuntimeException('connection refused'));

        $response = $this->subject->registerAction(
            $this->buildRequest(['siteIdentifier' => 'main', 'email' => 'user@example.com'])
        );

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
    }

    #[Test]
    public function registerActionReturnsSuccessJsonAfterSuccessfulRegistration(): void
    {
        $site = $this->buildSiteMock('main', 'https://example.com');
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($site);
        $this->mockHandler->append(new Response(200, [], json_encode(['instanceId' => AnalyticsIds::INSTANCE_ID, 'websiteId' => AnalyticsIds::WEBSITE_ID, 'instanceSecret' => 's3cr3t'], JSON_THROW_ON_ERROR)));
        $this->siteSettingsFactory->method('loadLocalSettings')->willReturn([]);

        $response = $this->subject->registerAction(
            $this->buildRequest(['siteIdentifier' => 'main', 'email' => 'user@example.com'])
        );

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->decodeJson($response)['success']);
    }

    /** statusAction */

    #[Test]
    public function statusActionReturnsErrorJsonWhenSiteIdentifierMissing(): void
    {
        $response = $this->subject->statusAction($this->buildRequest(['siteIdentifier' => '']));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
    }

    #[Test]
    public function statusActionReturnsSuccessJsonWhenStatusFetchSucceeds(): void
    {
        $site = $this->buildSiteMock('main', 'https://example.com', [
            'websiteId' => AnalyticsIds::WEBSITE_ID,
            'instanceId' => AnalyticsIds::INSTANCE_ID,
            'instanceSecret' => $this->encryptedTestSecret,
        ]);
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($site);
        $this->mockHandler->append(new Response(200, [], '{"status":"active","consumption":{}}'));
        $this->siteSettingsFactory->method('loadLocalSettings')->willReturn([]);

        $response = $this->subject->statusAction($this->buildRequest(['siteIdentifier' => 'main']));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->decodeJson($response)['success']);
    }

    #[Test]
    public function statusActionReturnsErrorJsonWhenSiteHasNoCredentials(): void
    {
        $site = $this->buildSiteMock('main', 'https://example.com');
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($site);

        $response = $this->subject->statusAction($this->buildRequest(['siteIdentifier' => 'main']));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
    }

    /** invalidateStatusCacheAction */

    #[Test]
    public function invalidateStatusCacheActionReturnsBadRequestWhenSiteIdentifierMissing(): void
    {
        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([]);

        $response = $this->subject->invalidateStatusCacheAction($request);

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function invalidateStatusCacheActionReturnsNotFoundWhenSiteNotFound(): void
    {
        $this->siteFinder->method('getSiteByIdentifier')
            ->willThrowException(new SiteNotFoundException('not found', 1));

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'unknown']);

        $response = $this->subject->invalidateStatusCacheAction($request);

        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function invalidateStatusCacheActionReturnsSuccessResponse(): void
    {
        $site = $this->buildSiteMock('main', 'https://example.com');
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($site);

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'main']);

        $response = $this->subject->invalidateStatusCacheAction($request);

        self::assertSame(200, $response->getStatusCode());
    }

    /** managePlanAction – error paths */

    #[Test]
    public function managePlanActionRedirectsWithErrorWhenSiteIdentifierMissing(): void
    {
        $this->uriBuilder->method('buildUriFromRoute')->willReturn(new Uri('/module/site/analytics'));

        $this->flashMessageQueue->expects(self::once())->method('addMessage');

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([]);

        $response = $this->subject->managePlanAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    #[Test]
    public function managePlanActionRedirectsWithErrorWhenSiteNotFound(): void
    {
        $this->uriBuilder->method('buildUriFromRoute')->willReturn(new Uri('/module/site/analytics'));
        $this->siteFinder->method('getSiteByIdentifier')->willThrowException(new SiteNotFoundException('not found', 1));

        $this->flashMessageQueue->expects(self::once())->method('addMessage');

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'unknown']);

        $response = $this->subject->managePlanAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    #[Test]
    public function managePlanActionRedirectsWithErrorWhenSiteHasNoCredentials(): void
    {
        $site = $this->buildSiteMock('main', 'https://example.com');
        $this->uriBuilder->method('buildUriFromRoute')->willReturn(new Uri('/module/site/analytics'));
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($site);

        $this->flashMessageQueue->expects(self::once())->method('addMessage');

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'main']);

        $response = $this->subject->managePlanAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    /** dashboardAction – error paths */

    #[Test]
    public function dashboardActionRedirectsWithErrorWhenSiteIdentifierMissing(): void
    {
        $this->uriBuilder->method('buildUriFromRoute')->willReturn(new Uri('/module/site/analytics'));

        $this->flashMessageQueue->expects(self::once())->method('addMessage');

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([]);

        $response = $this->subject->dashboardAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    #[Test]
    public function dashboardActionRedirectsWithErrorWhenSiteNotFound(): void
    {
        $this->uriBuilder->method('buildUriFromRoute')->willReturn(new Uri('/module/site/analytics'));
        $this->siteFinder->method('getSiteByIdentifier')->willThrowException(new SiteNotFoundException('not found', 1));

        $this->flashMessageQueue->expects(self::once())->method('addMessage');

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'unknown']);

        $response = $this->subject->dashboardAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    #[Test]
    public function dashboardActionRedirectsWithErrorWhenSiteHasNoCredentials(): void
    {
        $site = $this->buildSiteMock('main', 'https://example.com');
        $this->uriBuilder->method('buildUriFromRoute')->willReturn(new Uri('/module/site/analytics'));
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($site);

        $this->flashMessageQueue->expects(self::once())->method('addMessage');

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'main']);

        $response = $this->subject->dashboardAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    /** Page access check */

    #[Test]
    public function registerActionReturnsNotFoundWhenUserCannotAccessSite(): void
    {
        $this->userCanAccessPage = false;
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($this->buildSiteMock('main', 'https://example.com'));
        $this->siteSettingsService->expects(self::never())->method(self::anything());

        $response = $this->subject->registerAction(
            $this->buildRequest(['siteIdentifier' => 'main', 'email' => 'user@example.com'])
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
        self::assertCount(0, $this->httpHistory);
    }

    #[Test]
    public function statusActionReturnsNotFoundWhenUserCannotAccessSite(): void
    {
        $this->userCanAccessPage = false;
        $this->siteFinder->method('getSiteByIdentifier')
            ->willReturn($this->buildSiteMock('main', 'https://example.com', $this->credentials()));

        $response = $this->subject->statusAction($this->buildRequest(['siteIdentifier' => 'main']));

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($this->decodeJson($response)['success']);
        self::assertCount(0, $this->httpHistory);
    }

    #[Test]
    public function invalidateStatusCacheActionDoesNotClearCacheWhenUserCannotAccessSite(): void
    {
        $site = $this->buildSiteMock('main', 'https://example.com', $this->credentials());
        $this->siteFinder->method('getSiteByIdentifier')->willReturn($site);
        $this->mockHandler->append(new Response(200, [], '{"status":"active","consumption":{}}'));
        // Fill the status cache. This uses the one queued API response.
        self::assertNotNull($this->analyticsStatusService->getStatus($site));

        $this->userCanAccessPage = false;
        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'main']);

        $response = $this->subject->invalidateStatusCacheAction($request);

        self::assertSame(404, $response->getStatusCode());
        // The cache entry must still exist: no new API request is made.
        self::assertNotNull($this->analyticsStatusService->getStatus($site));
        self::assertCount(1, $this->httpHistory);
    }

    #[Test]
    public function managePlanActionRedirectsWithErrorWhenUserCannotAccessSite(): void
    {
        $this->userCanAccessPage = false;
        // A valid API response: without the access check, the action would use it.
        $this->mockHandler->append(new Response(200, [], '{"checkoutUrl":"https://example.com/checkout?token=test"}'));
        $this->uriBuilder->method('buildUriFromRoute')->willReturn(new Uri('/module/site/analytics'));
        $this->siteFinder->method('getSiteByIdentifier')
            ->willReturn($this->buildSiteMock('main', 'https://example.com', $this->credentials()));

        $this->flashMessageQueue->expects(self::once())->method('addMessage');

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'main']);

        $response = $this->subject->managePlanAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertCount(0, $this->httpHistory);
    }

    #[Test]
    public function dashboardActionRedirectsWithErrorWhenUserCannotAccessSite(): void
    {
        $this->userCanAccessPage = false;
        // A valid API response: without the access check, the action would use it.
        $this->mockHandler->append(new Response(200, [], '{"dashboardUrl":"https://example.com/dashboard?token=test"}'));
        $this->uriBuilder->method('buildUriFromRoute')->willReturn(new Uri('/module/site/analytics'));
        $this->siteFinder->method('getSiteByIdentifier')
            ->willReturn($this->buildSiteMock('main', 'https://example.com', $this->credentials()));

        $this->flashMessageQueue->expects(self::once())->method('addMessage');

        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['siteIdentifier' => 'main']);

        $response = $this->subject->dashboardAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertCount(0, $this->httpHistory);
    }

    /** Helpers */

    private function buildRequest(array $body): \Psr\Http\Message\ServerRequestInterface
    {
        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn($body);
        return $request;
    }

    private function buildSiteMock(string $identifier, string $baseUrl, array $siteSettings = []): Site
    {
        $site = $this->createMock(Site::class);
        $site->method('getIdentifier')->willReturn($identifier);
        $site->method('getBase')->willReturn(new Uri($baseUrl));
        $site->method('getConfiguration')->willReturn(['websiteTitle' => ucfirst($identifier)]);
        $site->method('getRootPageId')->willReturn(1);
        $site->method('getSettings')->willReturn(new SiteSettings(SiteDataSettings::settings($siteSettings), [], []));
        return $site;
    }

    /** @return array<string, mixed> */
    private function decodeJson(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function buildPageAccessChecker(): BackendPageAccessCheckerInterface
    {
        $checker = $this->createMock(BackendPageAccessCheckerInterface::class);
        $checker->method('userCanAccessPage')->willReturnCallback(fn (): bool => $this->userCanAccessPage);
        return $checker;
    }

    /** @return array<string, mixed> */
    private function credentials(): array
    {
        return [
            'websiteId' => AnalyticsIds::WEBSITE_ID,
            'instanceId' => AnalyticsIds::INSTANCE_ID,
            'instanceSecret' => $this->encryptedTestSecret,
        ];
    }
}
