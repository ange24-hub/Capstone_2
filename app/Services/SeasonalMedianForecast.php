<?php

namespace App\Services;

/** Fixed statistical combination; shares the same held-out protocol as Seasonal + Mean. */
class SeasonalMedianForecast extends SeasonalMeanForecast
{
    protected function baseline(array $counts): float
    {
        return (new SmallCountForecast)->predict($counts, 'median');
    }

    protected function metadata(): array
    {
        return ['protocol' => 'native_php_seasonal_median_equal_weights_fixed_origin_trial_v1',
            'method' => 'Equal-weight seasonal and historical median',
            'weights' => ['seasonal' => .5, 'historical_median' => .5]];
    }
}
