<?php

namespace App\Services;

/** Statistical forecast combination: seasonal naive plus SES, entirely in native PHP. */
class SeasonalSmoothedForecast
{
    public const ALPHAS = [.1, .3, .5, .8];

    public function predict(array $counts, float $alpha, int $horizon = 1): float
    {
        if (! is_finite($alpha) || $alpha <= 0 || $alpha > 1) throw new \InvalidArgumentException('Alpha must be finite and in (0,1].');
        $counts = array_values($counts);
        $seasonal = (new SeasonalNaiveForecast)->predict($counts, $horizon);
        $level = (float) $counts[0];
        foreach (array_slice($counts, 1) as $count) $level = $alpha * $count + (1 - $alpha) * $level;
        return .5 * $seasonal + .5 * $level;
    }

    /** The caller verifies calendar continuity; the final three values are held out. */
    public function evaluate(array $counts): array
    {
        if (count($counts) < 18 || array_filter($counts, fn ($value) => ! is_int($value) || $value < 0)) {
            throw new \InvalidArgumentException('At least fifteen training and three known nonnegative integer test counts are required.');
        }
        $counts = array_values($counts);
        $training = array_slice($counts, 0, -3);
        $ranking = [];
        foreach (self::ALPHAS as $alpha) {
            $validation = [];
            for ($size = 12; $size <= count($training) - 3; $size++) {
                $prefix = array_slice($training, 0, $size);
                for ($step = 0; $step < 3; $step++) $validation[] = [
                    'actual' => $training[$size + $step], 'predicted' => $this->predict($prefix, $alpha, $step + 1)];
            }
            $ranking[] = ['parameters' => ['alpha' => $alpha], 'metrics' => $this->metrics($validation)];
        }
        usort($ranking, fn ($a, $b) => ($a['metrics']['mae'] <=> $b['metrics']['mae'])
            ?: ($a['metrics']['rmse'] <=> $b['metrics']['rmse']) ?: ($a['parameters']['alpha'] <=> $b['parameters']['alpha']));
        $selected = $ranking[0];
        // Fixed component weights; only earlier training validation selects alpha.
        // Freeze all three forecasts before scoring any held-out outcome.
        $predictions = array_map(fn ($horizon) => $this->predict($training, $selected['parameters']['alpha'], $horizon), [1, 2, 3]);
        $tests = [];
        foreach (array_slice($counts, -3) as $step => $actual) $tests[] = [
            'actual' => $actual, 'predicted' => $predictions[$step], 'absolute_error' => abs($actual - $predictions[$step])];
        $metrics = $this->metrics($tests);
        return ['protocol' => 'native_php_seasonal_ses_training_cv_fixed_origin_trial_v1',
            'runtime' => 'native_php', 'method' => 'Equal-weight Seasonal Naive + Exponential Smoothing',
            'weights' => ['seasonal' => .5, 'ses' => .5], 'weights_tuned' => false,
            'initialization' => 'First observed count as SES level.',
            'alpha_candidates' => self::ALPHAS, 'selected' => $selected, 'ranking' => $ranking,
            'training_months' => count($training), 'validation_origins' => count($training) - 14,
            'validation_metrics' => $selected['metrics'], 'test_results' => $tests, 'metrics' => $metrics,
            'mape_score' => $metrics['mape'] === null ? null : 100 - $metrics['mape'],
            'promoted' => false, 'verified_movement_accuracy' => false,
            'note' => 'Statistical forecasting only. Previously inspected test months make this retrospective development; seasonal validation has few eligible origins. Future unseen months are needed for independent validation.'];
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
