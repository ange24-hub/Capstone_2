<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/** Retrospective model comparison: selection sees training outcomes only. */
class TinagoHistoryModelReview
{
    public const END = '2021-11';
    public const TRAIN_END = '2021-08';
    public const TEST_MONTHS = ['2021-09', '2021-10', '2021-11'];
    public const CONFIRMED_ZEROS = ['2021-08', '2021-09'];
    public const METHODS = [
        'last' => 'Last month', 'mean' => 'Historical mean',
        'sma3' => '3-month average', 'sma6' => '6-month average',
        'wma3' => '3-month weighted average', 'wma6' => '6-month weighted average',
        'ses02' => 'Exponential smoothing (0.2)', 'ses05' => 'Exponential smoothing (0.5)',
        'ses08' => 'Exponential smoothing (0.8)',
        'median' => 'Historical median', 'poisson_median' => 'Poisson median',
        'croston01' => 'Croston (0.1)',
    ];

    public function evaluate(array $rows): array
    {
        $rows = array_map(fn ($row) => array_merge($row, [
            'partition' => $row['month'] <= self::TRAIN_END ? 'training' : 'test',
        ]), $rows);
        $result = ['ready' => false, 'protocol' => 'tinago_history_training_cv_fixed_origin_v3',
            'training_end' => self::TRAIN_END, 'test_months' => self::TEST_MONTHS,
            'rows' => $rows, 'confirmed_zero_months' => self::CONFIRMED_ZEROS,
            'zero_source' => 'User confirmed Tinago August and September 2021 as zero in-migrants on 2026-11-09.',
            'reason' => 'Complete, unambiguous monthly history is required through November 2021.',
            'verified_movement_accuracy' => false];
        $result['development_note'] = 'Test outcomes were previously inspected. This model comparison is retrospective; future unseen months are needed for independent validation.';
        $indexed = collect($rows)->keyBy('month')->sortKeys();
        if ($indexed->count() !== count($rows) || $indexed->count() !== 18) return $result;
        $expected = [];
        for ($date = Carbon::createFromFormat('!Y-m', TinagoReportHistoryEvaluation::TRAIN_START); $date->format('Y-m') <= self::END; $date->addMonth()) {
            $month = $date->format('Y-m');
            $row = $indexed->get($month);
            if (! $row || ! is_int($row['count']) || $row['count'] < 0 || ($row['ambiguous'] ?? false)) return $result;
            $expected[] = $month;
        }
        $training = $indexed->filter(fn ($row, $month) => $month >= TinagoReportHistoryEvaluation::TRAIN_START && $month <= self::TRAIN_END)->pluck('count')->all();
        $ranking = [];
        foreach (self::METHODS as $method => $label) {
            $validation = [];
            // Three-step rolling origins entirely inside training; minimum six input months.
            for ($size = 6; $size <= count($training) - 3; $size++) {
                $predictions = $this->forecast(array_slice($training, 0, $size), $method);
                foreach ($predictions as $step => $prediction) {
                    $validation[] = ['actual' => $training[$size + $step], 'predicted' => $prediction];
                }
            }
            $ranking[] = ['method' => $method, 'label' => $label, 'metrics' => $this->metrics($validation)];
        }
        usort($ranking, fn ($a, $b) => ($a['metrics']['mae'] <=> $b['metrics']['mae'])
            ?: ($a['metrics']['rmse'] <=> $b['metrics']['rmse']) ?: strcmp($a['method'], $b['method']));
        $selected = $ranking[0];
        // Freeze selection and forecasts before reading held-out outcomes.
        $predictions = $this->forecast($training, $selected['method']);
        $wma = $this->forecast($training, 'wma6');
        $baseline = $this->forecast($training, 'last');
        $seasonalTrial = $this->seasonalTrial($training, $indexed->all());
        $tests = [];
        foreach (self::TEST_MONTHS as $step => $month) {
            $actual = $indexed[$month]['count'];
            $tests[] = ['month' => $month, 'label' => $indexed[$month]['label'], 'actual' => $actual,
                'predicted' => $predictions[$step], 'wma' => $wma[$step], 'baseline' => $baseline[$step],
                'absolute_error' => abs($actual - $predictions[$step])];
        }
        $byMonth = array_combine(self::TEST_MONTHS, $predictions);
        $chart = array_map(fn ($month) => ['period' => $month,
            'label' => Carbon::createFromFormat('!Y-m', $month)->format('M y'),
            'actual' => $indexed[$month]['count'], 'predicted' => $byMonth[$month] ?? null, 'assumption' => false], $expected);
        $wmaTests = array_map(fn ($row) => [
            'month' => $row['month'], 'label' => $row['label'], 'actual' => $row['actual'],
            'predicted' => $row['wma'], 'baseline' => $row['baseline'],
            'absolute_error' => abs($row['actual'] - $row['wma']),
        ], $tests);
        $wmaByMonth = array_combine(self::TEST_MONTHS, $wma);
        $wmaMetrics = $this->metrics($wmaTests);
        // A fixed WMA6 backtest, independent of the exploratory model-selection winner.
        $holdout = ['ready' => true, 'protocol' => 'tinago_history_wma6_latest_three_fixed_origin_v1',
            'runtime' => 'native_php', 'training_start' => TinagoReportHistoryEvaluation::TRAIN_START,
            'training_end' => self::TRAIN_END, 'training_months' => count($training),
            'test_months' => self::TEST_MONTHS, 'weights' => range(1, 6),
            'test_results' => $wmaTests, 'metrics' => $wmaMetrics,
            'mape_score' => $wmaMetrics['mape'] === null ? null : 100 - $wmaMetrics['mape'],
            'baseline_metrics' => $this->metrics($tests, 'baseline'),
            'estimated_labels' => array_sum(array_column($rows, 'estimated_labels')),
            'verified_movement_accuracy' => false,
            'chart' => array_map(fn ($row) => array_merge($row, ['predicted' => $wmaByMonth[$row['period']] ?? null]), $chart)];
        $combination = (new SeasonalMeanForecast)->evaluate($indexed->pluck('count')->all());
        $combinationTests = array_map(fn ($row, $index) => array_merge($row, [
            'month' => self::TEST_MONTHS[$index], 'label' => $indexed[self::TEST_MONTHS[$index]]['label'],
        ]), $combination['test_results'], array_keys($combination['test_results']));
        $combinationByMonth = array_combine(self::TEST_MONTHS, array_column($combinationTests, 'predicted'));
        $combinationHoldout = array_merge($combination, [
            'ready' => true, 'method_key' => 'seasonal_mean', 'method_label' => 'Seasonal + Mean',
            'selected_for_tinago' => true, 'training_start' => TinagoReportHistoryEvaluation::TRAIN_START,
            'training_end' => self::TRAIN_END, 'test_months' => self::TEST_MONTHS,
            'test_results' => $combinationTests, 'baseline_metrics' => $holdout['baseline_metrics'],
            'estimated_labels' => $holdout['estimated_labels'],
            'chart' => array_map(fn ($row) => array_merge($row, ['predicted' => $combinationByMonth[$row['period']] ?? null]), $chart),
        ]);
        return array_merge($result, ['ready' => true, 'reason' => null, 'training_months' => count($training),
            'selected' => $selected, 'ranking' => $ranking, 'test_results' => $tests, 'chart' => $chart,
            'metrics' => $this->metrics($tests), 'wma_metrics' => $wmaMetrics, 'wma_holdout' => $holdout,
            'combination_holdout' => $combinationHoldout,
            'baseline_metrics' => $this->metrics($tests, 'baseline'),
            'seasonal_trial' => $seasonalTrial,
            'validation_origins' => count($training) - 8]);
    }

