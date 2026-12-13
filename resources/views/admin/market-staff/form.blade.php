@extends('layouts.admin')

@php
    $editing = $staffMember->exists;
    $activationPending = $editing && $staffMember->activation_required;
    $emailRequired = ! $editing || $activationPending;
    $loginConfigured = $editing
        && $staffMember->hasLoginCredentials()
        && ! $activationPending;

    $pillFor = [
        'Active' => 'pill-green',
        'Inactive' => 'pill-gray',
    ];
@endphp

@section('title', $editing ? 'Edit Market Staff' : 'Add Market Staff')
@section('section', 'Market Staff Management')
@section('heading', $editing ? 'Edit Market Staff' : 'Add Market Staff')

@section('subheading')
    {{ $editing
        ? $staffMember->full_name . ' · Staff record'
        : 'Register a new Market Staff member for Calapan City Market.'
    }}
@endsection

@section('back')
<a class="back-link" href="{{ route('admin.market-staff.index') }}">
    ← Market Staff &nbsp;›&nbsp;
    {{ $editing ? 'Edit staff' : 'Add staff' }}
</a>
@endsection

@section('actions')
@if ($editing)
    <span class="pill {{ $pillFor[$staffMember->status] ?? 'pill-gray' }}">
        {{ $staffMember->status }}
    </span>
@endif
@endsection

@section('content')

