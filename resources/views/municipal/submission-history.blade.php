@extends('layouts.app')

@section('content')
<section class="dashboard-page workspace-page" aria-labelledby="history-title">
    <header class="dashboard-page-header">
        <x-workspace-heading icon="clock"><h1 id="history-title">Barangay submission history</h1></x-workspace-heading>
        <p>Monthly RBI reports, population reports and registry snapshots received by DILG.</p>
    </header>
    <section class="workflow-card p-5">
        <form method="GET" action="{{ route('municipal.submission-history') }}" class="flex flex-wrap items-end gap-4">
            <label>Barangay
                <select name="barangay">
                    <option value="">All barangays</option>
                    @foreach ($barangays as $name)
                        <option value="{{ $name }}" @selected(($filters['barangay'] ?? '') === $name)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Report type
                <select name="report_type">
                    <option value="">All report types</option>
                    @foreach ($reportTypes as $kind => $type)
                        <option value="{{ $kind }}" @selected(($filters['report_type'] ?? '') === $kind)>{{ $type['label'] }}</option>
                    @endforeach
                </select>
            </label>
            <label>Submission year
                <input name="year" type="number" min="1900" max="9998" placeholder="All years" value="{{ $filters['year'] ?? '' }}">
            </label>
            <label>Submission month
                <select name="month" aria-describedby="month-hint">
                    <option value="">All months</option>
                    @for ($month = 1; $month <= 12; $month++)
                        <option value="{{ $month }}" @selected((int) ($filters['month'] ?? 0) === $month)>{{ DateTimeImmutable::createFromFormat('!m', $month)->format('F') }}</option>
                    @endfor
                </select>
            </label>
            <button type="submit">Apply filters</button>
            <a href="{{ route('municipal.submission-history') }}">Clear filters</a>
        </form>
        <small id="month-hint">Selecting a month without a year uses the current year.</small>
        @if ($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
    </section>
    <section class="workflow-card p-5" aria-labelledby="received-title">
        <h2 id="received-title">Received reports ({{ number_format($submissions->total()) }})</h2>
        @if ($submissions->isNotEmpty())
            <div class="table-wrap w-full overflow-x-auto">
                <table class="government-data-table">
                    <thead><tr><th scope="col">Barangay</th><th scope="col">Report type and reference</th><th scope="col">Reporting period</th><th scope="col">Submitted (Philippine time)</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        @foreach ($submissions as $report)
                            @php
                                $reportTitle = $reportTypes[$report->kind]['label'].' #'.$report->id;
                                $reportUrl = route($reportTypes[$report->kind]['route'], $report->id);
                            @endphp
                            <tr>
                                <td>{{ $report->barangay_name ?: 'Barangay not recorded' }}</td>
                                <td><a href="{{ $reportUrl }}">{{ $reportTitle }}</a></td>
                                @switch($report->kind)
                                    @case('rbi')
                                        <td>{{ $report->period_date ? \Carbon\CarbonImmutable::parse($report->period_date)->format('F Y') : 'Month not recorded' }}</td>
                                        @break
                                    @case('population')
                                        <td>{{ (int) $report->semester === 1 ? '1st' : '2nd' }} semester {{ $report->report_year }}</td>
                                        @break
                                    @case('registry')
                                        <td>As of {{ \Carbon\CarbonImmutable::parse($report->period_date, 'UTC')->timezone('Asia/Manila')->format('M j, Y') }}</td>
                                        @break
                                @endswitch
                                <td>{{ $report->submitted_at ? \Carbon\CarbonImmutable::parse($report->submitted_at, 'UTC')->timezone('Asia/Manila')->format('M j, Y · g:i A') : 'Date not recorded' }}</td>
                                <td><a class="button secondary-button" href="{{ $reportUrl }}" aria-label="View {{ $reportTitle }}">View</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p>No submissions found for this selection.</p>
        @endif
        {{ $submissions->links() }}
    </section>
</section>
@endsection
