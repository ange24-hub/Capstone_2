@extends('layouts.app')

@section('content')
<section class="dashboard-page workspace-page">
    <header class="dashboard-page-header"><x-workspace-heading icon="form"><h1>{{ $demo ? 'Try the defense sample' : 'Replace the Excel template' }}</h1></x-workspace-heading>
        <p>Use one blank household form on one worksheet. Keep its headings, borders, logos and print settings. Save it as a static .xlsx file, up to 2 MB.</p>
    </header>
    @if($errors->any())<div role="alert" class="errors">{{ $errors->first() }}</div>@endif
    @if($issues)
        <div class="workflow-card p-5" role="status"><strong>Check the layout before using this file.</strong>
            <p>The following locations need review: {{ implode(', ', $issues) }}. Confirm the suggested cells below and fill in any missing positions.</p>
        </div>
    @endif
    <form method="POST" enctype="multipart/form-data" action="{{ route('municipal.rbi-template.preview') }}" class="workflow-card grid gap-5 p-5">
        @csrf
        <input type="hidden" name="version" value="{{ (int) $version->id }}">
        <input type="hidden" name="demo" value="{{ (int) $demo }}">
        @if($draftToken)<input type="hidden" name="from" value="{{ $draftToken }}">@endif
        <label>Template name<input name="name" required maxlength="120" value="{{ old('name', $name) }}" placeholder="e.g. Household form, revision 2027"></label>
        @if($demo)
            <p>The sample includes suggested cells and fictional data for the preview. <a href="{{ route('municipal.rbi-template.sample') }}">Download blank sample</a></p>
        @elseif(!$draftToken)
            <label>Blank Excel workbook<input type="file" name="workbook" required accept=".xlsx"></label>
        @endif
        <div><h2>Match fields to cells</h2>
            <p>Open the blank workbook in Excel. Click an answer box and read its cell address to the left of the formula bar, such as B4. Enter that address beside the matching field below. Leave unused fields blank.</p>
            <p>For a list, enter the first blank cell in each column. The next person uses the row below. Set the number of available rows so additional entries continue on a separate copy of the form.</p>
        </div>
        <div class="form-grid grid gap-4 md:grid-cols-2">
            <label>Resident rows per form<input type="number" name="members" min="1" max="100" required value="{{ old('members', $mapping['members']) }}"></label>
            <label>Deceased rows per form<input type="number" name="deaths" min="1" max="100" required value="{{ old('deaths', $mapping['deaths']) }}"></label>
        </div>
        <div class="form-grid grid gap-4 md:grid-cols-3">
            @foreach($fields as $key => $label)
                <label>{{ $label }}<input name="cells[{{ $key }}]" maxlength="10" value="{{ old('cells.'.$key, $mapping['cells'][$key] ?? '') }}" placeholder="Cell address"></label>
            @endforeach
        </div>
        <div class="form-actions"><button>Create sample preview</button> <a href="{{ route('municipal.rbi-form.index') }}">Cancel</a></div>
    </form>
</section>
@endsection
