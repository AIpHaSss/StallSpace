@extends('layouts.guest')

@section('title', 'Market Staff Sign In')

@section('content')
<section class="card">
    <h1>Market Staff Sign In</h1>
    <p class="sub">Sign in to your StallSpace staff account.</p>

    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @error('activation')
        <div class="alert alert-error">{{ $message }}</div>
    @enderror

    <form method="POST" action="{{ route('market-staff.login.submit') }}">
        @csrf

        <div class="field">
            <label for="username">Username</label>
            <input
                id="username"
                name="username"
                type="text"
                value="{{ old('username') }}"
                autocomplete="username"
                maxlength="50"
                required
                autofocus
            >
            @error('username')
                <p class="field-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="field">
            <label for="password">Password</label>
            <input
                id="password"
                name="password"
                type="password"
                autocomplete="current-password"
                required
            >
            @error('password')
                <p class="field-error">{{ $message }}</p>
            @enderror
        </div>

        <button type="submit" class="btn btn-primary btn-block">Sign in</button>
    </form>

    <p class="muted tiny" style="margin-top:16px">
        If you do not have login credentials, contact your Market Administrator.
    </p>
</section>
@endsection
