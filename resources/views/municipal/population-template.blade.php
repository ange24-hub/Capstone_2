@extends('layouts.app')
@section('content')
<section class="dashboard-page workspace-page">
    <header class="dashboard-page-header"><x-workspace-heading icon="document"><h1>Population report settings</h1></x-workspace-heading></header>
    @if(session('status'))<p class="success" role="status">{{ session('status') }}</p>@endif
    @if($errors->any())<p class="errors" role="alert">{{ $errors->first() }}</p>@endif
    <form class="workflow-card p-5" method="GET">
        <label>Report type<select name="section" onchange="this.form.submit()">
            @foreach($sections as $key => $label)<option value="{{ $key }}" @selected($key === $section)>{{ $key === 'summary' ? 'Population Summary (Form C)' : $label }}</option>@endforeach
        </select></label><noscript><button>Open settings</button></noscript>
    </form>
    <section class="workflow-card p-5">
        <h2 class="section-title">Excel template</h2>
        <p>Active layout: <strong>{{ $active?->name ?? 'Built-in population report' }}</strong></p>
        <form class="grid gap-3" method="POST" enctype="multipart/form-data" action="{{ route('municipal.population-template.upload') }}">
            @csrf <input type="hidden" name="section" value="{{ $section }}"><input type="hidden" name="revision" value="{{ (int) $active?->revision }}">
            <label>New population report template<input type="file" name="workbook" accept=".xlsx" required></label>
            <small>Choose a blank, single-sheet Excel form up to 2 MB. The system matches report headings and fills the form from registry data.</small>
            <div><button>Upload and use template</button></div>
        </form>
        <div class="form-actions flex flex-wrap gap-3">
            <a href="{{ route('municipal.population-template.sample', ['section' => $section]) }}">Download defense sample</a>
            @if($active?->name)
                <form method="POST" action="{{ route('municipal.population-template.reset') }}">@csrf
                    <input type="hidden" name="section" value="{{ $section }}"><input type="hidden" name="revision" value="{{ $active->revision }}">
                    <button class="secondary-button">Use built-in Excel layout</button>
                </form>
            @endif
        </div>
    </section>
</section>
@endsection
