<?php

// Read-only, identity-free retrospective trial; uses PHP only and never connects to the database.
require dirname(__DIR__).'/vendor/autoload.php';

use App\Services\{AutoregressiveForecast, DampedTrendForecast, SeasonalMeanForecast, SeasonalMedianForecast, SeasonalSmoothedForecast, ThetaForecast, TinagoHistoryModelReview};

try {
    if ($argc < 3 || $argc > 4) throw new InvalidArgumentException('Usage: php scripts/review-tinago-native.php source.json output.json [holt|combination|theta|ar1|seasonal-ses|seasonal-median]');
    $model = match ($argv[3] ?? 'holt') {
        'holt' => new DampedTrendForecast,
        'combination' => new SeasonalMeanForecast,
        'theta' => new ThetaForecast,
        'ar1' => new AutoregressiveForecast,
        'seasonal-ses' => new SeasonalSmoothedForecast,
        'seasonal-median' => new SeasonalMedianForecast,
        default => throw new InvalidArgumentException('Choose holt, combination, theta, ar1, seasonal-ses or seasonal-median.'),
    };
    $bytes = file_get_contents($argv[1]);
    if ($bytes === false) throw new RuntimeException('Cannot read source.');
    $source = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    $review = (new TinagoHistoryModelReview)->evaluate($source['rows']);
    if (! $review['ready']) throw new RuntimeException($review['reason']);
    $rows = collect($review['rows'])->sortBy('month')->values()->all();
    $trial = $model->evaluate(array_column($rows, 'count'));
    foreach ($trial['test_results'] as $step => &$row) $row['month'] = TinagoHistoryModelReview::TEST_MONTHS[$step];
    unset($row);
    $result = ['generated_at' => gmdate(DATE_ATOM), 'publication' => 'Local only; no push.',
        'source_sha256' => $source['source_sha256'], 'input_file_sha256' => hash('sha256', $bytes),
        'confirmed_zero_months' => $source['confirmed_zero_months'], 'zero_source' => $source['zero_source'],
        'source_note' => 'Report History labels include age-based suggestions; not verified movement accuracy.',
        'trial' => $trial, 'mean_metrics' => $review['metrics'], 'wma_metrics' => $review['wma_metrics'],
        'seasonal_metrics' => $review['seasonal_trial']['metrics']];
    $output = fopen($argv[2], 'x');
    if (! $output) throw new RuntimeException('Output already exists or cannot be created.');
    fwrite($output, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    fclose($output);
    echo json_encode(['output' => $argv[2], 'runtime' => $trial['runtime'], 'method' => $trial['method'],
        'selected' => $trial['selected'] ?? $trial['weights'] ?? $trial['parameters'],
        'training_validation' => $trial['validation_metrics'] ?? $trial['selected']['metrics'],
        'metrics' => $trial['metrics'], 'tests' => $trial['test_results']], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
