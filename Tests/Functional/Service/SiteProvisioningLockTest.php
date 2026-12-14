<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Service;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Yaml\Yaml;
use T3G\Analytics\Controller\BackendModuleController;
use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Exception\SiteAlreadyRegisteredException;
use T3G\Analytics\Exception\SiteProvisioningLockedException;
use T3G\Analytics\Service\ApiKeyServiceInterface;
use T3G\Analytics\Service\CipherServiceInterface;
use T3G\Analytics\Service\InstanceRegistrationServiceInterface;
use T3G\Analytics\Service\SiteDataStorageInterface;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use T3G\Analytics\Tests\Functional\Bootstrap\FunctionalTestCase;
use TYPO3\CMS\Core\Cache\Backend\NullBackend;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\FileLockStrategy;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Uses a real site, the real lock and the real site data storage. Only the HTTP transport is replaced.
 * A second locker with the same name acts as a parallel request.
 */
final class SiteProvisioningLockTest extends FunctionalTestCase
{
    private const SITE = 'main';
    private const ADMIN = 1;
    private const DATA_PATH = 'analytics-data';
    private const LOCK_MODE = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK;

    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'encryptionKey' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2',
            // The tests change the site data between the steps of one request.
            'caching' => [
                'cacheConfigurations' => [
                    'core' => ['backend' => NullBackend::class],
                ],
            ],
        ],
    ];

    private MockHandler $mockHandler;

    /** @var array<int, array{request: RequestInterface}> */
    private array $httpHistory = [];

    private ?LockingStrategyInterface $otherRequestLock = null;

    /** @var list<string> */
    private array $readOnlyPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->httpHistory = [];
        $this->mockHandler = new MockHandler();
        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->httpHistory));
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $stack;

        $this->importCSVDataSet(__DIR__ . '/Fixtures/site_provisioning.csv');
        $this->get(SiteWriter::class)->write(self::SITE, [
            'rootPageId' => 1,
            'base' => 'https://example.com/',
            'dependencies' => ['t3g/analytics'],
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => true],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->otherRequestLock?->release();
        $this->otherRequestLock = null;
        foreach ($this->readOnlyPaths as $path) {
            chmod($path, 0775);
        }
        unset(
            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'],
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['siteDataPath'],
            $GLOBALS['TYPO3_CONF_VARS']['SYS']['locking']['strategies'][FileLockStrategy::class]['lockFileDir'],
        );
        GeneralUtility::rmdir(Environment::getProjectPath() . '/' . self::DATA_PATH, true);
        parent::tearDown();
    }

    #[Test]
    public function registrationHoldsTheLockDuringTheApiRequest(): void
    {
        $lockedDuringRequest = null;
        $this->mockHandler->append(function () use (&$lockedDuringRequest): ResponseInterface {
            $lockedDuringRequest = $this->isLocked();
            return $this->registrationResponse();
        });

        $this->get(InstanceRegistrationServiceInterface::class)->register($this->site(), 'admin@example.com');

        self::assertTrue($lockedDuringRequest);
        self::assertFalse($this->isLocked());
        self::assertSame(AnalyticsIds::WEBSITE_ID, $this->storage()->loadPersisted($this->site())['websiteId']);
    }

    #[Test]
    public function registrationSendsNoRequestWhileAnotherRequestHoldsTheLock(): void
    {
        $this->mockHandler->append($this->registrationResponse());
        $this->lockInOtherRequest();

        try {
            $this->get(InstanceRegistrationServiceInterface::class)->register($this->site(), 'admin@example.com');
            self::fail('SiteProvisioningLockedException expected');
        } catch (SiteProvisioningLockedException) {
        }

        self::assertCount(0, $this->httpHistory);
        self::assertSame('', $this->storage()->loadPersisted($this->site())['websiteId'] ?? '');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function storageModes(): array
    {
        return [
            'settings.yaml' => [''],
            'separate file' => [self::DATA_PATH],
        ];
    }

    #[Test]
    #[DataProvider('storageModes')]
    public function registrationSendsNoRequestWhenAnotherRequestRegisteredTheSiteBefore(string $siteDataPath): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['siteDataPath'] = $siteDataPath;
        $this->mockHandler->append($this->registrationResponse());
        $siteLoadedBeforeTheOtherRequest = $this->site();
        $this->storage()->write($this->site(), ['websiteId' => AnalyticsIds::OTHER_WEBSITE_ID]);

        try {
            $this->get(InstanceRegistrationServiceInterface::class)->register($siteLoadedBeforeTheOtherRequest, 'admin@example.com');
            self::fail('SiteAlreadyRegisteredException expected');
        } catch (SiteAlreadyRegisteredException) {
        }

        self::assertCount(0, $this->httpHistory);
        self::assertSame(AnalyticsIds::OTHER_WEBSITE_ID, $this->storage()->loadPersisted($this->site())['websiteId']);
    }

    #[Test]
    public function registrationSendsNoRequestForASiteWithAWebsiteIdOfVersion11(): void
    {
        $this->mockHandler->append($this->registrationResponse());
        // Version 1.1 and earlier stored the values on the top level. The upgrade wizard did not run yet.
        file_put_contents(Environment::getConfigPath() . '/sites/' . self::SITE . '/settings.yaml', Yaml::dump(['websiteId' => AnalyticsIds::OTHER_WEBSITE_ID]));

        try {
            $this->get(InstanceRegistrationServiceInterface::class)->register($this->site(), 'admin@example.com');
            self::fail('SiteAlreadyRegisteredException expected');
        } catch (SiteAlreadyRegisteredException) {
        }

        self::assertCount(0, $this->httpHistory);
    }

    #[Test]
    public function apiKeyCreationHoldsTheLockDuringTheApiRequest(): void
    {
        $this->writeRegistration();
        $lockedDuringRequest = null;
        $this->mockHandler->append(function () use (&$lockedDuringRequest): ResponseInterface {
            $lockedDuringRequest = $this->isLocked();
            return $this->apiKeyResponse();
        });

        $this->get(ApiKeyServiceInterface::class)->provisionIfNeeded($this->site(), ['status' => 'active']);

        self::assertTrue($lockedDuringRequest);
        self::assertFalse($this->isLocked());
        self::assertSame(AnalyticsIds::API_KEY_ID, $this->storage()->loadPersisted($this->site())['apiKeyId']);
    }

    #[Test]
    public function apiKeyCreationSendsNoRequestWhileAnotherRequestHoldsTheLock(): void
    {
        $this->writeRegistration();
        $this->mockHandler->append($this->apiKeyResponse());
        $this->lockInOtherRequest();

        $this->get(ApiKeyServiceInterface::class)->provisionIfNeeded($this->site(), ['status' => 'active']);

        self::assertCount(0, $this->httpHistory);
        self::assertSame('', $this->storage()->loadPersisted($this->site())['apiKeyId'] ?? '');
    }

    #[Test]
    #[DataProvider('storageModes')]
    public function apiKeyCreationSendsNoRequestWhenAnotherRequestCreatedAKeyBefore(string $siteDataPath): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['siteDataPath'] = $siteDataPath;
        $this->writeRegistration();
        $this->mockHandler->append($this->apiKeyResponse());
        $siteLoadedBeforeTheOtherRequest = $this->site();
        $this->storage()->write($this->site(), ['apiKeyId' => AnalyticsIds::OTHER_API_KEY_ID]);

        $this->get(ApiKeyServiceInterface::class)->provisionIfNeeded($siteLoadedBeforeTheOtherRequest, ['status' => 'active']);

        self::assertCount(0, $this->httpHistory);
        self::assertSame(AnalyticsIds::OTHER_API_KEY_ID, $this->storage()->loadPersisted($this->site())['apiKeyId']);
    }

    #[Test]
    public function registerActionReturnsConflictWhileAnotherRequestRegistersTheSite(): void
    {
        $this->mockHandler->append($this->registrationResponse());
        $this->lockInOtherRequest();

        $response = $this->registerAction();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(
            'Another request registers the site at this time. Wait a moment and reload the page.',
            json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['message']
        );
        self::assertCount(0, $this->httpHistory);
    }

    #[Test]
    public function registerActionReturnsConflictForARegisteredSite(): void
    {
        $this->writeRegistration();
        $this->mockHandler->append($this->registrationResponse());

        $response = $this->registerAction();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(
            'The site is already registered. Reload the page.',
            json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['message']
        );
        self::assertCount(0, $this->httpHistory);
    }

    #[Test]
    public function registrationReleasesTheLockWhenTheApiRequestFails(): void
    {
        $this->mockHandler->append(new Response(500, [], '{}'), $this->registrationResponse());

        try {
            $this->get(InstanceRegistrationServiceInterface::class)->register($this->site(), 'admin@example.com');
            self::fail('AnalyticsApiException expected');
        } catch (AnalyticsApiException) {
        }
        self::assertFalse($this->isLocked());

        $this->get(InstanceRegistrationServiceInterface::class)->register($this->site(), 'admin@example.com');

        self::assertCount(2, $this->httpHistory);
        self::assertSame(AnalyticsIds::WEBSITE_ID, $this->storage()->loadPersisted($this->site())['websiteId']);
    }

    #[Test]
    public function registerActionReportsAnErrorAndNotAParallelRequestWhenTheLockIsNotAvailable(): void
    {
        $this->mockHandler->append($this->registrationResponse());
        $this->makeTheLockDirectoryReadOnly();

        $response = $this->registerAction();

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString(
            'Check the locking configuration and the file system permissions of var/lock.',
            json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['message']
        );
        self::assertCount(0, $this->httpHistory);
    }

    #[Test]
    public function apiKeyCreationSendsNoRequestWhenTheLockIsNotAvailable(): void
    {
        $this->writeRegistration();
        $this->mockHandler->append($this->apiKeyResponse());
        $this->makeTheLockDirectoryReadOnly();

        $this->get(ApiKeyServiceInterface::class)->provisionIfNeeded($this->site(), ['status' => 'active']);

        self::assertCount(0, $this->httpHistory);
        self::assertSame('', $this->storage()->loadPersisted($this->site())['apiKeyId'] ?? '');
    }

    private function registerAction(): ResponseInterface
    {
        $this->setUpBackendUser(self::ADMIN);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->create('default');
        $request = (new ServerRequest(new Uri('https://example.com/module/site/analytics/register'), 'POST'))
            ->withParsedBody(['siteIdentifier' => self::SITE, 'email' => 'admin@example.com']);

        return $this->get(BackendModuleController::class)->registerAction($request);
    }

    private function writeRegistration(): void
    {
        $this->storage()->write($this->site(), [
            'websiteId' => AnalyticsIds::WEBSITE_ID,
            'instanceId' => AnalyticsIds::INSTANCE_ID,
            'instanceSecret' => $this->get(CipherServiceInterface::class)->encrypt('instance-secret'),
        ]);
    }

    private function registrationResponse(): ResponseInterface
    {
        return new Response(200, [], json_encode([
            'websiteId' => AnalyticsIds::WEBSITE_ID,
            'instanceId' => AnalyticsIds::INSTANCE_ID,
            'instanceSecret' => 'instance-secret',
        ], JSON_THROW_ON_ERROR));
    }

    private function apiKeyResponse(): ResponseInterface
    {
        return new Response(200, [], json_encode([
            'apiKeyId' => AnalyticsIds::API_KEY_ID,
            'apiKey' => 'api-key',
        ], JSON_THROW_ON_ERROR));
    }

    private function makeTheLockDirectoryReadOnly(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores file permissions');
        }
        $lockDirectory = Environment::getProjectPath() . '/' . self::DATA_PATH . '/locks';
        GeneralUtility::mkdir_deep($lockDirectory);
        chmod($lockDirectory, 0555);
        $this->readOnlyPaths[] = $lockDirectory;
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['locking']['strategies'][FileLockStrategy::class]['lockFileDir'] = self::DATA_PATH . '/locks';
    }

    private function lockInOtherRequest(): void
    {
        $this->otherRequestLock = $this->createLocker();
        self::assertTrue($this->otherRequestLock->acquire(self::LOCK_MODE));
    }

    private function isLocked(): bool
    {
        $locker = $this->createLocker();
        try {
            if (!$locker->acquire(self::LOCK_MODE)) {
                return true;
            }
        } catch (LockAcquireWouldBlockException) {
            return true;
        }
        $locker->release();
        return false;
    }

    private function createLocker(): LockingStrategyInterface
    {
        return $this->get(LockFactory::class)->createLocker('analytics-site-provisioning-' . self::SITE, self::LOCK_MODE);
    }

    private function site(): Site
    {
        $this->get(SiteFinder::class)->getAllSites(false);
        return $this->get(SiteFinder::class)->getSiteByIdentifier(self::SITE);
    }

    private function storage(): SiteDataStorageInterface
    {
        return $this->get(SiteDataStorageInterface::class);
    }
}
