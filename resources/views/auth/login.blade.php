@extends('layouts.app')

@section('content')
    <div class="portal-access portal-access--login">
    <div class="portal-login-photo">
        <div class="portal-access-brand">
            <span class="seal-crop"><img src="{{ asset('images/tomas-oppus-seal.png') }}" alt=""></span>
            <div><span>Municipality of</span><strong>Tomas Oppus</strong></div>
        </div>
    </div>
    <section class="portal-access-form" aria-labelledby="sign-in-title">
        <div class="portal-access-heading">
            <h1 id="sign-in-title">Sign in</h1>
            <p>Access your resident or staff account.</p>
        </div>

        @if (session('status'))
            <div class="success rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900" role="status">{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="errors rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert" id="login-errors">
                <strong>Unable to sign in</strong>
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('login.store') }}">
            @csrf

            <label for="login">Email or staff ID</label>
            <input id="login" name="login" type="text" value="{{ old('login', old('email')) }}" autocomplete="username" @if($errors->hasAny(['login', 'email'])) aria-invalid="true" aria-describedby="login-errors" @endif required>

            <label for="password">Password</label>
            <x-password-control field-id="password">
                <input id="password" name="password" type="password" autocomplete="current-password" @error('password') aria-invalid="true" aria-describedby="login-errors" @enderror required>
            </x-password-control>

            <div class="portal-login-options">
                <label for="remember"><input id="remember" name="remember" type="checkbox" value="1" @checked(old('remember'))> Remember me</label>
                <a href="{{ route('password.request') }}">Forgot password?</a>
            </div>

            <button class="primary-block" type="submit">Sign in <x-app-icon name="arrow-right" /></button>
        </form>

        <p class="form-footer">No account yet? <a href="{{ route('register') }}">Create an account</a></p>
    </section>
    </div>
@endsection