<form method="POST"
      action="{{ $editing
          ? route('admin.market-staff.update', $staffMember)
          : route('admin.market-staff.store') }}">

    @csrf

    @if ($editing)
        @method('PUT')
    @endif

    <div class="form-grid">

        {{-- BASIC INFORMATION --}}
        <section class="panel">

            <div class="panel-head">
                <h3>Basic information</h3>
                <span class="muted tiny">* Required fields</span>
            </div>

            <h4>Staff identity</h4>

            <div class="row-2 field">

                <div>
                    <label for="first_name">
                        First name <span class="req">*</span>
                    </label>

                    <input
                        id="first_name"
                        name="first_name"
                        type="text"
                        placeholder="Enter first name"
                        value="{{ old('first_name', $staffMember->first_name) }}"
                        maxlength="50"
                        required
                    >

                    @error('first_name')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="last_name">
                        Last name <span class="req">*</span>
                    </label>

                    <input
                        id="last_name"
                        name="last_name"
                        type="text"
                        placeholder="Enter last name"
                        value="{{ old('last_name', $staffMember->last_name) }}"
                        maxlength="50"
                        required
                    >

                    @error('last_name')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

            </div>

            <h4>Contact information</h4>

            <div class="row-2 field">

                <div>
                    <label for="contact_number">
                        Mobile number
                    </label>

                    <input
                        id="contact_number"
                        name="contact_number"
                        type="tel"
                        inputmode="numeric"
                        maxlength="11"
                        minlength="11"
                        pattern="[0-9]{11}"
                        placeholder="e.g. 09171234567"
                        value="{{ old('contact_number', $staffMember->contact_number) }}"
                        data-digits-only
                        title="Enter exactly 11 digits."
                    >

                    @error('contact_number')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="email">
                        Email address @if ($emailRequired)<span class="req">*</span>@endif
                    </label>

                    <input
                        id="email"
                        name="email"
                        type="email"
                        placeholder="staff@email.com"
                        value="{{ old('email', $staffMember->email) }}"
                        maxlength="100"
                        @if ($emailRequired) required @endif
                    >

                    <p class="hint">
                        Use the staff member's active email address.
                    </p>

                    @error('email')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

            </div>

            <p class="hint">
                The registered email address is used to send the account activation link
                after the account is approved.
            </p>

        </section>

        {{-- STAFF STATUS --}}
        <div>
        <section class="panel">

            <h3>Employment status</h3>

            <div class="field">

                <label for="status">
                    Staff status
                </label>

                @if ($editing && $staffMember->status === 'Active')

                    <input type="hidden" name="status" value="Active">

                    <span class="pill pill-green">Active</span>

                    <p class="hint">
                        To deactivate this staff member, use Transfer
                        Responsibilities on their staff details page.
                        You must select an active replacement first.
                    </p>

                @else

                    <select id="status" name="status" required>

                        <option value="Active"
                            @selected(old('status', $staffMember->status ?? 'Active') === 'Active')>
                            Active
                        </option>

                        <option value="Inactive"
                            @selected(old('status', $staffMember->status ?? 'Active') === 'Inactive')>
                            Inactive
                        </option>

                    </select>

                    <p class="hint">
                        Active staff members who have completed account activation can receive new assignments.
                        Inactive staff members cannot receive new assignments.
                        @unless ($editing)
                            Registering an account as Active approves it and queues an activation email.
                            Inactive accounts receive no activation email until activated by an Admin.
                        @endunless
                    </p>

                @endif

                @error('status')
                    <p class="field-error">{{ $message }}</p>
                @enderror

            </div>

        </section>

        <section class="panel">

            <h3>Staff login</h3>

            @if ($loginConfigured)
                <div class="kv">
                    <span>Login username</span>
                    <b>{{ $staffMember->username }}</b>
                </div>

                <div class="kv">
                    <span>Login credentials</span>
                    <b>Configured</b>
                </div>

                <div class="kv">
                    <span>First-login password change</span>
                    <b>{{ $staffMember->must_change_password ? 'Required' : 'Not required' }}</b>
                </div>

                <div class="field">
                    <label for="password">Reset password</label>
                    <input
                        id="password"
                        name="password"
                        type="password"
                        autocomplete="new-password"
                        placeholder="Leave blank to keep the current password"
                    >
                    <p class="hint">
                        A reset password must be changed at the next login.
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
                    >
                </div>
            @elseif ($activationPending)
                <div class="kv">
                    <span>Generated login username</span>
                    <b>{{ $staffMember->username }}</b>
                </div>
                <p class="hint">
                    The account is awaiting activation. The Staff member must create
                    their own password using the emailed link.
                </p>
            @elseif ($editing)
                <p class="hint">
                    This existing account has no login credentials. You may configure
                    credentials for this legacy account.
                </p>

                <div class="field">
                    <label for="username">Login username</label>
                    <input
                        id="username"
                        name="username"
                        type="text"
                        value="{{ old('username') }}"
                        minlength="3"
                        maxlength="50"
                        pattern="[A-Za-z0-9._-]+"
                        autocomplete="username"
                    >
                    @error('username')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="field">
                    <label for="password">Initial password</label>
                    <input
                        id="password"
                        name="password"
                        type="password"
                        autocomplete="new-password"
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
                    <label for="password_confirmation">Confirm initial password</label>
                    <input
                        id="password_confirmation"
                        name="password_confirmation"
                        type="password"
                        autocomplete="new-password"
                    >
                </div>
            @else
                <p class="hint">
                StallSpace will generate a unique username automatically.
                After approval, an activation link will be sent to the registered email
                so the Staff member can create their own password.
                </p>
            @endif

        </section>

            @if ($editing)

                <section class="panel">

                    <h3>Record information</h3>

                    <div class="kv">
                        <span>Staff ID</span>
                        <b>
                            STAFF-{{ str_pad($staffMember->staff_id, 4, '0', STR_PAD_LEFT) }}
                        </b>
                    </div>

                    <div class="kv">
                        <span>Registered</span>
                        <b>
                            {{ $staffMember->created_at?->format('d M Y') ?? '—' }}
                        </b>
                    </div>

                    <div class="kv">
                        <span>Assigned vendors</span>
                        <b>{{ $staffMember->vendors()->count() }}</b>
                    </div>

                </section>

            @else

                <section class="panel">

                    <h3>Before you save</h3>

                    <p class="muted tiny">
                        Review the staff member's name and contact
                        information before registration.
                    </p>

                    <p class="muted tiny" style="margin-top:10px">
                        A Staff ID will be generated automatically.
                        A login username will be generated automatically.
                    </p>

                </section>

            @endif

        </div>

    </div>

    {{-- FORM FOOTER --}}
    <div class="form-footer">

        <span>
            {{ $editing
                ? 'Changes will update this staff member’s existing record.'
                : 'Review the information before registering the staff member.'
            }}
        </span>

        <div class="actions">

            <a class="btn btn-outline"
               href="{{ route('admin.market-staff.index') }}">
                Cancel
            </a>

            <button type="submit" class="btn btn-primary">
                {{ $editing ? 'Save changes' : 'Register staff' }}
            </button>

        </div>

    </div>

</form>

@endsection
