@extends('layouts.app')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/rbi-certification.css') }}">
@endpush
@push('scripts')
    <script src="{{ asset('js/signature-preview.js') }}" defer></script>
    <script src="{{ asset('js/rbi-signatures.js') }}?v={{ filemtime(public_path('js/rbi-signatures.js')) }}" defer></script>
@endpush
@section('content')
    <section class="rbi-certification">
        <h1>Sign monthly new inhabitants report</h1>
        <p>{{ $barangay->name }} &middot; {{ $month }}</p>
        @if($errors->any())<div role="alert" class="errors"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        <form method="post" enctype="multipart/form-data" action="{{ route('registry.new-inhabitant-monthly-reports.submit', $month) }}">
            @csrf
            @include('rbi-updates.forms._certification', ['collectSignatures' => true])
            <button type="submit">Submit to Municipal DILG</button>
        </form>
    </section>
@endsection
