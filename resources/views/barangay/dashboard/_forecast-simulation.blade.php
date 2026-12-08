<details class="statistical-details" data-simulation-only="true"><summary>Simulated history · demo only</summary>
    <p class="statistical-evaluation-note"><strong>Generated example, not actual Tinago reports.</strong> Demo error does not measure real migration accuracy or change the main historical result.</p>
    <p>Seasonal + Mean · Train: Jun 2020–Aug 2021 · Test: Sep–Nov 2021.</p>
    @if($simulation['edited_months'] ?? [])
        <p class="statistical-evaluation-note">Edited simulation: {{ implode(', ', $simulation['edited_months']) }}. Manually adjusted test counts; not independent validation.</p>
    @endif
    <div class="statistical-error-metrics" aria-label="Simulation error only">
        <div><span>Demo MAE</span><strong>{{ number_format($simulation['metrics']['mae'], 2) }}</strong></div>
        <div><span>Demo RMSE</span><strong>{{ number_format($simulation['metrics']['rmse'], 2) }}</strong></div>
        <div><span>Demo MAPE</span><strong>{{ $simulation['metrics']['mape'] === null ? 'N/A' : number_format($simulation['metrics']['mape'], 2).'%' }}</strong></div>
    </div>
    @include('barangay.dashboard._prediction-chart', [
        'chartId' => 'tinago-simulation', 'chartTitle' => 'Generated example · not actual migration',
        'chartRows' => $simulation['chart'], 'chartActualLabel' => 'Simulated counts',
        'chartNote' => 'Demo only · excluded from real accuracy',
    ])
    <details class="statistical-details"><summary>Generated history reports</summary>
        <p>Generated scenario · base seed {{ $simulation['seed'] }}. Counts follow saved generated forms when available; separate from official barangay reports.</p>
        <div class="statistical-table"><table><thead><tr><th>Month</th><th>Generated count</th><th>Use</th></tr></thead><tbody>
            @foreach($simulation['rows'] as $row)
                <tr><td>{{ $row['label'] }}</td><td>{{ $row['count'] }}</td><td>{{ ucfirst($row['partition']) }} · simulated</td></tr>
            @endforeach
        </tbody></table></div>
    </details>
</details>
