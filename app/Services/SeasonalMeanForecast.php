<?php

namespace App\Services;

/** Fixed equal-weight forecast combination, implemented entirely in PHP. */
class SeasonalMeanForecast
{
    public function predict(array $counts, int $horizon = 1): float
    {
        $counts = array_values($counts);
        // Also validates complete nonnegative integers, twelve-month history and horizon.
        $seasonal = (new SeasonalNaiveForecast)->predict($counts, $horizon);
        $baseline = $this->baseline($counts);
        return .5 * $seasonal + .5 * $baseline;
    }

    /** The caller verifies dates and source coverage; the final three values are held out. */
    public function evaluate(array $counts): array
    {
        if (count($counts) < 18) throw new \InvalidArgumentException('At least fifteen training and three test months are required.');
        $counts = array_values($counts);
        $training = array_slice($counts, 0, -3);
        $this->predict($training); // Validate training before the rolling-origin check.
        $validation = $meanValidation = $seasonalValidation = [];
        for ($size = 12; $size <= count($training) - 3; $size++) {
            $prefix = array_slice($training, 0, $size);
            for ($step = 0; $step < 3; $step++) {
                $actual = $training[$size + $step];
                $validation[] = ['actual' => $actual, 'predicted' => $this->predict($prefix, $step + 1)];
                $meanValidation[] = ['actual' => $actual, 'predicted' => array_sum($prefix) / count($prefix)];
                $seasonalValidation[] = ['actual' => $actual, 'predicted' => (new SeasonalNaiveForecast)->predict($prefix, $step + 1)];
            }
        }
        // Freeze all forecasts from training only, before reading any held-out outcome.
        $predictions = array_map(fn ($horizon) => $this->predict($training, $horizon), [1, 2, 3]);
        $tests = [];
        foreach (array_slice($counts, -3) as $step => $actual) {
            if (! is_int($actual) || $actual < 0) throw new \InvalidArgumentException('Test counts must be known nonnegative integers.');
            $tests[] = ['actual' => $actual, 'predicted' => $predictions[$step],
                'absolute_error' => abs($actual - $predictions[$step])];
        }
        $metrics = $this->metrics($tests);
        return array_merge(['protocol' => 'native_php_seasonal_mean_equal_weights_fixed_origin_trial_v1',
            'runtime' => 'native_php', 'method' => 'Equal-weight seasonal and historical mean',
            'weights' => ['seasonal' => .5, 'historical_mean' => .5], 'weights_tuned' => false,
            'training_months' => count($training), 'validation_origins' => count($training) - 14,
            'validation_metrics' => $this->metrics($validation),
            'mean_validation_metrics' => $this->metrics($meanValidation),
            'seasonal_validation_metrics' => $this->metrics($seasonalValidation),
            'test_results' => $tests, 'metrics' => $metrics,
            'mape_score' => $metrics['mape'] === null ? null : 100 - $metrics['mape'],
            'promoted' => false, 'verified_movement_accuracy' => false,
            'note' => 'Retrospective trial on previously inspected data. Equal weights are fixed; future unseen months are needed for independent validation.'], $this->metadata());
    }

    protected function baseline(array $counts): float
    {
        return array_sum($counts) / count($counts);
    }

    protected function metadata(): array
    {
        return [];
    }

    private function metrics(array $rows): array
    {
        $errors = array_map(fn ($row) => abs($row['actual'] - $row['predicted']), $rows);
        $positive = array_filter($rows, fn ($row) => $row['actual'] > 0);
        return ['mae' => array_sum($errors) / count($rows),
            'rmse' => sqrt(array_sum(array_map(fn ($error) => $error ** 2, $errors)) / count($rows)),
            'mape' => $positive ? array_sum(array_map(fn ($row) => abs($row['actual'] - $row['predicted']) / $row['actual'] * 100, $positive)) / count($positive) : null,
            'evaluated_months' => count($rows), 'mape_months' => count($positive),
            'zero_actual_months' => count($rows) - count($positive)];
    }
}
