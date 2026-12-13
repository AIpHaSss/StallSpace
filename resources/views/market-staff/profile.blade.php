@extends('market-staff.layouts.app')

@section('title', 'My Profile')
@section('section', 'Account')
@section('heading', 'My Profile')
@section('subheading', 'Review your account information and update your contact details.')

@section('content')
    <div class="staff-profile-grid">
        <section class="staff-panel">
            <div class="staff-section-heading">
                <div>
                    <h2>Personal information</h2>
                    <p>Your name and login username are managed by your Market Administrator.</p>
                </div>
            </div>

            <div class="staff-readonly-grid">
                <div class="staff-readonly-field">
                    <span>Staff name</span>
                    <strong>{{ $marketStaff->full_name }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Username</span>
                    <strong>{{ $marketStaff->username }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Account status</span>
                    <strong>
                        <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($marketStaff->status) }}">
                            {{ $marketStaff->status }}
                        </span>
                    </strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Account created</span>
                    <strong>{{ $marketStaff->created_at?->format('M d, Y') ?? 'Not available' }}</strong>
                </div>
            </div>
        </section>

        <section class="staff-panel">
            <div class="staff-section-heading">
                <div>
                    <h2>Contact details</h2>
                    <p>Only your email address and contact number can be changed here.</p>
                </div>
            </div>

            <form method="POST" action="{{ route('market-staff.profile.update') }}">
                @csrf
                @method('PUT')

                <div class="staff-form-field">
                    <label for="email">Email address</label>
                    <input
                        id="email"
                        name="email"
                        type="email"
                        value="{{ old('email', $marketStaff->email) }}"
                        maxlength="100"
                        autocomplete="email"
                    >
                    @error('email')
                        <p class="staff-field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="staff-form-field">
                    <label for="contact_number">Contact number</label>
                    <input
                        id="contact_number"
                        name="contact_number"
                        type="tel"
                        value="{{ old('contact_number', $marketStaff->contact_number) }}"
                        maxlength="11"
                        inputmode="numeric"
                        autocomplete="tel"
                        pattern="[0-9]{11}"
                        data-digits-only
                    >
                    <small class="staff-field-hint">Enter 11 digits, or leave this blank.</small>
                    @error('contact_number')
                        <p class="staff-field-error">{{ $message }}</p>
                    @enderror
                </div>

                <button class="staff-button staff-button-primary" type="submit">Save contact details</button>
            </form>
        </section>

        <section class="staff-panel staff-account-panel">
            <div class="staff-section-heading">
                <div>
                    <h2>Account security</h2>
                    <p>Update your password through the dedicated password-change page.</p>
                </div>
            </div>
            <a class="staff-button staff-button-secondary" href="{{ route('market-staff.password.edit') }}">
                Change password
            </a>
            <p class="staff-muted staff-security-note">
                Your staff ID, account status, assignments, and username cannot be changed from this page.
            </p>
        </section>
    </div>
@endsection
