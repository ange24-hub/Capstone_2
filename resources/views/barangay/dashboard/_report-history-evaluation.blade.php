@php($test = $evaluation['review']['combination_holdout'] ?? $evaluation['review']['wma_holdout'] ?? $evaluation)
@php($latestHoldout = isset($evaluation['review']['wma_holdout']))
@php($methodLabel = $test['method_label'] ?? 'WMA6')
@php($usesCombination = ($test['method_key'] ?? null) === 'seasonal_mean')
<section class="statistical-card statistical-history-evaluation" aria-labelledby="report-history-test-title" data-holdout-protocol="{{ $test['protocol'] }}">
    <div class="statistical-section-heading">
        <div><h2 id="report-history-test-title">Tinago in-migrant history test</h2><p>{{ $latestHoldout ? 'Train: Jun 2020–Aug 2021 · Test: Sep–Nov 2021' : 'Original test · Train: Jun 2020–Apr 2021 · Test: May–Jul 2021' }}</p></div>
        <span class="statistical-status is-waiting">PHP · {{ $methodLabel }}</span>
    </div>
    <p class="statistical-evaluation-note">Report History labels include age-based suggestions. Results measure historical label error, not verified movement accuracy.</p>
    @if($test['ready'])
        <div class="statistical-error-metrics" aria-label="Held-out report-history error">
            <div><span>MAE</span><strong>{{ number_format($test['metrics']['mae'], 2) }}</strong></div>
            <div><span>RMSE</span><strong>{{ number_format($test['metrics']['rmse'], 2) }}</strong></div>
            <div><span>MAPE</span><strong>{{ $test['metrics']['mape'] === null ? 'N/A' : number_format($test['metrics']['mape'], 2).'%' }}</strong></div>
        </div>
        @if($latestHoldout)
            <p class="statistical-chart-value">100 − MAPE score: <strong>{{ $test['mape_score'] === null ? 'N/A' : number_format($test['mape_score'], 2).'%' }}</strong> · Not a probability.</p>
        @endif
        @include('barangay.dashboard._prediction-chart', [
            'chartId' => 'tinago-history-test', 'chartTitle' => 'Tinago report-history labels and held-out '.$methodLabel.' predictions',
            'chartRows' => $test['chart'], 'chartActualLabel' => 'History labels', 'chartNote' => 'Lower error is better · Tap a point',
        ])
        <details class="statistical-details"><summary>Test months &amp; method</summary>
            @if($usesCombination)
                <p>{{ $test['training_months'] }} training months. Forecast = 50% same month last year + 50% training mean. All 3 test forecasts use training data only; weights are fixed and test counts never become inputs.</p>
            @else
                <p>{{ $test['training_months'] }} training months; last 6 use fixed weights 1–6. All 3 test forecasts are made from training data and recursive predictions only. Test counts never become model inputs.</p>
            @endif
            <div class="statistical-table"><table><thead><tr><th>Test month</th><th>History label count</th><th>Predicted</th><th>Error</th></tr></thead><tbody>
                @foreach($test['test_results'] as $row)
                    <tr><td>{{ $row['label'] }}</td><td>{{ $row['actual'] }}</td><td>{{ number_format($row['predicted'], 2) }}</td><td>{{ number_format($row['absolute_error'], 2) }}</td></tr>
                @endforeach
            </tbody></table></div>
            <p>Last-report baseline MAE: <strong>{{ number_format($test['baseline_metrics']['mae'], 2) }}</strong>. {{ $test['metrics']['mae'] < $test['baseline_metrics']['mae'] ? $methodLabel.' has lower error on these test months.' : $methodLabel.' does not beat the baseline on these test months.' }}</p>
            <p>MAPE uses {{ $test['metrics']['mape_months'] }} positive-count months; {{ $test['metrics']['zero_actual_months'] }} zero-count month(s) remain included in MAE/RMSE.</p>
            <p>{{ $test['estimated_labels'] }} in-migrant labels use age suggestions. Historical records have been inspected before; this is a retrospective check. Out-migration is not inferred from these arrival reports.</p>
            <p>August–September 2021 are user-confirmed zero in-migrant months. Historical data is not extended to 2026.</p>
        </details>
        @if($latestHoldout && $evaluation['ready'])
            <details class="statistical-details"><summary>Original May–Jul 2021 result</summary>
                <p>Train: Jun 2020–Apr 2021 · MAE {{ number_format($evaluation['metrics']['mae'], 2) }} · RMSE {{ number_format($evaluation['metrics']['rmse'], 2) }} · MAPE {{ number_format($evaluation['metrics']['mape'], 2) }}%.</p>
                <p>Original result retained. Different test months cannot establish a model improvement.</p>
            </details>
        @endif
    @else
        <p class="statistical-empty">{{ $test['reason'] }}</p>
    @endif
    @if(isset($evaluation['review']))
        @php($review = $evaluation['review'])
        @if($review['ready'])
            @php($seasonal = $review['seasonal_trial'])
            <details class="statistical-details"><summary>Seasonal + Mean vs WMA · PHP comparison</summary>
                <p>Same test: Sep–Nov 2021 · Train: Jun 2020–Aug 2021.</p>
                <div class="statistical-comparison-grid">
                    @foreach(['Seasonal + Mean' => $test['metrics'], 'WMA6' => $review['wma_metrics']] as $method => $metrics)
                        <div class="statistical-comparison-method">
                            <h3>{{ $method }}</h3>
                            <div class="statistical-error-metrics" aria-label="{{ $method }} report-history error">
                                <div><span>MAE</span><strong>{{ number_format($metrics['mae'], 2) }}</strong></div>
                                <div><span>RMSE</span><strong>{{ number_format($metrics['rmse'], 2) }}</strong></div>
                                <div><span>MAPE</span><strong>{{ $metrics['mape'] === null ? 'N/A' : number_format($metrics['mape'], 2).'%' }}</strong></div>
                            </div>
                        </div>
                    @endforeach
                </div>
                <p>Selected for Tinago in-migration: Seasonal + Mean. Historical test results are separate from current-month forecast error.</p>
                <details class="statistical-details"><summary>Seasonal component &amp; test counts</summary>
                    @include('barangay.dashboard._prediction-chart', [
                        'chartId' => 'tinago-seasonal-trial', 'chartTitle' => 'Tinago seasonal trial',
                        'chartRows' => $seasonal['chart'], 'chartActualLabel' => 'History labels', 'chartNote' => 'Retrospective test · Tap a point',
                    ])
                    <div class="statistical-table"><table><thead><tr><th>Month</th><th>History labels</th><th>WMA6</th><th>Seasonal</th></tr></thead><tbody>
                        @foreach($seasonal['test_results'] as $index => $row)
                            <tr><td>{{ $row['label'] }}</td><td>{{ $row['actual'] }}</td><td>{{ number_format($review['test_results'][$index]['wma'], 2) }}</td><td>{{ number_format($row['predicted'], 2) }}</td></tr>
                        @endforeach
                    </tbody></table></div>
                </details>
                <details class="statistical-details"><summary>Source &amp; validation</summary>
                    <p>August–September 2021: user-confirmed zeros. MAE/RMSE include all 3 test months; MAPE uses only {{ $seasonal['metrics']['mape_months'] }} positive-count months.</p>
                    <p>Only {{ $test['validation_origins'] }} training origin is available: Seasonal + Mean MAE {{ number_format($test['validation_metrics']['mae'], 2) }}; mean baseline {{ number_format($test['mean_validation_metrics']['mae'], 2) }}.</p>
                    <p>{{ $review['development_note'] }}</p>
                </details>
            </details>
        @else
            <p class="statistical-empty">{{ $review['reason'] }}</p>
        @endif
    @endif
    @if(isset($evaluation['simulation']))
        @include('barangay.dashboard._forecast-simulation', ['simulation' => $evaluation['simulation']])
    @endif
</section>
