@extends('layouts.guest')

@section('title', 'Activate Market Staff Account')

@section('content')
<section class="card">
    <h1>Create your password</h1>
    <p class="sub">Set a password to activate your StallSpace Market Staff account.</p>

    @error('activation')
        <div class="alert alert-error">{{ $message }}</div>
    @enderror

    <form method="POST" action="{{ route('market-staff.activation.submit', ['token' => request()->route('token')]) }}">
        @csrf

        <div class="field">
            <label for="password">New password</label>
            <input
                id="password"
                name="password"
                type="password"
                autocomplete="new-password"
                required
                autofocus
            >
            <p class="hint">
                At least {{ app(\App\Support\SystemSettings::class)->minimumPasswordLength() }}
                characters, including uppercase, lowercase, a number, and a symbol.
            </p>
            @error('password')
                <p class="field-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="field">
            <label for="password_confirmation">Confirm new password</label>
            <input
                id="password_confirmation"
                name="password_confirmation"
                type="password"
                autocomplete="new-password"
                required
            >
        </div>

        <button type="submit" class="btn btn-primary btn-block">Activate account</button>
    </form>
</section>
@endsection
