<?php

namespace App\Services;

/** Native PHP AR(1) trial with a fixed lag and stationary least-squares coefficient. */
class AutoregressiveForecast
{
    public function forecast(array $counts, int $horizon = 3): array
    {
        if ($horizon < 1 || $horizon > 12) throw new \InvalidArgumentException('Use a horizon from one to twelve months.');
        $fit = $this->fit($counts);
        $previous = (float) end($counts);
        $predictions = [];
        for ($step = 0; $step < $horizon; $step++) {
            $previous = max(0.0, $fit['intercept'] + $fit['phi'] * $previous);
            if (! is_finite($previous)) throw new \InvalidArgumentException('Non-finite prediction.');
            $predictions[] = $previous;
        }
        return $predictions;
    }

    public function evaluate(array $counts): array
    {
        $this->validate($counts);
        if (count($counts) < 12) throw new \InvalidArgumentException('At least nine training and three test months are required.');
        $counts = array_values($counts);
        $training = array_slice($counts, 0, -3);
        $validation = [];
        for ($size = 6; $size <= count($training) - 3; $size++) {
            $predictions = $this->forecast(array_slice($training, 0, $size));
            foreach ($predictions as $step => $prediction) $validation[] = ['actual' => $training[$size + $step], 'predicted' => $prediction];
        }
        // Fixed order=1; coefficients and all forecasts are frozen before scoring the test counts.
        $parameters = $this->fit($training);
        $predictions = $this->forecast($training);
        $tests = [];
        foreach (array_slice($counts, -3) as $step => $actual) $tests[] = ['actual' => $actual,
            'predicted' => $predictions[$step], 'absolute_error' => abs($actual - $predictions[$step])];
        $metrics = $this->metrics($tests);
        return ['protocol' => 'native_php_ar1_constrained_ols_fixed_origin_trial_v1',
            'runtime' => 'native_php', 'method' => 'AR(1) autoregression', 'order' => 1,
            'parameters' => $parameters, 'phi_bounds' => [-.99, .99],
            'training_months' => count($training), 'validation_origins' => count($training) - 8,
            'validation_metrics' => $this->metrics($validation), 'test_results' => $tests, 'metrics' => $metrics,
            'mape_score' => $metrics['mape'] === null ? null : 100 - $metrics['mape'],
            'promoted' => false, 'verified_movement_accuracy' => false,
            'note' => 'Retrospective development on previously inspected test months. Lag and coefficient bounds are fixed; future unseen months are needed for independent validation.'];
    }

    private function fit(array $counts): array
    {
        $this->validate($counts);
        $counts = array_values($counts);
        $previous = array_slice($counts, 0, -1);
        $next = array_slice($counts, 1);
        $meanPrevious = array_sum($previous) / count($previous);
        $meanNext = array_sum($next) / count($next);
        $covariance = $variance = 0.0;
        foreach ($previous as $index => $count) {
            $covariance += ($count - $meanPrevious) * ($next[$index] - $meanNext);
            $variance += ($count - $meanPrevious) ** 2;
        }
        // Constrained conditional least squares. A constant history uses its mean directly.
        $phi = $variance > 0 ? max(-.99, min(.99, $covariance / $variance)) : 0.0;
        $intercept = $meanNext - $phi * $meanPrevious;
        if (! is_finite($intercept) || ! is_finite($phi)) throw new \InvalidArgumentException('Non-finite coefficient.');
        return ['intercept' => $intercept, 'phi' => $phi];
    }

    private function validate(array $counts): void
    {
        if (count($counts) < 3 || array_filter($counts, fn ($value) => ! is_int($value) || $value < 0)) {
            throw new \InvalidArgumentException('At least three complete nonnegative integer counts are required.');
        }
    }

    private function metrics(array $rows): array
    {
        $errors = array_map(fn ($row) => abs($row['actual'] - $row['predicted']), $rows);
        $positive = array_filter($rows, fn ($row) => $row['actual'] > 0);
        return ['mae' => array_sum($errors) / count($rows),
            'rmse' => sqrt(array_sum(array_map(fn ($error) => $error ** 2, $errors)) / count($rows)),
            'mape' => $positive ? array_sum(array_map(fn ($row) => abs($row['actual'] - $row['predicted']) / $row['actual'] * 100, $positive)) / count($positive) : null,
            'evaluated_months' => count($rows), 'mape_months' => count($positive), 'zero_actual_months' => count($rows) - count($positive)];
    }
}
