@php($generatedReports = isset($barangay) && $barangay ? app(App\Services\GeneratedTinagoReportHistory::class)->reports($barangay) : [])
@if($generatedReports)
<section class="workflow-card" id="generated-report-history" aria-labelledby="generated-history-title">
    <h2 id="generated-history-title">Generated history</h2>
    <p>Saved examples · excluded from actual reports and accuracy.</p>
    <details>
        <summary>{{ count($generatedReports) }} monthly forms · June 2020–November 2021</summary>
        <div class="table-wrap"><table>
            <thead><tr><th>Month</th><th>Generated entries</th><th>Use</th><th>Form</th></tr></thead>
            <tbody>@foreach(array_reverse($generatedReports) as $generated)
                <tr><th scope="row">{{ \Illuminate\Support\Carbon::parse($generated['month'].'-01')->format('F Y') }}</th><td>{{ $generated['count'] }}</td><td>{{ ucfirst($generated['partition']) }} example</td><td><a href="{{ route('rbi.generated-history.show', [$barangay, $generated['month']]) }}">View form</a></td></tr>
            @endforeach</tbody>
        </table></div>
    </details>
</section>
@endif
