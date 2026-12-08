<?php

declare(strict_types=1);

namespace T3G\Analytics\Tests\Functional\Frontend;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use T3G\Analytics\Configuration\ApiConfiguration;
use T3G\Analytics\Tests\Fixtures\TrackingCode;

final class TrackingCodeFrontendWithContentSecurityPolicyTest extends AbstractTrackingCodeFrontendTestCase
{
    private const ADDITIONAL_ORIGIN = 'https://dashboard.additional.example.com';
    private const INSECURE_ORIGIN = 'http://dashboard.insecure.example.com';
    private const UPPERCASE_ORIGIN = 'https://Dashboard.Uppercase.example.com';

    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'features' => [
                'security.frontend.enforceContentSecurityPolicy' => true,
            ],
        ],
        'EXTENSIONS' => [
            'analytics' => [
                'additionalFrameSrc' => self::ADDITIONAL_ORIGIN . ',' . self::INSECURE_ORIGIN . ',' . self::UPPERCASE_ORIGIN,
            ],
        ],
    ];

    #[Test]
    public function theCspHeaderContainsTheNonceOfTheTrackingCode(): void
    {
        $this->writeSettingsYaml(['trackingCode' => TrackingCode::HTML, 'status' => 'active']);

        $response = $this->fetchResponse();

        self::assertSame(1, preg_match('#<script nonce="([^"]+)">' . preg_quote(TrackingCode::LOADER, '#') . '</script>#', (string)$response->getBody(), $matches));
        self::assertMatchesRegularExpression(
            '#(^|;)\s*script-src [^;]*\'nonce-' . preg_quote($matches[1], '#') . '\'#',
            $response->getHeaderLine('Content-Security-Policy')
        );
    }

    public static function directiveDataProvider(): \Generator
    {
        yield 'script-src' => ['script-src'];
        yield 'style-src' => ['style-src'];
        yield 'connect-src' => ['connect-src'];
    }

    #[Test]
    #[DataProvider('directiveDataProvider')]
    public function theCspHeaderAllowsTheDashboardHosts(string $directive): void
    {
        $csp = $this->fetchResponse()->getHeaderLine('Content-Security-Policy');

        self::assertMatchesRegularExpression('#(^|;)\s*' . $directive . ' [^;]*' . preg_quote(ApiConfiguration::DASHBOARD_ORIGIN, '#') . '#', $csp);
        self::assertMatchesRegularExpression('#(^|;)\s*' . $directive . ' [^;]*' . preg_quote(self::ADDITIONAL_ORIGIN, '#') . '#', $csp);
        self::assertStringNotContainsString(self::INSECURE_ORIGIN, $csp);
        self::assertStringNotContainsStringIgnoringCase(self::UPPERCASE_ORIGIN, $csp);
    }

    #[Test]
    public function theCspHeaderDoesNotAllowTheDashboardHostsForImages(): void
    {
        $csp = $this->fetchResponse()->getHeaderLine('Content-Security-Policy');

        self::assertDoesNotMatchRegularExpression('#(^|;)\s*img-src [^;]*' . preg_quote(ApiConfiguration::DASHBOARD_ORIGIN, '#') . '#', $csp);
        self::assertDoesNotMatchRegularExpression('#(^|;)\s*img-src [^;]*' . preg_quote(self::ADDITIONAL_ORIGIN, '#') . '#', $csp);
    }
}
