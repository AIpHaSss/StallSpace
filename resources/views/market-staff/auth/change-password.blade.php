@extends('layouts.guest')

@section('title', 'Change Password')

@section('content')
<section class="card">
    <h1>Change your password</h1>
    <p class="sub">
        Hello {{ $marketStaff->full_name }}. Set a new password before continuing.
    </p>

    @if ($marketStaff->must_change_password)
        <div class="alert alert-error">
            A password change is required before you can access the staff portal.
        </div>
    @endif

    <form method="POST" action="{{ route('market-staff.password.update') }}">
        @csrf
        @method('PUT')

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

        <button type="submit" class="btn btn-primary btn-block">Update password</button>
    </form>

    <form method="POST" action="{{ route('market-staff.logout') }}" style="margin-top:12px">
        @csrf
        <button type="submit" class="btn btn-outline btn-block">Sign out</button>
    </form>
</section>
@endsection
