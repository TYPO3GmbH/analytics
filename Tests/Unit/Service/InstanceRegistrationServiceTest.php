<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Unit\Service;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use T3G\Analytics\Cache\TrackingCodePageCacheInterface;
use T3G\Analytics\Configuration\ApiConfiguration;
use T3G\Analytics\Configuration\SiteDataConfiguration;
use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Service\AnalyticsApiClient;
use T3G\Analytics\Service\ApiExceptionExtractor;
use T3G\Analytics\Service\CipherService;
use T3G\Analytics\Service\HmacSigner;
use T3G\Analytics\Service\InstanceRegistrationService;
use T3G\Analytics\Service\SiteDataStorage;
use T3G\Analytics\Service\SiteProvisioningLock;
use T3G\Analytics\Service\SiteSettingsWriteVerifierInterface;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use TYPO3\CMS\Core\Cache\Frontend\NullFrontend;
use TYPO3\CMS\Core\Configuration\Exception\SiteConfigurationWriteException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Settings\Settings;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Core\Site\SiteSettingsFactory;
use TYPO3\CMS\Core\Site\SiteSettingsService;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class InstanceRegistrationServiceTest extends UnitTestCase
{
    private const UUID_V1 = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

    protected bool $resetSingletonInstances = true;

    private MockHandler $mockHandler;
    private array $httpHistory = [];
    private SiteSettingsService&MockObject $siteSettingsService;
    private SiteSettingsFactory&MockObject $siteSettingsFactory;
    private SiteSettingsWriteVerifierInterface&MockObject $writeGuard;

    private CipherService $cipherService;
    private InstanceRegistrationService $subject;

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

        $this->siteSettingsService = $this->createMock(SiteSettingsService::class);
        $this->siteSettingsFactory = $this->createMock(SiteSettingsFactory::class);
        $this->writeGuard = $this->createMock(SiteSettingsWriteVerifierInterface::class);
        $this->cipherService = new CipherService();

        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['apiBaseUrl'] = '';
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['verifySsl'] = '0';
        $apiClient = new AnalyticsApiClient(
            new RequestFactory(new GuzzleClientFactory()),
            new ApiConfiguration(),
            new HmacSigner(),
            new ApiExceptionExtractor(),
        );

        $this->subject = new InstanceRegistrationService(
            $apiClient,
            $this->cipherService,
            new SiteDataStorage(new SiteDataConfiguration(new ExtensionConfiguration()), $this->siteSettingsService, $this->siteSettingsFactory, new LockFactory(), new NullLogger(), new NullFrontend('runtime')),
            $this->writeGuard,
            new NullLogger(),
            new SiteProvisioningLock(new LockFactory()),
            $this->createStub(TrackingCodePageCacheInterface::class),
        );
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']);
        unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']);
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']);
        parent::tearDown();
    }

    #[Test]
    public function registerThrowsWhenApiCallFails(): void
    {
        $this->mockHandler->append(new \RuntimeException('connection refused'));

        $this->expectException(AnalyticsApiException::class);
        $this->expectExceptionMessage('connection refused');

        $this->subject->register($this->buildSite(), 'user@example.com');
    }

    #[Test]
    public function registerThrowsWhenApiResponseMissesWebsiteId(): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['instanceId' => AnalyticsIds::INSTANCE_ID, 'instanceSecret' => 's3cr3t'], JSON_THROW_ON_ERROR)));

        $this->expectException(AnalyticsApiException::class);
        $this->expectExceptionCode(1796738163);

        $this->subject->register($this->buildSite(), 'user@example.com');
    }

    public static function invalidIdsDataProvider(): \Generator
    {
        yield 'websiteId is no UUID' => ['not-a-uuid', AnalyticsIds::INSTANCE_ID];
        yield 'websiteId is a UUIDv1' => [self::UUID_V1, AnalyticsIds::INSTANCE_ID];
        yield 'instanceId is no UUID' => [AnalyticsIds::WEBSITE_ID, 'not-a-uuid'];
        yield 'instanceId is a UUIDv1' => [AnalyticsIds::WEBSITE_ID, self::UUID_V1];
    }

    #[Test]
    #[DataProvider('invalidIdsDataProvider')]
    public function registerThrowsWithoutWritingWhenIdIsNoUuidV4(string $websiteId, string $instanceId): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['websiteId' => $websiteId, 'instanceId' => $instanceId, 'instanceSecret' => 's3cr3t'], JSON_THROW_ON_ERROR)));
        $this->siteSettingsService->expects(self::never())->method('writeSettings');

        $this->expectException(AnalyticsApiException::class);
        $this->expectExceptionCode(1796738164);

        $this->subject->register($this->buildSite(), 'user@example.com');
    }

    #[Test]
    public function registerThrowsWhenApiResponseMissesInstanceId(): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['websiteId' => AnalyticsIds::WEBSITE_ID, 'instanceSecret' => 's3cr3t'], JSON_THROW_ON_ERROR)));

        $this->expectException(AnalyticsApiException::class);
        $this->expectExceptionCode(1796738163);

        $this->subject->register($this->buildSite(), 'user@example.com');
    }

    #[Test]
    public function registerWritesEncryptedSecretAndMergesExistingSettings(): void
    {
        $site = $this->buildSite();
        $this->mockHandler->append(new Response(200, [], json_encode(['websiteId' => AnalyticsIds::WEBSITE_ID, 'instanceId' => AnalyticsIds::INSTANCE_ID, 'instanceSecret' => 's3cr3t'], JSON_THROW_ON_ERROR)));
        $this->siteSettingsFactory->method('loadLocalSettings')->willReturn(['existingKey' => 'val']);

        $cipherService = $this->cipherService;
        $this->siteSettingsService
            ->expects(self::once())
            ->method('writeSettings')
            ->with(
                $site,
                self::callback(static function (array $settings) use ($cipherService): bool {
                    $values = $settings['plugin']['tx_analytics']['settings'];
                    return $values['websiteId'] === AnalyticsIds::WEBSITE_ID
                        && $values['instanceId'] === AnalyticsIds::INSTANCE_ID
                        && $values['instanceSecret'] !== ''
                        && $cipherService->decrypt($values['instanceSecret']) === 's3cr3t'
                        && $settings['existingKey'] === 'val'
                        && !array_key_exists('checkoutUrl', $values);
                })
            );

        $this->subject->register($site, 'user@example.com');
    }

    #[Test]
    public function registerSendsCorrectDomainAndEmail(): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['websiteId' => AnalyticsIds::WEBSITE_ID, 'instanceId' => AnalyticsIds::INSTANCE_ID], JSON_THROW_ON_ERROR)));
        $this->siteSettingsFactory->method('loadLocalSettings')->willReturn([]);

        $this->subject->register($this->buildSite(), 'user@example.com');

        self::assertCount(1, $this->httpHistory);
        self::assertStringContainsString('/auth/register/instance', (string)$this->httpHistory[0]['request']->getUri());
        self::assertSame('POST', $this->httpHistory[0]['request']->getMethod());
        $body = json_decode((string)$this->httpHistory[0]['request']->getBody(), true);
        self::assertSame('https://example.com', $body['domain']);
        self::assertSame('user@example.com', $body['email']);
    }

    #[Test]
    public function registerStoresEmptySecretWhenApiResponseOmitsIt(): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['websiteId' => AnalyticsIds::WEBSITE_ID, 'instanceId' => AnalyticsIds::INSTANCE_ID], JSON_THROW_ON_ERROR)));
        $this->siteSettingsFactory->method('loadLocalSettings')->willReturn([]);

        $this->siteSettingsService
            ->expects(self::once())
            ->method('writeSettings')
            ->with($this->buildSite(), self::callback(static fn (array $s): bool => $s['plugin']['tx_analytics']['settings']['instanceSecret'] === ''));

        $this->subject->register($this->buildSite(), 'user@example.com');
    }

    #[Test]
    public function registerThrowsBeforeApiCallWhenDirectoryIsNotWritable(): void
    {
        $this->writeGuard
            ->method('assertDirectoryWritable')
            ->willThrowException(new AnalyticsApiException('Cannot write the site data for site "main". Check file system permissions. See the TYPO3 log for details.', 0));

        $this->expectException(AnalyticsApiException::class);
        $this->expectExceptionMessage('Cannot write the site data for site "main". Check file system permissions. See the TYPO3 log for details.');

        $this->subject->register($this->buildSite(), 'user@example.com');

        self::assertCount(0, $this->httpHistory, 'API must not be called when directory is not writable.');
    }

    #[Test]
    public function registerThrowsAnalyticsApiExceptionWhenWriteSettingsThrows(): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['websiteId' => AnalyticsIds::WEBSITE_ID, 'instanceId' => AnalyticsIds::INSTANCE_ID, 'instanceSecret' => 's3cr3t'], JSON_THROW_ON_ERROR)));
        $this->siteSettingsFactory->method('loadLocalSettings')->willReturn([]);
        $this->siteSettingsService
            ->method('writeSettings')
            ->willThrowException(new SiteConfigurationWriteException('disk full', 1590487411));

        $this->expectException(AnalyticsApiException::class);
        $this->expectExceptionCode(1796738165);

        $this->subject->register($this->buildSite(), 'user@example.com');
    }

    #[Test]
    public function registerThrowsWhenSettingsCouldNotBePersisted(): void
    {
        $this->mockHandler->append(new Response(200, [], json_encode(['websiteId' => AnalyticsIds::WEBSITE_ID, 'instanceId' => AnalyticsIds::INSTANCE_ID, 'instanceSecret' => 's3cr3t'], JSON_THROW_ON_ERROR)));
        $this->siteSettingsFactory->method('loadLocalSettings')->willReturn([]);
        $this->writeGuard
            ->method('assertSettingsPersisted')
            ->willThrowException(new AnalyticsApiException('Credentials could not be written.', 0));

        $this->expectException(AnalyticsApiException::class);

        $this->subject->register($this->buildSite(), 'user@example.com');
    }

    /** Helpers */

    private function buildSite(): Site
    {
        $site = $this->createMock(Site::class);
        $site->method('getIdentifier')->willReturn('main');
        $site->method('getBase')->willReturn(new Uri('https://example.com'));
        $site->method('getSettings')->willReturn(new SiteSettings(new Settings([]), [], []));
        return $site;
    }
}
