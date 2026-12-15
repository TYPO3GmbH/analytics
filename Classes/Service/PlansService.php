<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

readonly class PlansService implements PlansServiceInterface
{
    private const PLANS_WITH_OWN_DASHBOARDS = ['Advanced', 'Pro'];

    // GA4 counts only visitors with consent. The analytics also count the visitors without consent: about 30 % more.
    private const GA4_CONSENTLESS_FACTOR = 1.3;
    private const CREDITS_PER_GA4_PAGE_VIEW = 2.5;
    private const CREDITS_PER_GA4_VISITOR = 3.8;

    public function __construct(
        private FrontendInterface $cache,
        private AnalyticsApiClientInterface $apiClient,
    ) {
    }

    public function getPlans(string $intpId): array
    {
        $cacheKey = 'plans_' . sha1($intpId);

        if ($this->cache->has($cacheKey)) {
            /** @var list<array{name: string, displayName: string, touchpoints: int, touchpointsFormatted: string, ga4PageViews: int|null, ga4Visitors: int|null, isFree: bool, isTrial: bool, currency: string, monthlyPrice: float|null, yearlyPrice: float|null, monthlyEquiv: float|null, hasOwnDashboards: bool}> $cached */
            $cached = $this->cache->get($cacheKey);
            return $cached;
        }

        try {
            $packages = $this->apiClient->fetchPlans($intpId);
        } catch (\Throwable) {
            return [];
        }

        $plans = $this->buildPlans($packages);
        $this->cache->set($cacheKey, $plans);

        return $plans;
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @return list<array{name: string, displayName: string, touchpoints: int, touchpointsFormatted: string, ga4PageViews: int|null, ga4Visitors: int|null, isFree: bool, isTrial: bool, currency: string, monthlyPrice: float|null, yearlyPrice: float|null, monthlyEquiv: float|null, hasOwnDashboards: bool}>
     */
    private function buildPlans(array $packages): array
    {
        $grouped = [];

        foreach ($packages as $package) {
            $name = (string)($package['name'] ?? '');
            if ($name === '') {
                continue;
            }

            // The API returns a "Free" default plan with touchpoints=0 that we never want to display.
            if ((int)($package['touchpoints'] ?? 0) === 0) {
                continue;
            }

            // Normalize API typo "monhtly" → "monthly"
            $period = strtolower((string)($package['period'] ?? ''));
            if (str_starts_with($period, 'mon')) {
                $period = 'monthly';
            }

            $price = (float)($package['price'] ?? 0);
            $touchpoints = (int)($package['touchpoints'] ?? 0);
            $currency = (string)($package['currency'] ?? 'EUR');

            if (!isset($grouped[$name])) {
                $grouped[$name] = [
                    'touchpoints' => $touchpoints,
                    'currency' => $currency,
                    'monthlyPrice' => null,
                    'yearlyPrice' => null,
                ];
            }

            if ($period === 'monthly') {
                $grouped[$name]['monthlyPrice'] = $price;
            } elseif ($period === 'yearly') {
                $grouped[$name]['yearlyPrice'] = $price;
            }
        }

        $plans = [];

        foreach ($grouped as $name => $data) {
            $plans[] = $this->preparePlan($name, $data);
        }

        usort($plans, static function (array $a, array $b): int {
            $ta = $a['isTrial'] ? PHP_INT_MIN : ($a['touchpoints'] < 0 ? PHP_INT_MAX : $a['touchpoints']);
            $tb = $b['isTrial'] ? PHP_INT_MIN : ($b['touchpoints'] < 0 ? PHP_INT_MAX : $b['touchpoints']);
            return $ta <=> $tb;
        });

        return $plans;
    }

    /**
     * @param array{touchpoints: int, currency: string, monthlyPrice: float|null, yearlyPrice: float|null} $data
     * @return array{name: string, displayName: string, touchpoints: int, touchpointsFormatted: string, ga4PageViews: int|null, ga4Visitors: int|null, isFree: bool, isTrial: bool, currency: string, monthlyPrice: float|null, yearlyPrice: float|null, monthlyEquiv: float|null, hasOwnDashboards: bool}
     */
    private function preparePlan(string $name, array $data): array
    {
        $monthlyPrice = $data['monthlyPrice'];
        $yearlyPrice = $data['yearlyPrice'];

        return [
            'name' => $name,
            'displayName' => $name === 'unlimited_free_trial' ? 'Free Trial' : $name,
            'touchpoints' => $data['touchpoints'],
            'touchpointsFormatted' => $this->formatTouchpoints($data['touchpoints']),
            'ga4PageViews' => $this->estimateGa4Volume($data['touchpoints'], self::CREDITS_PER_GA4_PAGE_VIEW),
            'ga4Visitors' => $this->estimateGa4Volume($data['touchpoints'], self::CREDITS_PER_GA4_VISITOR),
            'isFree' => $monthlyPrice === null || $monthlyPrice <= 0.0,
            'isTrial' => $name === 'unlimited_free_trial',
            'currency' => $data['currency'],
            'monthlyPrice' => $monthlyPrice,
            'yearlyPrice' => $yearlyPrice,
            'monthlyEquiv' => $yearlyPrice !== null ? $yearlyPrice / 12 : null,
            'hasOwnDashboards' => in_array($name, self::PLANS_WITH_OWN_DASHBOARDS, true),
        ];
    }

    /**
     * The monthly GA4 volume that the credits of a plan cover, rounded to two significant digits.
     */
    private function estimateGa4Volume(int $touchpoints, float $creditsPerUnit): ?int
    {
        if ($touchpoints <= 0) {
            return null;
        }
        $volume = $touchpoints / (self::GA4_CONSENTLESS_FACTOR * $creditsPerUnit);
        if ($volume < 1) {
            return null;
        }
        $step = 10 ** max(0, (int)floor(log10($volume)) - 1);
        return (int)(round($volume / $step) * $step);
    }

    private function formatTouchpoints(int $touchpoints): string
    {
        if ($touchpoints < 0) {
            return '∞';
        }
        return number_format($touchpoints, 0, ',', '.');
    }
}
