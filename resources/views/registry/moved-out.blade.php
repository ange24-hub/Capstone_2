@extends('layouts.app')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/resident-registry-table.css') }}?v={{ filemtime(public_path('css/resident-registry-table.css')) }}" media="screen">
@endpush

@push('head')
    <link rel="stylesheet" href="{{ asset('css/moved-out.css') }}?v={{ filemtime(public_path('css/moved-out.css')) }}" media="screen">
@endpush

@section('content')
<section class="panel registry-workspace moved-out-workspace rounded-xl border border-slate-200 bg-white bg-none shadow-sm min-w-0 p-5 sm:p-6 grid gap-6">
    <div class="page-head moved-out-page-head flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-5">
        <x-workspace-heading icon="users" label="Movement records"><h1>Moved Out</h1><p>Residents living elsewhere and transferred records · Barangay {{ $barangay->name }}.</p></x-workspace-heading>
        <a class="button secondary-button" href="{{ route('barangay.registry.active') }}">Consolidated / All Registered</a>
    </div>
    @if(session('status'))<div class="success rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="errors rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <p class="moved-out-context">Moved-out residents who are still registered remain in Consolidated. Review or correct movements in Resident Registry.</p>
    @if($barangay->usesResidenceRegistry())
        <details class="registry-print-options moved-out-exports"><summary>Print or download residents still registered</summary><div class="toolbar flex flex-wrap items-end gap-3">
            <a class="button secondary-button" href="{{ route('barangay.registry.print', ['scope'=>'living_elsewhere']) }}" target="_blank" rel="noopener">Print list</a>
            <a class="button secondary-button" href="{{ route('barangay.registry.download', ['scope'=>'living_elsewhere']) }}">Download Excel</a>
            <form method="POST" action="{{ route('barangay.registry-submissions.store') }}" onsubmit="return confirm('Submit the active Registered, Living Elsewhere records to Municipal DILG/Admin?')">
                @csrf<input type="hidden" name="scope" value="living_elsewhere">
                <button class="button" type="submit">Submit Registered, Living Elsewhere</button>
            </form>
        </div></details>
    @endif
    <div class="workflow-card moved-out-list-card rounded-xl border border-slate-200 bg-white bg-none shadow-sm min-w-0 p-5 sm:p-6">
        <div class="workflow-head flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-4"><div><h2>Moved-out residents</h2><p>{{ number_format($residents->total()) }} records found.</p></div><form method="GET" class="toolbar flex flex-wrap items-end gap-3"><input type="search" name="search" value="{{ request('search') }}" placeholder="Search resident name" aria-label="Search moved-out residents"><button type="submit">Search</button></form></div>
        <div class="table-wrap registry-document-table registry-document-list w-full overflow-x-auto rounded-xl border border-slate-200"><table><thead><tr><th>Resident No.</th><th>Name</th><th>Household</th><th>Movement status</th><th>Date moved out</th><th>Destination</th><th>Reason / Source remarks</th><th>Action</th></tr></thead><tbody>
        @forelse($residents as $resident)
            @php($departure = $resident->migrationRecords->first())
            <tr><td>{{ $residents->firstItem() + $loop->index }}</td><td>{{ $resident->fullName() }}</td><td>{{ $resident->household->household_number }}</td><td>{{ $resident->movementLabel() }}</td><td>{{ $departure?->movement_date?->format('M d, Y') ?? 'Not recorded' }}</td><td>{{ $departure?->destination ?: $resident->sourceTransferDestination() ?: 'Not recorded' }}</td><td>{{ $departure?->reason ?: \App\Support\RegistryRemarks::display($resident->remarks) ?: '—' }}</td><td>
                <a href="{{ route('registry.movement', $resident) }}">Review in Resident Registry</a>
            </td></tr>
        @empty<tr><td colspan="8">No moved-out residents found.</td></tr>@endforelse
        </tbody></table></div>
        {{ $residents->links() }}
    </div>
</section>
@endsection

@push('scripts')
    <script src="{{ asset('js/resident-picker.js') }}?v={{ filemtime(public_path('js/resident-picker.js')) }}" defer></script>
@endpush
