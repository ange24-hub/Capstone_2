<?php

namespace App\Services;

/** Native PHP damped Holt trial; no external runtime or automatic model promotion. */
class DampedTrendForecast
{
    public function forecast(array $counts, float $alpha, float $beta, float $phi, int $horizon = 3): array
    {
        $this->validateCounts($counts);
        if ($alpha <= 0 || $alpha > 1 || $beta < 0 || $beta > 1 || $phi <= 0 || $phi > 1 || $horizon < 1 || $horizon > 12) {
            throw new \InvalidArgumentException('Invalid smoothing parameters or horizon.');
        }
        // Fixed initialization, refitted separately at every historical origin.
        $counts = array_values($counts);
        $level = (float) $counts[0];
        $trend = 0.0;
        foreach (array_slice($counts, 1) as $count) {
            $previous = $level;
            $level = $alpha * $count + (1 - $alpha) * ($level + $phi * $trend);
            $trend = $beta * ($level - $previous) + (1 - $beta) * $phi * $trend;
        }
        $sum = 0.0;
        $predictions = [];
        for ($step = 1; $step <= $horizon; $step++) {
            $sum += $phi ** $step;
            $prediction = max(0.0, $level + $sum * $trend);
            if (! is_finite($prediction)) throw new \InvalidArgumentException('Non-finite prediction.');
            $predictions[] = $prediction;
        }
        return $predictions;
    }

    /** Complete consecutive monthly counts; the caller must verify dates and provenance. */
    public function evaluate(array $counts): array
    {
        $this->validateCounts($counts);
        if (count($counts) < 12) throw new \InvalidArgumentException('At least nine training and three test months are required.');
        $counts = array_values($counts);
        $training = array_slice($counts, 0, -3);
        $ranking = [];
        foreach ([.2, .5, .8] as $alpha) foreach ([.1, .3] as $beta) foreach ([.8, .98] as $phi) {
            $validation = [];
            for ($size = 6; $size <= count($training) - 3; $size++) {
                $forecasts = $this->forecast(array_slice($training, 0, $size), $alpha, $beta, $phi);
                foreach ($forecasts as $step => $prediction) $validation[] = ['actual' => $training[$size + $step], 'predicted' => $prediction];
            }
            $ranking[] = ['parameters' => compact('alpha', 'beta', 'phi'), 'metrics' => $this->metrics($validation)];
        }
        usort($ranking, fn ($a, $b) => ($a['metrics']['mae'] <=> $b['metrics']['mae'])
            ?: ($a['metrics']['rmse'] <=> $b['metrics']['rmse'])
            ?: strcmp(json_encode($a['parameters']), json_encode($b['parameters'])));
        $selected = $ranking[0];
        $p = $selected['parameters'];
        // All predictions are frozen before reading or scoring held-out counts.
        $predictions = $this->forecast($training, $p['alpha'], $p['beta'], $p['phi']);
        $tests = [];
        foreach (array_slice($counts, -3) as $step => $actual) $tests[] = ['actual' => $actual,
            'predicted' => $predictions[$step], 'absolute_error' => abs($actual - $predictions[$step])];
        return ['protocol' => 'native_php_damped_holt_training_cv_fixed_origin_trial_v1',
            'runtime' => 'native_php', 'method' => 'Damped Holt trend', 'initialization' => 'First count level; zero initial trend.',
            'training_months' => count($training), 'validation_origins' => count($training) - 8,
            'ranking' => $ranking, 'selected' => $selected, 'test_results' => $tests,
            'metrics' => $this->metrics($tests), 'promoted' => false,
            'note' => 'Retrospective trial on previously inspected history; unseen future months are needed for independent validation.'];
    }

    private function validateCounts(array $counts): void
    {
        if (! $counts || array_filter($counts, fn ($count) => ! is_int($count) || $count < 0)) {
            throw new \InvalidArgumentException('Complete nonnegative integer monthly counts are required.');
        }
    }

    private function metrics(array $rows): array
    {
        $errors = array_column($rows, 'absolute_error');
        if (! $errors) $errors = array_map(fn ($row) => abs($row['actual'] - $row['predicted']), $rows);
        $positive = array_filter($rows, fn ($row) => $row['actual'] > 0);
        return ['mae' => array_sum($errors) / count($rows),
            'rmse' => sqrt(array_sum(array_map(fn ($error) => $error ** 2, $errors)) / count($rows)),
            'mape' => $positive ? array_sum(array_map(fn ($row) => abs($row['actual'] - $row['predicted']) / $row['actual'] * 100, $positive)) / count($positive) : null,
            'evaluated_months' => count($rows), 'mape_months' => count($positive), 'zero_actual_months' => count($rows) - count($positive)];
    }
}
