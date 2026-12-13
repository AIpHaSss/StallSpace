@extends('super-admin.layouts.app')

@section('title', 'Reset Administrator Password')
@section('section', 'Administrator Management')
@section('heading', 'Reset Administrator Password')
@section('subheading', 'Set a new password without displaying or sending the existing credentials.')

@section('content')
    @include('super-admin.administrators._feedback')

    <section class="panel form-card">
        <p>Account: <strong>{{ $administrator->first_name }} {{ $administrator->last_name }}</strong> · Login ID: {{ $administrator->loginId() }} · Username: {{ $administrator->username }}</p>
        <form method="POST" action="{{ route('super-admin.administrators.password.update', $administrator->admin_id) }}" data-loading>
            @csrf
            @method('PUT')

            <div class="form-grid" style="margin-top: 20px;">
                <div class="form-field">
                    <label for="password">New password</label>
                    <input id="password" name="password" type="password" minlength="12" maxlength="255" autocomplete="new-password" required>
                    <span class="form-help">At least 12 characters with uppercase, lowercase, a number, and a symbol.</span>
                    @error('password')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="password_confirmation">Confirm new password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="255" autocomplete="new-password" required>
                </div>
            </div>

            <div class="form-actions">
                <button class="button" type="submit" data-loading-label="Resetting...">Reset password</button>
                <a class="button secondary" href="{{ route('super-admin.administrators.show', $administrator->admin_id) }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