    private function seasonalTrial(array $training, array $indexed): array
    {
        $model = new SeasonalNaiveForecast;
        $predictions = [];
        foreach (self::TEST_MONTHS as $step => $month) {
            $predictions[$month] = $model->predict($training, $step + 1);
        }
        $validation = $comparison = [];
        // Seasonal models need twelve input months. Compare only identical eligible origins.
        for ($size = 12; $size <= count($training) - 3; $size++) {
            $prefix = array_slice($training, 0, $size);
            $mean = array_sum($prefix) / count($prefix);
            for ($step = 0; $step < 3; $step++) {
                $validation[] = ['actual' => $training[$size + $step], 'predicted' => $model->predict($prefix, $step + 1)];
                $comparison[] = ['actual' => $training[$size + $step], 'predicted' => $mean];
            }
        }
        $tests = [];
        foreach (self::TEST_MONTHS as $month) {
            $actual = $indexed[$month]['count'];
            $reference = Carbon::createFromFormat('!Y-m', $month)->subYear()->format('Y-m');
            $tests[] = ['month' => $month, 'label' => $indexed[$month]['label'], 'actual' => $actual,
                'predicted' => $predictions[$month], 'reference_month' => $reference,
                'absolute_error' => abs($actual - $predictions[$month])];
        }
        $chart = [];
        foreach ($indexed as $month => $row) {
            $chart[] = ['period' => $month, 'label' => Carbon::createFromFormat('!Y-m', $month)->format('M y'),
                'actual' => $row['count'], 'predicted' => $predictions[$month] ?? null, 'assumption' => false];
        }
        return ['protocol' => 'tinago_history_seasonal_naive_fixed_origin_trial_v1',
            'method' => 'Seasonal naive (same month last year)', 'test_results' => $tests,
            'metrics' => $this->metrics($tests), 'chart' => $chart,
            'validation_origins' => count($training) - 14,
            'validation_metrics' => $this->metrics($validation),
            'comparison_validation_metrics' => $this->metrics($comparison),
            'promoted' => false,
            'note' => 'Retrospective seasonal trial. Only one training validation origin is available; it does not establish annual seasonality or independent accuracy.'];
    }

