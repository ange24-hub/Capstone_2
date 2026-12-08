<?php

namespace App\Services;

/** Generated example only: never inserts reports, residents, actuals or forecast logs. */
class TinagoForecastSimulation
{
    public const SEED = 20261109;

    public function build(array $savedReports = []): array
    {
        $state = self::SEED;
        $start = new \DateTimeImmutable('2020-06-01');
        $rows = [];
        $savedCounts = array_column($savedReports, 'count', 'month');
        $editedMonths = [];
        // Predeclared smooth toy scenario, not inferred from or fitted to real test outcomes.
        // The seed and range are fixed; no seed search or selection by demo error.
        for ($index = 0; $index < 18; $index++) {
            $state = (1664525 * $state + 1013904223) & 0xffffffff;
            $month = $start->modify('+'.$index.' months');
            $baseCount = 8 + $state % 5;
            $count = $savedCounts[$month->format('Y-m')] ?? $baseCount;
            if (! is_int($count) || $count < 0) {
                throw new \InvalidArgumentException('Generated counts must be non-negative integers.');
            }
            if ($count !== $baseCount) {
                $editedMonths[] = $month->format('Y-m');
            }
            $rows[] = ['month' => $month->format('Y-m'), 'label' => $month->format('M Y'),
                'count' => $count, 'partition' => $index < 15 ? 'training' : 'test',
                'source' => 'simulated', 'verified' => false];
        }
        $evaluation = (new SeasonalMeanForecast)->evaluate(array_column($rows, 'count'));
        $tests = array_map(fn ($row, $index) => array_merge($row, [
            'month' => $rows[15 + $index]['month'], 'label' => $rows[15 + $index]['label'],
        ]), $evaluation['test_results'], array_keys($evaluation['test_results']));
        $predictions = array_column($tests, 'predicted', 'month');
        return ['protocol' => $editedMonths ? 'tinago_generated_example_edited_counts_v1' : 'tinago_generated_example_fixed_seed_v1', 'source' => 'simulated',
            'seed' => self::SEED, 'generated_range' => [min(array_column($rows, 'count')), max(array_column($rows, 'count'))],
            'edited_months' => $editedMonths, 'rows' => $rows,
            'test_results' => $tests, 'metrics' => $evaluation['metrics'],
            'mape_score' => $evaluation['mape_score'], 'training_months' => 15,
            'verified_movement_accuracy' => false, 'affects_real_accuracy' => false,
            'chart' => array_map(fn ($row) => ['period' => $row['month'],
                'label' => (new \DateTimeImmutable($row['month'].'-01'))->format('M y'),
                'actual' => $row['count'], 'predicted' => $predictions[$row['month']] ?? null,
                'assumption' => false], $rows)];
    }
}
