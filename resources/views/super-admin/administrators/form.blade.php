@extends('super-admin.layouts.app')

@section('title', $isEditing ? 'Edit Administrator' : 'Create Administrator')
@section('section', 'Administrator Management')
@section('heading', $isEditing ? 'Edit Administrator' : 'Create Administrator')
@section('subheading', $isEditing ? 'Update profile information without changing the existing password.' : 'Create an active Market Administrator account.')

@section('content')
    @include('super-admin.administrators._feedback')

    <section class="panel form-card">
        <form method="POST"
              action="{{ $isEditing ? route('super-admin.administrators.update', $administrator->admin_id) : route('super-admin.administrators.store') }}"
              data-loading>
            @csrf
            @if ($isEditing)
                @method('PUT')
            @endif

            <div class="form-grid">
                @if ($isEditing)
                    <div class="form-field full">
                        <label>Login ID</label>
                        <span class="form-help">{{ $administrator->loginId() }}</span>
                    </div>
                @else
                    <p class="form-help form-field full">A Login ID will be generated after the account is created.</p>
                @endif
                <div class="form-field">
                    <label for="first_name">First name</label>
                    <input id="first_name" name="first_name" type="text" maxlength="50" value="{{ old('first_name', $administrator->first_name) }}" autocomplete="given-name" required>
                    @error('first_name')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="last_name">Last name</label>
                    <input id="last_name" name="last_name" type="text" maxlength="50" value="{{ old('last_name', $administrator->last_name) }}" autocomplete="family-name" required>
                    @error('last_name')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field full">
                    <label for="username">Username</label>
                    <input id="username" name="username" type="text" maxlength="50" value="{{ old('username', $administrator->username) }}" autocomplete="username" required>
                    @error('username')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                @unless ($isEditing)
                    <div class="form-field">
                        <label for="password">Password</label>
                        <input id="password" name="password" type="password" minlength="12" maxlength="255" autocomplete="new-password" required>
                        <span class="form-help">At least 12 characters with uppercase, lowercase, a number, and a symbol.</span>
                        @error('password')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-field">
                        <label for="password_confirmation">Confirm password</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="255" autocomplete="new-password" required>
                    </div>
                @endunless
            </div>

            <div class="form-actions">
                <button class="button" type="submit" data-loading-label="{{ $isEditing ? 'Saving...' : 'Creating...' }}">
                    {{ $isEditing ? 'Save changes' : 'Create account' }}
                </button>
                <a class="button secondary" href="{{ $isEditing ? route('super-admin.administrators.show', $administrator->admin_id) : route('super-admin.administrators.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
