@extends('layouts.app')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/resident-registry-table.css') }}?v={{ filemtime(public_path('css/resident-registry-table.css')) }}" media="screen">
@endpush

@push('head')
    <link rel="stylesheet" href="{{ asset('css/registry-accents.css') }}?v={{ filemtime(public_path('css/registry-accents.css')) }}" media="screen">
@endpush

@section('content')
<section class="panel registry-workspace registry-color-workspace residence-list rounded-xl border border-slate-200 bg-white bg-none shadow-sm min-w-0 p-5 sm:p-6 grid gap-6">
    <div class="page-head flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-5">
            <x-workspace-heading icon="home" label="Resident registry"><h1>{{ App\Models\Inhabitant::residenceLabels()[$scope] }}</h1><p>Barangay {{ $barangay->name }}</p></x-workspace-heading>
        <div class="toolbar flex flex-wrap items-center gap-3">
            @php($reportScope = $scope === App\Models\Inhabitant::RESIDENCE_HERE ? 'registered' : $scope)
            <a class="button secondary-button" href="{{ route('barangay.registry.print', ['scope' => $reportScope]) }}" target="_blank" rel="noopener">Print this list</a>
            <a class="button" href="{{ route('barangay.registry.download', ['scope' => $reportScope]) }}">Download Excel</a>
            <form method="POST" action="{{ route('barangay.registry-submissions.store') }}" onsubmit="return confirm('Submit this {{ App\Models\Inhabitant::residenceLabels()[$scope] }} snapshot to Municipal DILG/Admin?')">
                @csrf<input type="hidden" name="scope" value="{{ $scope }}">
                <button class="button" type="submit">Submit this list to Municipal DILG/Admin</button>
            </form>
        </div>
    </div>
    @if(session('status'))<div class="success rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="errors rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">{{ $errors->first() }}</div>@endif
    <div class="toolbar flex flex-wrap items-end gap-3">
        <a class="button secondary-button" href="{{ route('barangay.registry.active') }}">Consolidated / All Registered</a>
        @foreach(App\Models\Inhabitant::residenceLabels() as $value=>$label)
            @if($value === App\Models\Inhabitant::RESIDENCE_ELSEWHERE)
                <a class="button secondary-button" href="{{ route('barangay.registry.moved-out') }}">Moved out</a>
            @else
            <a class="button {{ $scope === $value ? '' : 'secondary-button' }}" href="{{ route('barangay.residence.index', ['scope'=>$value]) }}">{{ $label }} ({{ number_format($counts[$value] ?? 0) }})</a>
            @endif
        @endforeach
    </div>
    <form class="toolbar flex flex-wrap items-end gap-3" method="GET"><input type="hidden" name="scope" value="{{ $scope }}"><input name="search" value="{{ request('search') }}" placeholder="Search resident name"><button type="submit">Search</button></form>
    <div class="table-wrap registry-document-table registry-document-list w-full overflow-x-auto rounded-xl border border-slate-200"><table><thead><tr><th>Name</th><th>Household</th><th>Current residence</th><th>Remarks</th><th>Action</th></tr></thead><tbody>
    @forelse($residents as $resident)
        <tr class="{{ $resident->residence_status === 'living_elsewhere' ? 'residence-elsewhere' : '' }}">
            <td>{{ $resident->fullName() }}</td><td>{{ $resident->household->household_number }}</td>
            <td>{{ $resident->residenceLabel() }}</td>

            <td>{{ \App\Support\RegistryRemarks::display($resident->remarks) }}</td><td><a href="{{ route('registry.movement', $resident) }}">Edit in Resident Registry</a></td>
        </tr>
    @empty<tr><td colspan="5">No residents in this list.</td></tr>@endforelse
    </tbody></table></div>
    {{ $residents->links() }}
</section>

@endsection
