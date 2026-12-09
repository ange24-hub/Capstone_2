@extends('layouts.app')
@push('head')
<link rel="stylesheet" href="{{ asset('css/statistical-forecast.css') }}?v={{ filemtime(public_path('css/statistical-forecast.css')) }}">
<link rel="stylesheet" href="{{ asset('css/forecast-workspace.css') }}?v={{ filemtime(public_path('css/forecast-workspace.css')) }}" media="screen">
@endpush
@section('content')
<div class="statistical-forecast forecast-workspace population-forecast-page">
    <header class="forecast-header">
        <div class="forecast-heading-row">
            <div class="forecast-heading">
                <span class="forecast-heading-icon"><x-app-icon name="users" /></span>
                <div>
                    <span class="forecast-heading-kicker">Population &amp; movement</span>
                    <h1>Population forecast</h1>
                    <p class="forecast-location"><x-app-icon name="location" /> Barangay {{ $barangay->name }} <span class="forecast-scope-tag">Provisional estimate</span></p>
                </div>
            </div>
            <a class="forecast-back-link" href="{{ route('migration.dashboard', ['barangay_id'=>$barangay->id]) }}"><x-app-icon name="activity" />Migration trends<x-app-icon name="arrow-right" /></a>
        </div>
        <div class="forecast-controls">
            <nav class="statistical-section-nav statistical-page-tabs" aria-label="Forecast page">
                <a href="{{ route('prediction.population', ['barangay_id' => $barangay->id]) }}" aria-current="page"><x-app-icon name="users" /><span>Population forecast</span></a>
            </nav>
            @if($barangays->count() > 1)
                <form method="GET" action="{{ route('prediction.population') }}" class="statistical-toolbar forecast-scope-form">
                    <label for="forecast-barangay">Barangay</label>
                    <select id="forecast-barangay" name="barangay_id">@foreach($barangays as $area)<option value="{{ $area->id }}" @selected($area->id === $barangay->id)>{{ $area->name }}</option>@endforeach</select>
                    <button type="submit">View<x-app-icon name="arrow-right" /></button>
                </form>
            @endif
        </div>
    </header>
    @if(session('status'))<p class="statistical-notice" role="status">{{ session('status') }}</p>@endif
    @if($errors->any())<div class="statistical-errors" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <div class="forecast-population-layout">
        @include('barangay.dashboard._population-projection')
        <aside class="forecast-basis" aria-labelledby="forecast-basis-title">
            <div class="forecast-basis-heading"><span class="forecast-basis-icon"><x-app-icon name="document" /></span><h2 id="forecast-basis-title">Report basis</h2></div>
            <div class="forecast-target"><span>Target semester</span><strong>{{ $populationProjection['target'] }}</strong><x-app-icon name="calendar" /></div>
            <dl class="forecast-basis-facts">
                <div><dt>Completed source reports</dt><dd>{{ count($populationProjection['history']) }}</dd></div>
                <div><dt>Latest source</dt><dd>{{ $populationProjection['data_through'] ?? 'Not available' }}</dd></div>
                <div><dt>Method</dt><dd>Weighted Moving Average</dd></div>
            </dl>
            <p class="forecast-basis-note">Requires 3 consecutive completed semesters.</p>
            <a href="{{ route('reports.population.submissions.index', ['barangay_id'=>$barangay->id]) }}">Open report history<x-app-icon name="arrow-right" /></a>
        </aside>
    </div>
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/prediction-charts.js') }}?v={{ filemtime(public_path('js/prediction-charts.js')) }}" defer></script>
@endpush
