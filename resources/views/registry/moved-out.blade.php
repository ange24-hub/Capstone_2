@extends('layouts.app')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/residence-lists.css') }}?v={{ filemtime(public_path('css/residence-lists.css')) }}" media="screen">
@endpush

@section('content')
<section class="residence-registry" aria-labelledby="departures-title">
    <header class="res-list-header">
        <div>
            <p class="res-list-location"><x-app-icon name="location" /> Barangay {{ $barangay->name }}</p>
            <h1 id="departures-title">Moved Out</h1>
            <p>Track residents living elsewhere and transfers out of the barangay.</p>
        </div>
        <a class="res-list-link" href="{{ route('barangay.registry.active') }}">Consolidated / All Registered <x-app-icon name="arrow-right" /></a>
    </header>

    @if(session('status'))<div class="success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="errors" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif

    <section class="res-list-panel" aria-labelledby="res-list-panel-title">
        <div class="res-list-toolbar">
            <div>
                <h2 id="res-list-panel-title">Moved-out residents</h2>
                <p>{{ number_format($residents->total()) }} {{ Str::plural('resident', $residents->total()) }}{{ request()->filled('search') ? ' matching your search' : ' on record' }}</p>
            </div>
            <form method="GET" role="search" class="res-list-search">
                <input type="search" name="search" value="{{ request('search') }}" placeholder="Search resident name" aria-label="Search moved-out residents">
                <button type="submit">Search</button>
                @if(request()->filled('search'))
                    <a href="{{ route('barangay.registry.moved-out') }}">Clear search</a>
                @endif
            </form>
        </div>
        @if($residents->isNotEmpty())
            <div class="res-list-table-wrap">
                <table class="res-list-table movement-columns" aria-labelledby="res-list-panel-title">
                    <thead><tr>
                        @foreach(['Resident', 'Movement status', 'Date moved out', 'Destination', 'Reason / Source remarks', 'Action'] as $heading)
                            <th scope="col">{{ $heading }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                    @foreach($residents as $resident)
                        @php($departure = $resident->migrationRecords->first())
                        <tr>
                            <th scope="row"><strong>{{ $resident->fullName() }}</strong><small>No. {{ $residents->firstItem() + $loop->index }} · Household {{ $resident->household->household_number }}</small></th>
                            <td><span class="res-list-status {{ $resident->status === \App\Models\Inhabitant::STATUS_MIGRATED_OUT ? 'is-transferred' : '' }}">{{ $resident->movementLabel() }}</span></td>
                            <td>{{ $departure?->movement_date?->format('M d, Y') ?? 'Not recorded' }}</td><td>{{ $departure?->destination ?: $resident->sourceTransferDestination() ?: 'Not recorded' }}</td>
                            <td>{{ $departure?->reason ?: \App\Support\RegistryRemarks::display($resident->remarks) ?: '—' }}</td>
                            <td><a href="{{ route('registry.movement', $resident) }}" aria-label="Review in Resident Registry for {{ $resident->fullName() }}">Review in Resident Registry</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            {{ $residents->links() }}
        @else
            <div class="res-list-empty">
                <x-app-icon name="search" />
                <strong>No moved-out residents found.</strong>
                @if(request()->filled('search'))<p>Try another name or <a href="{{ route('barangay.registry.moved-out') }}">view all moved-out residents</a>.</p>@endif
            </div>
        @endif
    </section>

    @if($barangay->usesResidenceRegistry())
        <details class="res-list-exports">
            <summary><x-app-icon name="document" /> Reports for residents still registered <x-app-icon name="chevron-down" /></summary>
            <p>Residents living elsewhere who are still registered remain in Consolidated.</p>
            <div class="res-list-actions">
                <a class="res-list-link" href="{{ route('barangay.registry.print', ['scope'=>'living_elsewhere']) }}" target="_blank" rel="noopener">Print list</a>
                <a class="res-list-link" href="{{ route('barangay.registry.download', ['scope'=>'living_elsewhere']) }}">Download Excel</a>
                <form method="POST" action="{{ route('barangay.registry-submissions.store') }}" onsubmit="return confirm('Submit the active Registered, Living Elsewhere records to Municipal DILG/Admin?')">
                    @csrf
                    <input type="hidden" name="scope" value="living_elsewhere">
                    <button type="submit">Submit Registered, Living Elsewhere</button>
                </form>
            </div>
        </details>
    @endif
</section>
@endsection
