@extends('layouts.app')

@section('content')
<section class="dashboard-page workspace-page">
    <header class="dashboard-page-header">
        <x-workspace-heading icon="form"><h1>Match the remaining headings</h1></x-workspace-heading>
        <p>Choose which RBI answer belongs under each heading in {{ $draft['name'] }}.</p>
    </header>
    @if($errors->any())<div role="alert" class="errors">{{ $errors->first() }}</div>@endif
    <form method="POST" action="{{ route('municipal.rbi-template.match', $token) }}" class="workflow-card grid gap-4 p-5">
        @csrf
        @foreach($draft['unmatched'] as $ref => $field)
            <label>{{ $field['label'] }}
                <select name="answers[{{ $ref }}]" required>
                    <option value="">Choose an RBI field</option>
                    @foreach($options[$ref] as $key => $label)
                        <option value="{{ $key }}" @selected(old('answers.'.$ref) === $key)>{{ $label }}</option>
                    @endforeach
                    <option value="skip" @selected(old('answers.'.$ref) === 'skip')>Leave blank</option>
                </select>
            </label>
        @endforeach
        <div class="form-actions">
            <button>Use this template</button>
            <a href="{{ route('municipal.rbi-template.edit', ['from' => $token]) }}">Adjust cell positions</a>
            <a href="{{ route('municipal.rbi-form.index') }}">Cancel</a>
        </div>
    </form>
</section>
@endsection
