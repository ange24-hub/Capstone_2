<?php

namespace Tests\Unit;

use App\Services\SeasonalMeanForecast;
use PHPUnit\Framework\TestCase;

class SeasonalMeanForecastTest extends TestCase
{
    public function test_equal_weights_match_known_component_forecasts(): void
    {
        $model = new SeasonalMeanForecast;
        $this->assertSame(3.75, $model->predict(range(1, 12), 1));
        $this->assertSame(4.75, $model->predict(range(1, 12), 3));
    }

    public function test_frozen_forecasts_and_weights_do_not_depend_on_held_out_counts(): void
    {
        $model = new SeasonalMeanForecast;
        $counts = [0, 1, 7, 0, 3, 0, 1, 3, 0, 2, 4, 7, 0, 2, 0, 0, 11, 1];
        $first = $model->evaluate($counts);
        $changed = $model->evaluate(array_merge(array_slice($counts, 0, 15), [100, 200, 300]));
        $this->assertSame([1.0, 2.5, 1.0], array_column($first['test_results'], 'predicted'));
        $this->assertSame(array_column($first['test_results'], 'predicted'), array_column($changed['test_results'], 'predicted'));
        $this->assertSame($first['weights'], $changed['weights']);
        $this->assertSame($first['validation_metrics'], $changed['validation_metrics']);
        $this->assertNotSame($first['metrics'], $changed['metrics']);
        $this->assertEqualsWithDelta(19 / 6, $first['metrics']['mae'], 1e-9);
        $this->assertEqualsWithDelta(38.6363636364, $first['metrics']['mape'], 1e-8);
        $this->assertSame(1, $first['validation_origins']);
        $this->assertEqualsWithDelta(37 / 18, $first['validation_metrics']['mae'], 1e-9);
        $this->assertSame(1, $first['metrics']['zero_actual_months']);
        $this->assertFalse($first['weights_tuned']);
        $this->assertFalse($first['promoted']);
    }

    public function test_unknown_test_counts_and_insufficient_history_are_rejected(): void
    {
        foreach ([array_fill(0, 17, 0), array_merge(array_fill(0, 15, 0), [0, null, 1])] as $counts) {
            try {
                (new SeasonalMeanForecast)->evaluate($counts);
                $this->fail('Invalid history was accepted.');
            } catch (\InvalidArgumentException $error) {
                $this->assertNotSame('', $error->getMessage());
            }
        }
    }

    public function test_all_zero_outcomes_do_not_produce_a_percentage_score(): void
    {
        $result = (new SeasonalMeanForecast)->evaluate(array_fill(0, 18, 0));
        $this->assertEquals(0, $result['metrics']['mae']);
        $this->assertNull($result['metrics']['mape']);
        $this->assertNull($result['mape_score']);
        $this->assertSame(3, $result['metrics']['zero_actual_months']);
    }
}
