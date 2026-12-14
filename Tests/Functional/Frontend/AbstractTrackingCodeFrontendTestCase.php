<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Frontend;

use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Yaml\Yaml;
use T3G\Analytics\Service\AnalyticsStatusServiceInterface;
use T3G\Analytics\Tests\Fixtures\SiteDataSettings;
use T3G\Analytics\Tests\Fixtures\TrackingCode;
use T3G\Analytics\Tests\Functional\Bootstrap\FunctionalTestCase;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;

/**
 * A frontend request boots TYPO3 again, so set the configuration in $configurationToUseInTestInstance.
 */
abstract class AbstractTrackingCodeFrontendTestCase extends FunctionalTestCase
{
    protected const SITE = 'main';
    protected const DATA_PATH = 'analytics-data';

    protected array $coreExtensionsToLoad = [
        'core',
        'backend',
        'dashboard',
        'frontend',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/pages.csv');
        $this->setUpFrontendRootPage(1, ['EXT:analytics/Tests/Functional/Frontend/Fixtures/page.typoscript']);
        $this->get(SiteWriter::class)->write(self::SITE, [
            'rootPageId' => 1,
            'base' => 'https://example.com/',
            'dependencies' => ['t3g/analytics'],
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => true],
            ],
        ]);
        // Remove data of the previous test.
        @unlink(Environment::getConfigPath() . '/sites/' . self::SITE . '/settings.yaml');
        GeneralUtility::rmdir($this->dataDirectory(), true);
        $this->flushSiteSettingsCache();
    }

    /**
     * @param array<string, string> $settings
     */
    protected function writeSettingsYaml(array $settings): void
    {
        $this->get(SiteWriter::class)->writeSettings(self::SITE, SiteDataSettings::tree($settings));
        $this->flushSiteSettingsCache();
    }

    /**
     * SiteWriter does not flush the cached site settings.
     */
    private function flushSiteSettingsCache(): void
    {
        $this->get(CacheManager::class)->getCache('core')->flush();
    }

    /**
     * @param array<string, string> $data
     */
    protected function writeSiteDataFile(array $data): void
    {
        $directory = $this->dataDirectory();
        GeneralUtility::mkdir_deep($directory);
        file_put_contents($directory . '/' . self::SITE . '.yaml', Yaml::dump(SiteDataSettings::tree($data), 99, 2));
    }

    protected function fetchResponse(): ResponseInterface
    {
        $response = $this->executeFrontendSubRequest(new InternalRequest('https://example.com/'));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Hello', (string)$response->getBody(), 'The page must render');
        return $response;
    }

    protected function fetchPage(): string
    {
        return (string)$this->fetchResponse()->getBody();
    }

    protected static function assertPageContainsTheTrackingCode(string $html): void
    {
        self::assertMatchesRegularExpression('#<script(?: nonce="[^"]+")?>' . preg_quote(TrackingCode::LOADER, '#') . '</script>#', $html);
    }

    protected static function assertPageDoesNotContainTheTrackingCode(string $html): void
    {
        self::assertStringNotContainsString(TrackingCode::LOADER, $html);
    }

    protected function dataDirectory(): string
    {
        return Environment::getProjectPath() . '/' . self::DATA_PATH;
    }

    protected function syncStatus(string $status): void
    {
        $site = $this->get(SiteFinder::class)->getSiteByIdentifier(self::SITE);
        $this->get(AnalyticsStatusServiceInterface::class)->syncSiteSettingsFromStatus($site, [
            'status' => $status,
            'maxPrivacyModeTrackingCode' => TrackingCode::HTML,
        ]);
    }
}
