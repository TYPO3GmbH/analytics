<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

interface PlansServiceInterface
{
    /**
     * @return list<array{
     *   name: string,
     *   displayName: string,
     *   touchpoints: int,
     *   touchpointsFormatted: string,
     *   ga4PageViews: int|null,
     *   ga4Visitors: int|null,
     *   isFree: bool,
     *   isTrial: bool,
     *   currency: string,
     *   monthlyPrice: float|null,
     *   yearlyPrice: float|null,
     *   monthlyEquiv: float|null,
     *   hasOwnDashboards: bool,
     * }>
     */
    public function getPlans(string $intpId): array;
}
