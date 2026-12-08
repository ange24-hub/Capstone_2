<?php

namespace Tests\Unit;

use App\Services\SmallCountForecast;
use PHPUnit\Framework\TestCase;

class SmallCountForecastTest extends TestCase
{
    public function test_zero_and_constant_counts_have_finite_predictions(): void
    {
        $model = new SmallCountForecast;
        foreach (['median', 'poisson_median', 'croston01'] as $method) {
            $this->assertEquals(0, $model->predict([0, 0, 0, 0], $method));
            $this->assertEqualsWithDelta(2, $model->predict([2, 2, 2, 2], $method), 1e-9);
        }
    }

    public function test_croston_includes_leading_and_intervening_zero_periods(): void
    {
        $model = new SmallCountForecast;
        // First arrival size=4, interval=2; second size=8, interval=3.
        // Updated size=4.4, updated interval=2.1. Trailing zero does not add a fictitious event.
        $this->assertEqualsWithDelta(4.4 / 2.1, $model->predict([0, 4, 0, 0, 8, 0], 'croston01'), 1e-9);
    }

    public function test_poisson_median_is_the_first_count_with_at_least_half_probability(): void
    {
        $model = new SmallCountForecast;
        $this->assertSame(0.0, $model->predict([0, 0, 0, 1], 'poisson_median'));
        $this->assertSame(1.0, $model->predict([0, 1, 1, 1], 'poisson_median'));
        $this->assertSame(1.5, $model->predict([7, 0, 1, 2], 'median'));
    }

    public function test_unknown_counts_are_rejected_instead_of_becoming_zero(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SmallCountForecast)->predict([0, null, 1], 'croston01');
    }
}
