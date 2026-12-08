<?php

namespace App\Services;

/** Non-seasonal Theta(2), fitted and forecast entirely in PHP. */
class ThetaForecast
{
    public const ALPHAS = [.1, .3, .5, .8];

    public function forecast(array $counts, float $alpha, int $horizon = 3): array
    {
        if (count($counts) < 2 || array_filter($counts, fn ($value) => ! is_int($value) || $value < 0)
            || ! is_finite($alpha) || $alpha <= 0 || $alpha > 1 || $horizon < 1 || $horizon > 12) {
            throw new \InvalidArgumentException('Use complete nonnegative counts, alpha in (0,1], and horizon 1–12.');
        }
        $counts = array_values($counts);
        $size = count($counts);
        $meanTime = ($size - 1) / 2;
        $meanCount = array_sum($counts) / $size;
        $covariance = $variance = 0.0;
        foreach ($counts as $time => $count) {
            $covariance += ($time - $meanTime) * ($count - $meanCount);
            $variance += ($time - $meanTime) ** 2;
        }
        $slope = $covariance / $variance;
        $level = (float) $counts[0]; // Explicit fixed initialization; not a fitted in-sample score.
        foreach (array_slice($counts, 1) as $count) $level = $alpha * $count + (1 - $alpha) * $level;
        $predictions = [];
        // Theta=2: SES + b0/2 * [h - 1 + (1 - (1-alpha)^n)/alpha].
        // https://www.statsmodels.org/stable/_modules/statsmodels/tsa/forecasting/theta.html
        $correction = (1 - (1 - $alpha) ** $size) / $alpha;
        for ($step = 1; $step <= $horizon; $step++) {
            $estimate = max(0.0, $level + .5 * $slope * ($step - 1 + $correction));
            if (! is_finite($estimate)) throw new \InvalidArgumentException('Non-finite prediction.');
            $predictions[] = $estimate;
        }
        return $predictions;
    }

    /** The caller checks consecutive calendar months; the final three are held out. */
    public function evaluate(array $counts): array
    {
        if (count($counts) < 12 || array_filter($counts, fn ($value) => ! is_int($value) || $value < 0)) {
            throw new \InvalidArgumentException('At least nine training and three known test counts are required.');
        }
        $counts = array_values($counts);
        $training = array_slice($counts, 0, -3);
        $ranking = [];
        foreach (self::ALPHAS as $alpha) {
            $validation = [];
            for ($size = 6; $size <= count($training) - 3; $size++) {
                $predictions = $this->forecast(array_slice($training, 0, $size), $alpha);
                foreach ($predictions as $step => $prediction) $validation[] = ['actual' => $training[$size + $step], 'predicted' => $prediction];
            }
            $ranking[] = ['parameters' => ['alpha' => $alpha, 'theta' => 2], 'metrics' => $this->metrics($validation)];
        }
        usort($ranking, fn ($a, $b) => ($a['metrics']['mae'] <=> $b['metrics']['mae'])
            ?: ($a['metrics']['rmse'] <=> $b['metrics']['rmse']) ?: ($a['parameters']['alpha'] <=> $b['parameters']['alpha']));
        $selected = $ranking[0];
        // Freeze the alpha and all three forecasts before using test outcomes for scoring.
        $predictions = $this->forecast($training, $selected['parameters']['alpha']);
        $tests = [];
        foreach (array_slice($counts, -3) as $step => $actual) $tests[] = ['actual' => $actual,
            'predicted' => $predictions[$step], 'absolute_error' => abs($actual - $predictions[$step])];
        $metrics = $this->metrics($tests);
        return ['protocol' => 'native_php_nonseasonal_theta2_training_cv_fixed_origin_trial_v1',
            'runtime' => 'native_php', 'method' => 'Non-seasonal Theta(2)',
            'initialization' => 'First observed count as SES level; OLS time slope refitted at every origin.',
            'alpha_candidates' => self::ALPHAS, 'selected' => $selected, 'ranking' => $ranking,
            'training_months' => count($training), 'validation_origins' => count($training) - 8,
            'test_results' => $tests, 'metrics' => $metrics,
            'mape_score' => $metrics['mape'] === null ? null : 100 - $metrics['mape'],
            'promoted' => false, 'verified_movement_accuracy' => false,
            'note' => 'Retrospective development on previously inspected test months. Alpha uses training-only validation; no annual seasonality is estimated. Future unseen months are needed for independent validation.'];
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
