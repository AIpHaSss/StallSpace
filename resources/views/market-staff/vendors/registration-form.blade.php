@extends('market-staff.layouts.app')

@section('title', 'Vendor Registration Request')
@section('section', 'Vendor Management')
@section('heading', 'Submit vendor registration')
@section('subheading', 'Your submission will be reviewed by a Market Administrator. It will not create an operational vendor until approved.')

@section('content')
    <section class="staff-panel">
        <div class="staff-review-note">
            Approval creates a Pending vendor account with email-code sign-in. Required documents must still be submitted and verified before operational actions are available.
        </div>

        <form method="POST" action="{{ route('market-staff.vendor-requests.registration.store') }}">
            @csrf
            <div class="staff-form-grid">
                <div class="staff-form-field">
                    <label for="first_name">First name <span aria-hidden="true">*</span></label>
                    <input id="first_name" name="first_name" value="{{ old('first_name') }}" maxlength="50" autocomplete="given-name" required>
                    @error('first_name') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="middle_name">Middle name</label>
                    <input id="middle_name" name="middle_name" value="{{ old('middle_name') }}" maxlength="50" autocomplete="additional-name">
                    @error('middle_name') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="last_name">Last name <span aria-hidden="true">*</span></label>
                    <input id="last_name" name="last_name" value="{{ old('last_name') }}" maxlength="50" autocomplete="family-name" required>
                    @error('last_name') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="business_name">Business name <span aria-hidden="true">*</span></label>
                    <input id="business_name" name="business_name" value="{{ old('business_name') }}" maxlength="150" required>
                    @error('business_name') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="business_type">Business Type <span class="muted">(optional)</span></label>
                    <select
                        id="business_type"
                        name="business_type"
                        @if ($errors->has('business_type')) aria-invalid="true" aria-describedby="business_type-error" @endif
                    >
                        <option value="">Select business type</option>
                        @foreach (config('vendor.business_types', []) as $businessType)
                            <option value="{{ $businessType }}" @selected(old('business_type') === $businessType)>
                                {{ $businessType }}
                            </option>
                        @endforeach
                    </select>
                    @error('business_type') <p id="business_type-error" class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="contact_number">Mobile number <span aria-hidden="true">*</span></label>
                    <input id="contact_number" name="contact_number" type="tel" value="{{ old('contact_number') }}" inputmode="numeric" pattern="[0-9]{11}" maxlength="11" autocomplete="tel" data-digits-only required>
                    <small class="staff-field-hint">Enter exactly 11 digits.</small>
                    @error('contact_number') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="email">Email address <span aria-hidden="true">*</span></label>
                    <input id="email" type="email" name="email" value="{{ old('email') }}" maxlength="100" autocomplete="email" required>
                    <small class="staff-field-hint">The vendor will use a sign-in code sent to this email after approval.</small>
                    @error('email') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="address">Address <span aria-hidden="true">*</span></label>
                    <input id="address" name="address" value="{{ old('address') }}" maxlength="255" autocomplete="street-address" required>
                    @error('address') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-primary" type="submit">Submit for review</button>
                <a class="staff-button staff-button-secondary" href="{{ route('market-staff.vendors.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
