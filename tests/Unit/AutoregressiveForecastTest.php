<?php

namespace Tests\Unit;

use App\Services\AutoregressiveForecast;
use PHPUnit\Framework\TestCase;

class AutoregressiveForecastTest extends TestCase
{
    public function test_recursion_matches_known_ar_coefficients(): void
    {
        // Pairs (2,4) and (4,3) imply intercept=5, phi=-.5.
        $this->assertSame([3.5, 3.25, 3.375], (new AutoregressiveForecast)->forecast([2, 4, 3]));
    }

    public function test_test_outcomes_never_change_fitted_coefficients_or_forecasts(): void
    {
        $model = new AutoregressiveForecast;
        $counts = [0, 1, 7, 0, 3, 0, 1, 3, 0, 2, 4, 7, 0, 2, 0, 0, 11, 1];
        $before = $model->evaluate($counts);
        $after = $model->evaluate(array_merge(array_slice($counts, 0, -3), [100, 200, 300]));
        $this->assertSame($before['parameters'], $after['parameters']);
        $this->assertSame($before['validation_metrics'], $after['validation_metrics']);
        $this->assertSame(array_column($before['test_results'], 'predicted'), array_column($after['test_results'], 'predicted'));
        $this->assertNotSame($before['metrics'], $after['metrics']);
        $this->assertSame(21, $before['validation_metrics']['evaluated_months']);
        $this->assertSame(1, $before['metrics']['zero_actual_months']);
        $this->assertFalse($before['promoted']);
    }

    public function test_constant_and_zero_history_do_not_divide_by_zero(): void
    {
        $model = new AutoregressiveForecast;
        $this->assertSame([2.0, 2.0, 2.0], $model->forecast([2, 2, 2, 2]));
        $zero = $model->evaluate(array_fill(0, 18, 0));
        $this->assertEquals(0, $zero['metrics']['mae']);
        $this->assertNull($zero['mape_score']);
        $this->assertSame(3, $zero['metrics']['zero_actual_months']);
    }

    public function test_unknown_test_counts_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new AutoregressiveForecast)->evaluate(array_merge(array_fill(0, 15, 1), [0, null, 1]));
    }
}
