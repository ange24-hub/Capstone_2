<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $submission->reference() }} · Barangay {{ $submission->barangay_name }}</title>
    <link rel="stylesheet" href="{{ asset('css/registry-snapshot.css') }}?v={{ filemtime(public_path('css/registry-snapshot.css')) }}">
</head>
<body class="snapshot-preview">
    <main class="registry-snapshot">
        <nav class="snapshot-tools" aria-label="Print controls">
            <a class="snapshot-back" href="{{ route('municipal.registry-submissions.show', $submission) }}">&larr; Back to snapshot</a>
            <button type="button" class="snapshot-action" onclick="window.print()">Print report</button>
        </nav>
        @include('municipal.registry-submissions._snapshot')
    </main>
    <script>window.addEventListener('load', () => window.print(), { once: true });</script>
</body>
</html>
