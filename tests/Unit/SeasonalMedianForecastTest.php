<?php

namespace Tests\Unit;

use App\Services\{SeasonalMeanForecast, SeasonalMedianForecast};
use PHPUnit\Framework\TestCase;

class SeasonalMedianForecastTest extends TestCase
{
    public function test_median_component_is_distinct_from_mean_on_skewed_counts(): void
    {
        $counts = array_merge(array_fill(0, 11, 0), [12]);
        $model = new SeasonalMedianForecast;
        $this->assertSame(0.0, $model->predict($counts, 1));
        $this->assertSame(6.0, $model->predict($counts, 12));
        $this->assertSame(.5, (new SeasonalMeanForecast)->predict($counts, 1));
    }

    public function test_held_out_outcomes_never_change_median_weights_or_predictions(): void
    {
        $counts = [0, 1, 7, 0, 3, 0, 1, 3, 0, 2, 4, 7, 0, 2, 0, 0, 11, 1];
        $model = new SeasonalMedianForecast;
        $first = $model->evaluate($counts);
        $changed = $model->evaluate(array_merge(array_slice($counts, 0, 15), [100, 200, 300]));
        $this->assertSame([.5, 2.0, .5], array_column($first['test_results'], 'predicted'));
        $this->assertSame(array_column($first['test_results'], 'predicted'), array_column($changed['test_results'], 'predicted'));
        $this->assertSame($first['validation_metrics'], $changed['validation_metrics']);
        $this->assertSame(['seasonal' => .5, 'historical_median' => .5], $first['weights']);
        $this->assertSame($first['weights'], $changed['weights']);
        $this->assertNotSame($first['metrics'], $changed['metrics']);
        $this->assertEqualsWithDelta(10 / 3, $first['metrics']['mae'], 1e-9);
        $this->assertEqualsWithDelta(65.9090909091, $first['metrics']['mape'], 1e-8);
        $this->assertEqualsWithDelta(23 / 12, $first['validation_metrics']['mae'], 1e-9);
        $this->assertSame(1, $first['validation_origins']);
        $this->assertSame(2, $first['metrics']['mape_months']);
        $this->assertSame(1, $first['metrics']['zero_actual_months']);
        $this->assertSame('native_php', $first['runtime']);
        $this->assertFalse($first['weights_tuned']);
        $this->assertFalse($first['promoted']);
    }

    public function test_zero_outcomes_have_no_percentage_score(): void
    {
        $result = (new SeasonalMedianForecast)->evaluate(array_fill(0, 18, 0));
        $this->assertEquals(0, $result['metrics']['mae']);
        $this->assertNull($result['mape_score']);
        $this->assertSame(3, $result['metrics']['zero_actual_months']);
    }
}
