<?php

namespace Tests\Unit;

use App\Services\ThetaForecast;
use PHPUnit\Framework\TestCase;

class ThetaForecastTest extends TestCase
{
    public function test_theta_formula_matches_a_hand_calculated_line(): void
    {
        // [1,2,3]: slope=1, SES(.5)=2.25, finite-sample correction=1.75.
        $this->assertSame([3.125, 3.625, 4.125], (new ThetaForecast)->forecast([1, 2, 3], .5));
    }

    public function test_test_counts_cannot_change_alpha_slope_or_forecasts(): void
    {
        $model = new ThetaForecast;
        $counts = [0, 1, 7, 0, 3, 0, 1, 3, 0, 2, 4, 7, 0, 2, 0, 0, 11, 1];
        $before = $model->evaluate($counts);
        $after = $model->evaluate(array_merge(array_slice($counts, 0, 15), [100, 200, 300]));
        $this->assertSame($before['ranking'], $after['ranking']);
        $this->assertSame($before['selected'], $after['selected']);
        $this->assertSame(array_column($before['test_results'], 'predicted'), array_column($after['test_results'], 'predicted'));
        $this->assertNotSame($before['metrics'], $after['metrics']);
        $this->assertSame(7, $before['validation_origins']);
        $this->assertSame(21, $before['selected']['metrics']['evaluated_months']);
        $this->assertSame(2, $before['metrics']['mape_months']);
        $this->assertSame(1, $before['metrics']['zero_actual_months']);
        $this->assertFalse($before['promoted']);
    }

    public function test_constant_and_zero_counts_have_stable_finite_forecasts(): void
    {
        $model = new ThetaForecast;
        $this->assertSame([2.0, 2.0, 2.0], $model->forecast([2, 2, 2, 2], .3));
        $zero = $model->evaluate(array_fill(0, 18, 0));
        $this->assertEquals(0, $zero['metrics']['mae']);
        $this->assertNull($zero['metrics']['mape']);
        $this->assertNull($zero['mape_score']);
    }

    public function test_unknown_test_counts_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ThetaForecast)->evaluate(array_merge(array_fill(0, 15, 1), [0, null, 1]));
    }

    public function test_alpha_must_be_finite(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ThetaForecast)->forecast([1, 2, 3], NAN);
    }
}
