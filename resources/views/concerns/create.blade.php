@extends('layouts.app')
@section('content')
<section class="concern-entry mx-auto grid min-w-0 max-w-4xl grid-cols-1 gap-6">
    <header class="dashboard-page-header">
            <x-workspace-heading icon="inbox"><span class="dashboard-eyebrow">Barangay {{ auth()->user()->barangay->name }}</span><h1>Submit a concern</h1></x-workspace-heading></header>
    @include('concerns._feedback')
    <aside class="concern-emergency-note rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">For emergencies, contact emergency services directly.</aside>
    <form method="POST" action="{{ route('concerns.store') }}" enctype="multipart/form-data" class="concern-entry-form grid gap-5 rounded-xl border border-slate-200 bg-white p-5 sm:p-7">
        @csrf
        <div>
            <label for="category"><span lang="ceb">Unsa nga klase sa concern ang imong i-report?</span> <span aria-hidden="true">*</span></label>
            <select id="category" name="category" required>
                <option value="">Choose a category</option>
                @foreach(\App\Models\ResidentConcern::categories() as $key => $label)
                    <option value="{{ $key }}" @selected(old('category') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="grid gap-5 md:grid-cols-2">
            <div><label for="title">Concern title <span aria-hidden="true">*</span></label><input id="title" name="title" maxlength="160" value="{{ old('title') }}" placeholder="Example: Blocked drainage near the barangay hall" required></div>
            <div><label for="location">Location or landmark (optional)</label><input id="location" name="location" maxlength="255" value="{{ old('location') }}"></div>
        </div>
        <div><label for="description">What happened? <span aria-hidden="true">*</span></label><textarea id="description" name="description" rows="6" minlength="20" maxlength="4000" aria-describedby="description-help" required>{{ old('description') }}</textarea><p id="description-help" class="mt-2 text-sm text-slate-600">Describe the issue and the help you need in English or Cebuano (20–4,000 characters).</p></div>
        <div><label for="attachment">Attachment (optional)</label><input id="attachment" name="attachment" type="file" accept=".pdf,.jpg,.jpeg,.png" aria-describedby="attachment-help"><p id="attachment-help" class="mt-2 text-sm text-slate-600">One PDF, JPG, or PNG up to 5 MB. Only you and authorized barangay staff can download it.</p></div>
        <details class="text-sm"><summary>How your concern is reviewed</summary><p>Your barangay receives your name and report. Local AI may suggest a category. Barangay staff decide how to respond. Track updates in My Concerns.</p></details>
        <div class="flex flex-wrap gap-3 border-t border-slate-200 pt-5"><button type="submit">Submit concern</button><a class="button secondary-button" href="{{ route('concerns.index') }}">Cancel</a></div>
    </form>
</section>
@endsection
