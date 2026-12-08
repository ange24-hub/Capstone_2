@extends('layouts.app')

@section('content')
<section class="dashboard-page workspace-page">
    <header class="dashboard-page-header">
        <x-workspace-heading icon="form"><h1>RBI form settings</h1></x-workspace-heading>
        <p>Manage the monthly RBI form for all barangays. Saved reports keep the version they were created with.</p>
    </header>
    @if(session('status'))<p class="success" role="status">{{ session('status') }}</p>@endif
    @if($errors->any())<div class="error" role="alert">{{ $errors->first() }}</div>@endif

    <section class="workflow-card p-5">
        <h2 class="section-title">Monthly Excel template</h2>
        <p>Active layout: <strong>{{ $version->workbookTemplate?->name ?? 'Built-in RBI form' }}</strong></p>
        <form method="POST" enctype="multipart/form-data" action="{{ route('municipal.rbi-template.upload') }}" class="grid gap-3">
            @csrf
            <input type="hidden" name="version" value="{{ (int) $version->id }}">
            <label>New RBI template<input type="file" name="workbook" accept=".xlsx" required></label>
            <small>Choose a blank, single-sheet Excel form (up to 2 MB). New reports will use this layout when downloaded as Excel.</small>
            <div><button type="submit">Upload and use template</button></div>
        </form>
        <div class="form-actions flex flex-wrap gap-3">
            <a href="{{ route('municipal.rbi-template.sample') }}">Download defense sample</a>
            <a href="{{ route('municipal.rbi-template.edit') }}">Set up cells manually</a>
            @if($version->workbook_template_id)
                <form method="POST" action="{{ route('municipal.rbi-template.reset') }}">@csrf
                    <input type="hidden" name="version" value="{{ $version->id }}">
                    <button class="secondary-button">Use built-in layout for new reports</button>
                </form>
            @endif
        </div>
    </section>

    <details class="workflow-card p-5"><summary>Resident column settings</summary>
    <section>
        <h2 class="section-title">Add a column</h2>
        <form method="POST" action="{{ route('municipal.rbi-form.publish') }}" class="flex flex-wrap items-end gap-4">
            @csrf
            <input type="hidden" name="version" value="{{ (int) $version->id }}">
            <input type="hidden" name="action" value="add">
            <label>Column name<input name="label" required maxlength="80" placeholder="e.g. Contact number" value="{{ old('action') === 'add' ? old('label') : '' }}"></label>
            <label>Answer format<select name="type">
                @foreach(['text' => 'Text', 'number' => 'Number', 'date' => 'Date'] as $type => $name)
                    <option value="{{ $type }}" @selected(old('type') === $type)>{{ $name }}</option>
                @endforeach
            </select></label>
            <button type="submit">Add column</button>
        </form>
    </section>
    <section class="workflow-card p-5">
        <h2 class="section-title">Resident columns</h2>
        <div class="grid gap-3">
            @foreach($version->memberFields() as $key => $label)
                <form method="POST" action="{{ route('municipal.rbi-form.publish') }}" class="flex flex-wrap items-center gap-3">
                    @csrf
                    <input type="hidden" name="version" value="{{ (int) $version->id }}">
                    <input type="hidden" name="key" value="{{ $key }}">
                    <input name="label" aria-label="Column name for {{ $label }}" value="{{ old('key') === $key ? old('label', $label) : $label }}" required maxlength="80">
                    <button class="secondary-button" name="action" value="rename">Save name</button>
                    @if(str_starts_with($key, 'custom_'))
                        <button class="secondary-button" formnovalidate name="action" value="remove">Remove from new forms</button>
                    @endif
                </form>
            @endforeach
        </div>
    </section>
</details>
</section>
@endsection
