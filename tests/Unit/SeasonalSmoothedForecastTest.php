<?php

namespace Tests\Unit;

use App\Services\SeasonalSmoothedForecast;
use PHPUnit\Framework\TestCase;

class SeasonalSmoothedForecastTest extends TestCase
{
    public function test_combination_matches_known_seasonal_and_smoothed_values(): void
    {
        $model = new SeasonalSmoothedForecast;
        $this->assertSame(6.5, $model->predict(range(1, 12), 1, 1));
        $this->assertSame(7.5, $model->predict(range(1, 12), 1, 3));
        $counts = array_merge([4], array_fill(0, 11, 0));
        $this->assertSame(2.0009765625, $model->predict($counts, .5, 1));
        $this->assertSame(.0009765625, $model->predict($counts, .5, 2));
    }

    public function test_alpha_and_forecasts_cannot_see_held_out_counts(): void
    {
        $model = new SeasonalSmoothedForecast;
        $counts = [0, 1, 7, 0, 3, 0, 1, 3, 0, 2, 4, 7, 0, 2, 0, 0, 11, 1];
        $before = $model->evaluate($counts);
        $after = $model->evaluate(array_merge(array_slice($counts, 0, 15), [100, 200, 300]));
        $this->assertSame($before['selected'], $after['selected']);
        $this->assertSame($before['ranking'], $after['ranking']);
        $this->assertSame(array_column($before['test_results'], 'predicted'), array_column($after['test_results'], 'predicted'));
        $this->assertNotSame($before['metrics'], $after['metrics']);
        $this->assertCount(4, $before['ranking']);
        $this->assertSame(1, $before['validation_origins']);
        $this->assertSame(3, $before['validation_metrics']['evaluated_months']);
        $this->assertSame(2, $before['metrics']['mape_months']);
        $this->assertSame(1, $before['metrics']['zero_actual_months']);
        $this->assertFalse($before['weights_tuned']);
        $this->assertFalse($before['promoted']);
    }

    public function test_zero_history_is_valid_and_has_no_percentage_score(): void
    {
        $result = (new SeasonalSmoothedForecast)->evaluate(array_fill(0, 18, 0));
        $this->assertEquals(0, $result['metrics']['mae']);
        $this->assertNull($result['mape_score']);
        $this->assertSame(3, $result['metrics']['zero_actual_months']);
    }

    public function test_unknown_test_counts_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SeasonalSmoothedForecast)->evaluate(array_merge(array_fill(0, 15, 0), [0, null, 1]));
    }
}
