@extends('layouts.app')
@push('head')
<link rel="stylesheet" href="{{ asset('css/rbi-report-view.css') }}?v={{ filemtime(public_path('css/rbi-report-view.css')) }}">
<style>
.generated-source{padding:1rem;border:2px solid #b45309;border-radius:.75rem;background:#fffbeb;color:#78350f;font-size:1rem;margin:1rem 0}
.generated-form-label{font-weight:700;color:#78350f;border:2px solid #b45309;padding:.5rem;margin-bottom:.75rem}
.generated-report .rbi-document-preview{max-width:100%;overflow:auto}
@media print{.generated-source{display:block!important}.generated-report .rbi-report-downloads{display:none}.generated-form-label{color:#000;border-color:#000}}
</style>
@endpush
@section('content')
<section class="rbi-report-view generated-report" aria-labelledby="generated-report-title">
    <header class="rbi-report-header">
        <div><h1 id="generated-report-title">Generated history</h1><p>Barangay {{ $barangay->name }} · {{ $rbiUpdate->reporting_month->format('F Y') }}</p></div>
        <div class="rbi-report-downloads"><a class="rbi-report-button" href="{{ auth()->user()->role === App\Models\User::ROLE_BARANGAY ? route('barangay.rbi-updates.history').'#generated-report-history' : route('municipal.prediction-history', $barangay).'#generated-report-history' }}">Report History</a><button class="rbi-report-button" type="button" onclick="window.print()">Print form</button></div>
    </header>
    <p class="generated-source"><strong>Generated history · {{ $saved['count'] }} example entries</strong><br>Not an official report. Excluded from actual Tinago data and accuracy.</p>
    @include('rbi-updates._spreadsheet-preview')
    <div class="rbi-report-print-document">@include('rbi-updates._document-preview')</div>
</section>
@endsection
