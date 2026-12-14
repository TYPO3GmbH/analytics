<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Yaml\Yaml;
use T3G\Analytics\Configuration\SiteDataConfiguration;
use T3G\Analytics\Service\SiteDataStorage;
use T3G\Analytics\Tests\Fixtures\AnalyticsIds;
use T3G\Analytics\Tests\Fixtures\SiteDataSettings;
use T3G\Analytics\Tests\Functional\Bootstrap\FunctionalTestCase;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\Exception\SiteConfigurationWriteException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Locking\Exception\LockCreateException;
use TYPO3\CMS\Core\Locking\FileLockStrategy;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Site\SiteSettingsFactory;
use TYPO3\CMS\Core\Site\SiteSettingsService;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class SiteDataStorageTest extends FunctionalTestCase
{
    private const SITE = 'main';
    private const DATA_PATH = 'analytics-data';

    private const EXISTING_VALUES = [
        'websiteId' => 'f2dddfbb-a7c5-4503-b461-5a6022d91522',
        'instanceId' => 'ae518ea5-9ca5-4270-84d3-23fc87c241d3',
        'instanceSecret' => 'encrypted-instance-secret',
        'trackingCode' => '<script>track()</script>',
        'status' => 'active',
    ];

    private const OTHER_SETTINGS = ['otherExtension' => ['setting' => 'keep-me']];

    private string $settingsFileName;

    /** @var list<string> */
    private array $readOnlyPaths = [];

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
        $siteWriter->writeSettings(self::SITE, SiteDataSettings::tree(self::EXISTING_VALUES, self::OTHER_SETTINGS));
        $this->settingsFileName = Environment::getConfigPath() . '/sites/' . self::SITE . '/settings.yaml';
    }

    protected function tearDown(): void
    {
        foreach ($this->readOnlyPaths as $path) {
            chmod($path, is_dir($path) ? 0775 : 0664);
        }
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['siteDataPath']);
        unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['locking']['strategies'][FileLockStrategy::class]['lockFileDir']);
        $dataPath = $this->dataDirectory();
        is_link($dataPath) ? unlink($dataPath) : GeneralUtility::rmdir($dataPath, true);
        parent::tearDown();
    }

    #[Test]
    public function withoutConfigurationTheStorageReadsTheSiteSettings(): void
    {
        $subject = $this->buildSubject('');

        self::assertSame('active', $subject->get($this->site(), 'status'));
        self::assertSame('<script>track()</script>', $subject->get($this->site(), 'trackingCode'));
        self::assertSame('', $subject->get($this->site(), 'apiKey'));
    }

    #[Test]
    public function theStorageReturnsNullOrAnEmptyStringForAMissingValue(): void
    {
        $subject = $this->buildSubject('');

        self::assertNull($subject->get($this->site(), 'unknown'));
        self::assertSame('', $subject->getString($this->site(), 'unknown'));
    }

    #[Test]
    public function withoutConfigurationTheStorageWritesIntoTheSettingsYamlAndKeepsAllOtherValues(): void
    {
        $subject = $this->buildSubject('');

        $subject->write($this->site(), ['status' => 'inactive', 'apiKeyId' => 'key-1']);

        $expected = ['status' => 'inactive', 'apiKeyId' => 'key-1'] + self::EXISTING_VALUES;
        self::assertEquals(SiteDataSettings::tree($expected, self::OTHER_SETTINGS), Yaml::parseFile($this->settingsFileName));
        self::assertEquals($expected, $subject->loadPersisted($this->site()));
        self::assertDirectoryDoesNotExist($this->dataDirectory());
        self::assertSame('typo3conf/sites/main/settings.yaml', $subject->getLocation($this->site()));
    }

    #[Test]
    public function withSeparateFileTheFirstWriteCopiesTheValuesOfTheExtensionFromTheSettingsYamlIntoTheFile(): void
    {
        $settingsYaml = (string)file_get_contents($this->settingsFileName);
        $subject = $this->buildSubject(self::DATA_PATH);

        $subject->write($this->site(), ['apiKeyId' => 'key-1', 'apiKey' => 'encrypted-api-key']);

        self::assertSame($settingsYaml, file_get_contents($this->settingsFileName));
        self::assertSame(SiteDataSettings::tree(self::EXISTING_VALUES + ['apiKeyId' => 'key-1', 'apiKey' => 'encrypted-api-key']), $this->readDataFile());
        self::assertSame($this->dataLocation('main.yaml'), $subject->getLocation($this->site()));
    }

    #[Test]
    public function withSeparateFileTheFirstWriteKeepsTheWrittenValueAndNotTheCopiedValue(): void
    {
        $subject = $this->buildSubject(self::DATA_PATH);

        $subject->write($this->site(), ['status' => 'inactive', 'websiteId' => AnalyticsIds::OTHER_WEBSITE_ID]);

        self::assertEquals(SiteDataSettings::tree(['websiteId' => AnalyticsIds::OTHER_WEBSITE_ID, 'status' => 'inactive'] + self::EXISTING_VALUES), $this->readDataFile());
    }

    #[Test]
    public function withSeparateFileTheStorageReadsTheSiteSettingsUntilTheFileExists(): void
    {
        $subject = $this->buildSubject(self::DATA_PATH);

        self::assertSame('active', $subject->get($this->site(), 'status'));
        self::assertSame([], $subject->loadPersisted($this->site()));
    }

    #[Test]
    public function withSeparateFileTheStorageReadsTheFileAndNotTheSiteSettings(): void
    {
        $this->writeDataFile(Yaml::dump(SiteDataSettings::tree(['status' => 'cancelled']), 99, 2));
        $subject = $this->buildSubject(self::DATA_PATH);

        self::assertSame('cancelled', $subject->get($this->site(), 'status'));
        self::assertNull($subject->get($this->site(), 'websiteId'));
        self::assertSame(['status' => 'cancelled'], $subject->loadPersisted($this->site()));
    }

    #[Test]
    public function withSeparateFileTheStorageWritesAnEmptyListAsList(): void
    {
        $subject = $this->buildSubject(self::DATA_PATH);

        $subject->write($this->site(), ['whitelistedHosts' => []]);

        self::assertStringContainsString('whitelistedHosts: []', (string)file_get_contents($this->dataDirectory() . '/main.yaml'));
    }

    #[Test]
    public function withSeparateFileTheStorageReadsTheWrittenValueInTheSameRequest(): void
    {
        $subject = $this->buildSubject(self::DATA_PATH);
        $subject->write($this->site(), ['status' => 'inactive']);
        self::assertSame('inactive', $subject->get($this->site(), 'status'));

        $subject->write($this->site(), ['status' => 'cancelled']);

        self::assertSame('cancelled', $subject->get($this->site(), 'status'));
        self::assertSame('cancelled', $subject->loadPersisted($this->site())['status']);
    }

    #[Test]
    public function withSeparateFileAnInvalidFileDoesNotActivateTheFallbackToTheSiteSettings(): void
    {
        $this->writeDataFile("status: [not closed\n");

        self::assertNull($this->buildSubject(self::DATA_PATH)->get($this->site(), 'status'));
    }

    #[Test]
    public function withSeparateFileAFileWithoutValuesOfTheExtensionDoesNotStopTheFallbackAndTheCopy(): void
    {
        $this->writeDataFile("# Created by a deployment tool\naddedByANewerVersion: keep-me\n");
        $subject = $this->buildSubject(self::DATA_PATH);

        self::assertSame('active', $subject->get($this->site(), 'status'));
        $subject->write($this->site(), ['apiKeyId' => 'key-1']);

        self::assertSame(
            SiteDataSettings::tree(self::EXISTING_VALUES + ['apiKeyId' => 'key-1'], ['addedByANewerVersion' => 'keep-me']),
            $this->readDataFile()
        );
    }

    #[Test]
    public function withSeparateFileTheStorageIsNotWritableWhenItCannotReadTheSiteSettingsForTheCopy(): void
    {
        $site = $this->site();
        file_put_contents($this->settingsFileName, "status: [not closed\n");
        $subject = $this->buildSubject(self::DATA_PATH);

        self::assertFalse($subject->isWritable($site));
        try {
            $subject->write($site, ['status' => 'active']);
            self::fail('The write must fail');
        } catch (SiteConfigurationWriteException $e) {
            self::assertSame(1795704081, $e->getCode());
        }
        self::assertFileDoesNotExist($this->dataDirectory() . '/main.yaml');
    }

    #[Test]
    public function withSeparateFileAWriteKeepsThePermissionsOfTheFile(): void
    {
        $subject = $this->buildSubject(self::DATA_PATH);
        $subject->write($this->site(), ['status' => 'active']);
        $fileName = $this->dataDirectory() . '/main.yaml';
        chmod($fileName, 0600);

        $subject->write($this->site(), ['status' => 'inactive']);

        clearstatcache(true, $fileName);
        self::assertSame(0600, fileperms($fileName) & 0777);
        self::assertSame('inactive', $subject->loadPersisted($this->site())['status']);
    }

    #[Test]
    public function withSeparateFileTheStorageCreatesTheDirectory(): void
    {
        $subject = $this->buildSubject(self::DATA_PATH . '/nested');

        self::assertTrue($subject->isWritable($this->site()));
        $subject->write($this->site(), ['status' => 'active']);

        self::assertFileExists($this->dataDirectory() . '/nested/main.yaml');
        self::assertTrue($subject->isWritable($this->site()));
    }

    #[Test]
    public function withSeparateFileTheStorageIsNotWritableWhenTheDirectoryIsReadOnly(): void
    {
        $this->skipAsRoot();
        $subject = $this->buildSubject(self::DATA_PATH);
        $subject->write($this->site(), ['status' => 'active']);
        $directory = $this->dataDirectory();
        chmod($directory, 0555);
        $this->readOnlyPaths[] = $directory;

        self::assertFalse($subject->isWritable($this->site()));
        $this->expectException(SiteConfigurationWriteException::class);
        $subject->write($this->site(), ['status' => 'inactive']);
    }

    #[Test]
    public function withoutConfigurationTheStorageIsNotWritableWhenTheSettingsYamlIsReadOnly(): void
    {
        $this->skipAsRoot();
        $subject = $this->buildSubject('');
        self::assertTrue($subject->isWritable($this->site()));

        chmod($this->settingsFileName, 0444);
        $this->readOnlyPaths[] = $this->settingsFileName;

        self::assertFalse($subject->isWritable($this->site()));
    }

    #[Test]
    public function withSeparateFileTheStorageDoesNotWriteWhenItCannotAcquireTheLock(): void
    {
        $locker = $this->createConfiguredStub(LockingStrategyInterface::class, ['acquire' => false]);
        $subject = $this->buildSubject(self::DATA_PATH, $this->createConfiguredStub(LockFactory::class, ['createLocker' => $locker]));

        try {
            $subject->write($this->site(), ['status' => 'active']);
            self::fail('The write must fail');
        } catch (SiteConfigurationWriteException $e) {
            self::assertSame(1794494911, $e->getCode());
        }
        self::assertFileDoesNotExist($this->dataDirectory() . '/main.yaml');
    }

    #[Test]
    public function theStorageDoesNotWriteWhenTheLockDirectoryIsReadOnly(): void
    {
        $this->skipAsRoot();
        $lockDirectory = $this->dataDirectory() . '/locks';
        GeneralUtility::mkdir_deep($lockDirectory);
        chmod($lockDirectory, 0555);
        $this->readOnlyPaths[] = $lockDirectory;
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['locking']['strategies'][FileLockStrategy::class]['lockFileDir'] = self::DATA_PATH . '/locks';
        $subject = $this->buildSubject('');

        try {
            $subject->write($this->site(), ['status' => 'inactive']);
            self::fail('The write must fail');
        } catch (SiteConfigurationWriteException $e) {
            self::assertSame(1794494911, $e->getCode());
            self::assertInstanceOf(LockCreateException::class, $e->getPrevious());
        }
        self::assertSame('active', Yaml::parseFile($this->settingsFileName)['plugin']['tx_analytics']['settings']['status']);
    }

    #[Test]
    public function withSeparateFileAnInvalidFileIsNotReplaced(): void
    {
        $fileName = $this->writeDataFile("status: [not closed\n");
        $subject = $this->buildSubject(self::DATA_PATH);

        self::assertFalse($subject->isWritable($this->site()));
        try {
            $subject->write($this->site(), ['status' => 'active']);
            self::fail('The write must fail');
        } catch (SiteConfigurationWriteException) {
        }
        self::assertSame("status: [not closed\n", file_get_contents($fileName));
    }

    #[Test]
    public function withSeparateFileAnUnreadableFileIsNotReplaced(): void
    {
        $this->skipAsRoot();
        $fileName = $this->writeDataFile("status: cancelled\n");
        chmod($fileName, 0000);
        $this->readOnlyPaths[] = $fileName;
        $subject = $this->buildSubject(self::DATA_PATH);

        self::assertFalse($subject->isWritable($this->site()));
        chmod($fileName, 0664);
        self::assertSame("status: cancelled\n", file_get_contents($fileName));
    }

    #[Test]
    public function withSeparateFileAWriteKeepsTheValuesThatAnotherRequestWroteInTheMeantime(): void
    {
        $requestA = $this->buildSubject(self::DATA_PATH);
        $requestB = $this->buildSubject(self::DATA_PATH);
        $requestA->write($this->site(), ['status' => 'active']);

        $requestB->write($this->site(), ['apiKeyId' => 'key-1']);
        $requestA->write($this->site(), ['status' => 'inactive']);

        self::assertSame(SiteDataSettings::tree(array_merge(self::EXISTING_VALUES, ['status' => 'inactive', 'apiKeyId' => 'key-1'])), $this->readDataFile());
    }

    #[Test]
    public function withSeparateFileAWriteKeepsUnknownValues(): void
    {
        $this->writeDataFile(Yaml::dump(SiteDataSettings::tree(['status' => 'active', 'addedByANewerVersion' => 'keep-me'], ['other' => 'keep-me-too']), 99, 2));

        $this->buildSubject(self::DATA_PATH)->write($this->site(), ['status' => 'inactive']);

        self::assertSame(
            SiteDataSettings::tree(['status' => 'inactive', 'addedByANewerVersion' => 'keep-me'], ['other' => 'keep-me-too']),
            $this->readDataFile()
        );
    }

    #[Test]
    public function withSeparateFileTheWritableCheckWritesTheFileAndKeepsTheValues(): void
    {
        $subject = $this->buildSubject(self::DATA_PATH);
        self::assertTrue($subject->isWritable($this->site()));
        self::assertSame(SiteDataSettings::tree(self::EXISTING_VALUES), $this->readDataFile());

        $subject->write($this->site(), ['status' => 'inactive']);
        self::assertTrue($subject->isWritable($this->site()));

        self::assertSame(SiteDataSettings::tree(array_merge(self::EXISTING_VALUES, ['status' => 'inactive'])), $this->readDataFile());
    }

    #[Test]
    public function theStorageReadsAValueOnTheTopLevelUntilTheUpgradeWizardRan(): void
    {
        $this->get(SiteWriter::class)->writeSettings(self::SITE, SiteDataSettings::tree(['status' => 'active'], [
            'trackingCode' => '<script>legacy()</script>',
            'status' => 'cancelled',
        ]));
        $this->get(CacheManager::class)->getCache('core')->flush();
        $subject = $this->buildSubject('');

        self::assertSame('<script>legacy()</script>', $subject->get($this->site(), 'trackingCode'));
        self::assertSame('active', $subject->get($this->site(), 'status'), 'The value of the tree has priority');
    }

    #[Test]
    public function withSeparateFileTheFirstWriteCopiesTheValuesOfTheTreeAndOfTheTopLevel(): void
    {
        $this->get(SiteWriter::class)->writeSettings(self::SITE, SiteDataSettings::tree(['status' => 'active'], [
            'trackingCode' => '<script>legacy()</script>',
            'status' => 'cancelled',
            'otherExtension' => ['setting' => 'keep-me'],
        ]));

        $this->buildSubject(self::DATA_PATH)->write($this->site(), ['apiKeyId' => 'key-1']);

        self::assertSame(
            SiteDataSettings::tree(['status' => 'active', 'trackingCode' => '<script>legacy()</script>', 'apiKeyId' => 'key-1']),
            $this->readDataFile(),
            'The value of the tree has priority'
        );
    }

    #[Test]
    public function anEmptyValueInTheTreeDoesNotHideAValueOnTheTopLevel(): void
    {
        $this->get(SiteWriter::class)->writeSettings(self::SITE, SiteDataSettings::tree(['status' => ''], ['status' => 'active']));

        $this->buildSubject(self::DATA_PATH)->write($this->site(), ['apiKeyId' => 'key-1']);
        $this->buildSubject('')->write($this->site(), ['apiKeyId' => 'key-1']);

        self::assertSame(SiteDataSettings::tree(['status' => 'active', 'apiKeyId' => 'key-1']), $this->readDataFile());
        self::assertSame(SiteDataSettings::tree(['status' => 'active', 'apiKeyId' => 'key-1']), Yaml::parseFile($this->settingsFileName));
    }

    #[Test]
    public function withoutConfigurationAWriteMovesTheValuesOfTheTopLevelIntoTheTree(): void
    {
        $this->get(SiteWriter::class)->writeSettings(self::SITE, SiteDataSettings::tree(['status' => 'active'], [
            'trackingCode' => '<script>legacy()</script>',
            'status' => 'cancelled',
            'otherExtension' => ['setting' => 'keep-me'],
        ]));

        $this->buildSubject('')->write($this->site(), ['apiKeyId' => 'key-1']);

        self::assertSame(
            SiteDataSettings::tree(
                ['status' => 'active', 'trackingCode' => '<script>legacy()</script>', 'apiKeyId' => 'key-1'],
                ['otherExtension' => ['setting' => 'keep-me']]
            ),
            Yaml::parseFile($this->settingsFileName)
        );
    }

    #[Test]
    public function withoutConfigurationTheStorageReadsAndReplacesAValueInTheMapFormat(): void
    {
        $this->get(SiteWriter::class)->writeSettings(self::SITE, [
            'plugin.tx_analytics.settings.status' => 'cancelled',
            'plugin.tx_analytics.settings.websiteId' => 'map-website-id',
        ]);
        $subject = $this->buildSubject('');
        self::assertSame(['websiteId' => 'map-website-id', 'status' => 'cancelled'], $subject->loadPersisted($this->site()));

        $subject->write($this->site(), ['status' => 'active']);

        self::assertSame(
            SiteDataSettings::tree(['status' => 'active'], ['plugin.tx_analytics.settings.websiteId' => 'map-website-id']),
            Yaml::parseFile($this->settingsFileName)
        );
    }

    #[Test]
    public function withSeparateFileTheStorageIsNotWritableWhenTheDirectoryIsABrokenSymlink(): void
    {
        symlink(Environment::getProjectPath() . '/missing-shared-directory', $this->dataDirectory());

        self::assertFalse($this->buildSubject(self::DATA_PATH)->isWritable($this->site()));
    }

    #[Test]
    public function anAbsolutePathIsUsedAsItIs(): void
    {
        $directory = $this->dataDirectory();
        $subject = $this->buildSubject($directory);

        $subject->write($this->site(), ['status' => 'active']);

        self::assertFileExists($directory . '/main.yaml');
    }

    /**
     * @return array<string, mixed>
     */
    private function readDataFile(): array
    {
        $data = Yaml::parseFile($this->dataDirectory() . '/main.yaml');
        self::assertIsArray($data);
        return $data;
    }

    private function writeDataFile(string $content): string
    {
        $directory = $this->dataDirectory();
        GeneralUtility::mkdir_deep($directory);
        file_put_contents($directory . '/main.yaml', $content);
        return $directory . '/main.yaml';
    }

    private function skipAsRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores file permissions');
        }
    }

    private function buildSubject(string $siteDataPath, ?LockFactory $lockFactory = null): SiteDataStorage
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['siteDataPath'] = $siteDataPath;
        return new SiteDataStorage(
            new SiteDataConfiguration(new ExtensionConfiguration()),
            $this->get(SiteSettingsService::class),
            $this->get(SiteSettingsFactory::class),
            $lockFactory ?? $this->get(LockFactory::class),
            new NullLogger(),
            $this->get(CacheManager::class)->getCache('runtime'),
        );
    }

    private function site(): Site
    {
        return $this->get(SiteFinder::class)->getSiteByIdentifier(self::SITE);
    }

    private function dataDirectory(): string
    {
        return Environment::getProjectPath() . '/' . self::DATA_PATH;
    }

    private function dataLocation(string $file): string
    {
        return substr($this->dataDirectory(), strlen(Environment::getProjectPath()) + 1) . '/' . $file;
    }
}
