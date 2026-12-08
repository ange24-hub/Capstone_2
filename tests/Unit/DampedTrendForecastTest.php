<?php

namespace Tests\Unit;

use App\Services\DampedTrendForecast;
use PHPUnit\Framework\TestCase;

class DampedTrendForecastTest extends TestCase
{
    public function test_damped_trend_matches_a_hand_calculated_example(): void
    {
        // Starting level=2/trend=0; after 4, level=3/trend=.5.
        $this->assertEquals([3.4, 3.72, 3.976], (new DampedTrendForecast)->forecast([2, 4], .5, .5, .8));
    }

    public function test_held_out_counts_cannot_affect_parameters_or_forecasts(): void
    {
        $model = new DampedTrendForecast;
        $counts = [0, 1, 7, 0, 3, 0, 1, 3, 0, 2, 4, 7, 0, 2, 0, 0, 11, 1];
        $first = $model->evaluate($counts);
        $changed = $model->evaluate(array_merge(array_slice($counts, 0, -3), [100, 200, 300]));
        $this->assertSame($first['ranking'], $changed['ranking']);
        $this->assertSame($first['selected'], $changed['selected']);
        $this->assertSame(array_column($first['test_results'], 'predicted'), array_column($changed['test_results'], 'predicted'));
        $this->assertNotSame($first['metrics'], $changed['metrics']);
        $this->assertSame(7, $first['validation_origins']);
        $this->assertSame(21, $first['selected']['metrics']['evaluated_months']);
        $this->assertCount(12, $first['ranking']);
        $this->assertFalse($first['promoted']);
    }

    public function test_constant_and_zero_series_remain_stable(): void
    {
        $model = new DampedTrendForecast;
        $this->assertSame([2.0, 2.0, 2.0], $model->forecast([2, 2, 2, 2], .5, .3, .98));
        $result = $model->evaluate(array_fill(0, 18, 0));
        $this->assertSame(0.0, $result['metrics']['mae']);
        $this->assertNull($result['metrics']['mape']);
        $this->assertSame(3, $result['metrics']['zero_actual_months']);
    }

    public function test_unknown_counts_are_not_converted_to_zero(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DampedTrendForecast)->evaluate([0, 1, null]);
    }
}
