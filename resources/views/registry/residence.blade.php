@extends('layouts.app')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/residence-lists.css') }}?v={{ filemtime(public_path('css/residence-lists.css')) }}" media="screen">
@endpush

@section('content')
@php
    $labels = \App\Models\Inhabitant::residenceLabels();
    $needsConfirmation = $scope === \App\Models\Inhabitant::RESIDENCE_UNCONFIRMED;
    $reportScope = $needsConfirmation ? $scope : 'registered';
    $listUrl = route('barangay.residence.index', ['scope' => $scope]);
@endphp
<section class="residence-registry {{ $needsConfirmation ? 'needs-confirmation' : '' }}" aria-labelledby="residence-title">
    <header class="res-list-header">
        <div>
            <p class="res-list-location"><x-app-icon name="location" /> Barangay {{ $barangay->name }}</p>
            <h1 id="residence-title">{{ $labels[$scope] }}</h1>
            <p>{{ $needsConfirmation ? 'Review these records and confirm where each resident currently lives.' : 'Registered residents recorded as currently living in the barangay.' }}</p>
        </div>
        <a class="res-list-link" href="{{ route('barangay.registry.active') }}">Consolidated / All Registered <x-app-icon name="arrow-right" /></a>
    </header>

    @if(session('status'))<div class="success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="errors" role="alert">{{ $errors->first() }}</div>@endif

    <nav class="res-list-nav" aria-label="Residence lists">
        @foreach($labels as $value => $label)
            @if($value !== \App\Models\Inhabitant::RESIDENCE_ELSEWHERE)
                <a class="res-list-link" href="{{ route('barangay.residence.index', ['scope' => $value]) }}" @if($scope === $value) aria-current="page" @endif>
                    {{ $label }} <span class="res-list-count">({{ number_format($counts[$value] ?? 0) }})</span>
                </a>
            @endif
        @endforeach
        <a class="res-list-link" href="{{ route('barangay.registry.moved-out') }}">Moved out <x-app-icon name="arrow-right" /></a>
    </nav>

    <section class="res-list-panel" aria-labelledby="residents-title">
        <div class="res-list-toolbar">
            <div>
                <h2 id="residents-title">{{ $needsConfirmation ? 'Residents to review' : 'Residents' }}</h2>
                <p>{{ number_format($residents->total()) }} {{ Str::plural('resident', $residents->total()) }}{{ request()->filled('search') ? ' matching your search' : ' on this list' }}</p>
            </div>
            <form method="GET" role="search" class="res-list-search">
                <input type="hidden" name="scope" value="{{ $scope }}">
                <input type="search" name="search" value="{{ request('search') }}" placeholder="Search resident name" aria-label="Search residents by name">
                <button type="submit">Search</button>
                @if(request()->filled('search'))<a href="{{ $listUrl }}">Clear search</a>@endif
            </form>
        </div>

        @if($residents->isNotEmpty())
            <div class="res-list-table-wrap">
                <table class="res-list-table" aria-labelledby="residents-title">
                    <thead><tr><th scope="col">Resident</th><th scope="col">Current residence</th><th scope="col">Remarks</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        @foreach($residents as $resident)
                            <tr>
                                <th scope="row"><strong>{{ $resident->fullName() }}</strong><small>Household {{ $resident->household->household_number }}</small></th>
                                <td><span class="res-list-status {{ $needsConfirmation ? 'is-unconfirmed' : '' }}">{{ $resident->residenceLabel() }}</span></td>
                                <td data-label="Remarks">{{ \App\Support\RegistryRemarks::display($resident->remarks) ?: '—' }}</td>
                                <td><a href="{{ route('registry.movement', $resident) }}" aria-label="Edit in Resident Registry for {{ $resident->fullName() }}">Edit in Resident Registry</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $residents->links() }}
        @else
            <div class="res-list-empty">
                <x-app-icon :name="request()->filled('search') ? 'search' : 'users'" />
                <strong>{{ request()->filled('search') ? 'No residents match your search.' : 'No residents in this list.' }}</strong>
                @if(request()->filled('search'))<p><a href="{{ $listUrl }}">Show all residents on this list</a></p>@endif
            </div>
        @endif
    </section>

    <details class="res-list-exports">
        <summary><x-app-icon name="document" /> Print, download or submit this list <x-app-icon name="chevron-down" /></summary>
        <div class="res-list-actions">
            <a class="res-list-link" href="{{ route('barangay.registry.print', ['scope' => $reportScope]) }}" target="_blank" rel="noopener">Print this list</a>
            <a class="res-list-link" href="{{ route('barangay.registry.download', ['scope' => $reportScope]) }}">Download Excel</a>
            <form method="POST" action="{{ route('barangay.registry-submissions.store') }}" onsubmit="return confirm('Submit this {{ $labels[$scope] }} snapshot to Municipal DILG/Admin?')">
                @csrf
                <input type="hidden" name="scope" value="{{ $scope }}">
                <button type="submit">Submit this list to Municipal DILG/Admin</button>
            </form>
        </div>
    </details>
</section>
@endsection
