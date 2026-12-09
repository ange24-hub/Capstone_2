@extends('layouts.app')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/registry-snapshot.css') }}?v={{ filemtime(public_path('css/registry-snapshot.css')) }}">
@endpush

@section('content')
<section class="registry-snapshot" aria-labelledby="registry-submission-title">
    <div class="snapshot-tools">
        <a class="snapshot-back" href="{{ route('municipal.registry-submissions.index') }}"><span aria-hidden="true">&larr;</span> Back to submissions</a>
        <div class="snapshot-actions">
            <a class="snapshot-action" target="_blank" rel="noopener" href="{{ route('municipal.registry-submissions.show', ['submission' => $submission, 'print' => 1]) }}"><x-app-icon name="print" /> Print</a>
            <details class="snapshot-download">
                <summary class="snapshot-action"><x-app-icon name="download" /> Download <x-app-icon name="chevron-down" /></summary>
                <ul>
                    @foreach (['pdf' => 'PDF (.pdf)', 'docx' => 'Word (.docx)', 'xlsx' => 'Excel (.xlsx)', 'csv' => 'CSV (.csv)'] as $format => $label)
                        <li><a href="{{ route('municipal.registry-submissions.download', ['submission' => $submission, 'format' => $format]) }}">{{ $label }}</a></li>
                    @endforeach
                </ul>
            </details>
        </div>
    </div>
    @include('municipal.registry-submissions._snapshot')
</section>
@endsection