    private function forecast(array $values, string $method): array
    {
        if (in_array($method, ['median', 'poisson_median', 'croston01'], true)) {
            return array_fill(0, 3, (new SmallCountForecast)->predict($values, $method));
        }
        if (str_starts_with($method, 'ses')) {
            $alpha = match ($method) {'ses02' => .2, 'ses05' => .5, 'ses08' => .8};
            $level = $values[0];
            foreach (array_slice($values, 1) as $value) $level = $alpha * $value + (1 - $alpha) * $level;
            return array_fill(0, 3, $level);
        }
        $predictions = [];
        for ($step = 0; $step < 3; $step++) {
            $window = match ($method) {
                'last' => [end($values)], 'mean' => $values,
                'sma3', 'wma3' => array_slice($values, -3),
                'sma6', 'wma6' => array_slice($values, -6),
            };
            $weights = str_starts_with($method, 'wma') ? range(1, count($window)) : array_fill(0, count($window), 1);
            $estimate = array_sum(array_map(fn ($value, $weight) => $value * $weight, $window, $weights)) / array_sum($weights);
            $predictions[] = $estimate;
            $values[] = $estimate;
        }
        return $predictions;
    }

    private function metrics(array $rows, string $prediction = 'predicted'): array
    {
        $errors = array_map(fn ($row) => abs($row['actual'] - $row[$prediction]), $rows);
        $positive = array_filter($rows, fn ($row) => $row['actual'] > 0);
        return ['mae' => array_sum($errors) / count($rows),
            'rmse' => sqrt(array_sum(array_map(fn ($error) => $error ** 2, $errors)) / count($rows)),
            'mape' => $positive ? array_sum(array_map(fn ($row) => abs($row['actual'] - $row[$prediction]) / $row['actual'] * 100, $positive)) / count($positive) : null,
            'evaluated_months' => count($rows), 'mape_months' => count($positive), 'zero_actual_months' => count($rows) - count($positive)];
    }
}
