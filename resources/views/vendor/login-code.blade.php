@extends('layouts.guest')
@section('title', 'Verify Sign-in Code')
@section('content')
<section class="card verify-card vendor-auth-card vendor-auth-card-narrow">
    <header class="verify-head">
        <h1>Enter your sign-in code</h1>
        <p>Enter the six-digit code sent to your registered email. It expires in 15 minutes.</p>
    </header>
    <div class="verify-body">
        @if (isset($rateLimitMessage))
            <div class="alert alert-error" role="alert">{{ $rateLimitMessage }}</div>
        @endif
        @if (session('status'))
            <div class="alert alert-success" role="status">{{ session('status') }}</div>
        @endif
        <form method="POST" action="{{ route('vendor.login.verify') }}" class="vendor-auth-form">
            @csrf
            <div class="field">
                <label for="email">Email address</label>
                <input id="email" name="email" type="email" value="{{ isset($rateLimitMessage) ? $rateLimitEmail : old('email', session('otp_email')) }}" autocomplete="email" required autofocus>
                @error('email') <p class="field-error">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label for="code">Six-digit code</label>
                <input id="code" name="code" type="text" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" data-digits-only value="{{ isset($rateLimitMessage) ? '' : old('code') }}" required>
                @error('code') <p class="field-error">{{ $message }}</p> @enderror
            </div>
            <button type="submit" class="btn btn-primary btn-block">Verify and sign in</button>
        </form>
        <form method="POST" action="{{ route('vendor.login.submit') }}" class="vendor-auth-form" style="margin-top:12px">
            @csrf
            <input type="hidden" name="email" value="{{ isset($rateLimitMessage) ? $rateLimitEmail : old('email', session('otp_email')) }}">
            <button type="submit" class="btn btn-outline btn-block">Send a replacement code</button>
        </form>
        <div class="card-links">
            <a href="{{ route('vendor.login') }}">Use a different email</a>
        </div>
    </div>
</section>
@endsection
