@extends('layouts.app')

@section('content')
<section class="dashboard-page workspace-page">
    <header class="dashboard-page-header"><x-workspace-heading icon="form"><h1>Review {{ $draft['name'] }}</h1></x-workspace-heading>
        <p>Open the filled preview in Excel to check the layout and print settings. All preview answers are fictional.</p>
    </header>
    @if($errors->any())<div role="alert" class="errors">{{ $errors->first() }}</div>@endif
    <div class="workflow-card p-5">
        <a class="button" href="{{ route('municipal.rbi-template.review', ['token' => $token, 'download' => 1]) }}">Download filled preview</a>
        <a class="button secondary-button" href="{{ route('municipal.rbi-template.edit', ['from' => $token]) }}">Adjust cell positions</a>
        <table><thead><tr><th>Field</th><th>First cell</th><th>Sample answer</th></tr></thead><tbody>
            @foreach($draft['mapping']['cells'] as $key => $cell)
                <tr><th scope="row">{{ $fields[$key] }}</th><td>{{ $cell }}</td><td>{{ $entries[$cell] }}</td></tr>
            @endforeach
        </tbody></table>
    </div>
    <form class="workflow-card p-5" method="POST" action="{{ route('municipal.rbi-template.activate', $token) }}">
        @csrf
        <p>Activation applies this Excel layout to new monthly reports in every barangay. Previewing alone leaves the active template in place.</p>
        <button>Use this template</button> <a href="{{ route('municipal.rbi-form.index') }}">Return to settings</a>
    </form>
</section>
@endsection
