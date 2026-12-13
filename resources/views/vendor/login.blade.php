@extends('layouts.guest')
@section('title', 'Vendor Sign In')
@section('content')
<section class="card verify-card vendor-auth-card vendor-auth-card-narrow">
    <header class="verify-head">
        <h1>Vendor sign in</h1>
        <p>Request a six-digit sign-in code using your registered email address.</p>
    </header>
    <div class="verify-body">
        @if (isset($rateLimitMessage))
            <div class="alert alert-error" role="alert">{{ $rateLimitMessage }}</div>
        @endif
        @if (session('status'))
            <div class="alert alert-success">{{ session('status') }}</div>
        @endif
        <form method="POST" action="{{ route('vendor.login.submit') }}" class="vendor-auth-form">
            @csrf
            <div class="field">
                <label for="email">Email address</label>
                <input id="email" name="email" type="email" value="{{ isset($rateLimitMessage) ? $rateLimitEmail : old('email') }}" autocomplete="email" required autofocus>
                @error('email') <p class="field-error">{{ $message }}</p> @enderror
            </div>
            <button type="submit" class="btn btn-primary btn-block">Email me a sign-in code</button>
        </form>
        <div class="card-links">
            <a href="{{ route('vendor.register') }}">Create an account</a>
        </div>
    </div>
</section>
@endsection
