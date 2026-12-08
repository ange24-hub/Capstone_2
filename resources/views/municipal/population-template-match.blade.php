@extends('layouts.app')
@section('content')
<section class="dashboard-page workspace-page">
    <header class="dashboard-page-header"><x-workspace-heading icon="document"><h1>Match population report fields</h1></x-workspace-heading>
        <p>Choose which report value belongs in each answer cell in {{ $draft['name'] }}. Choose “Leave blank” for an unused box.</p>
    </header>
    @if($errors->any())<p role="alert" class="errors">{{ $errors->first() }}</p>@elseif($draft['issue'])<p role="status">{{ $draft['issue'] }}</p>@endif
    <form class="workflow-card grid gap-4 p-5" method="POST">
        @csrf
        @foreach($draft['mapping']['unknown'] + $draft['mapping']['cells'] as $ref => $value)
            @if(!$draft['issue'] && isset($draft['mapping']['cells'][$ref]))
                <input type="hidden" name="answers[{{ $ref }}]" value="{{ $value }}">
                @continue
            @endif
            <label>{{ $draft['mapping']['unknown'][$ref] ?? ($fields[$value] ?? $value) }} ({{ $ref }})
                <select name="answers[{{ $ref }}]" required>
                    <option value="">Choose a field</option><option value="skip" @selected(old('answers.'.$ref) === 'skip')>Leave blank</option>
                    @foreach($fields as $key => $label)<option value="{{ $key }}" @selected(old('answers.'.$ref, $draft['mapping']['cells'][$ref] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
        @endforeach
        <fieldset id="extra-positions"><legend>Additional answer cells</legend>
            @foreach(old('extra', [[]]) as $i => $entry)
                <div class="form-grid" data-extra-position>
                    <label>Cell address<input name="extra[{{ $i }}][ref]" placeholder="B4" maxlength="10" value="{{ $entry['ref'] ?? '' }}"></label>
                    <label>Report value<select name="extra[{{ $i }}][field]"><option value="">Choose a field</option>
                        @foreach($fields as $key => $label)<option value="{{ $key }}" @selected(($entry['field'] ?? '') === $key)>{{ $label }}</option>@endforeach
                    </select></label>
                </div>
            @endforeach
        </fieldset>
        <div><button class="secondary-button" type="button" id="add-position">Add another cell</button></div>
        @if($draft['section'] !== 'summary')
            <label>Report rows per worksheet<input type="number" name="capacity" min="1" max="1000" required value="{{ old('capacity', $draft['mapping']['capacity']) }}"></label>
        @else<input type="hidden" name="capacity" value="1">@endif
        <div class="form-actions"><button>Use this template</button> <a href="{{ route('municipal.population-template.index', ['section' => $draft['section']]) }}">Cancel</a></div>
    </form>
</section>
<script>
document.getElementById('add-position').addEventListener('click', () => {
    const group = document.getElementById('extra-positions');
    const rows = group.querySelectorAll('[data-extra-position]');
    const row = rows[0].cloneNode(true);
    row.querySelectorAll('[name]').forEach(input => {
        input.name = input.name.replace(/\[\d+\]/, '[' + rows.length + ']');
        input.value = '';
    });
    group.appendChild(row);
    row.querySelector('input').focus();
});
</script>
@endsection
