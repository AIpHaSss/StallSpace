@extends('layouts.guest')
@section('title', 'Vendor Registration')
@section('content')
<section class="card verify-card vendor-auth-card vendor-register-card">
    <header class="verify-head">
        <h1>Vendor registration</h1>
        <p>Your request must be approved by a Market Administrator.</p>
    </header>
    <div class="verify-body">
        @if (session('status'))
            <div class="alert alert-success" role="status">{{ session('status') }}</div>
        @endif
        <div class="notice" role="note">
            <div>
                <strong>Approval is required</strong>
                <p>After approval, use your registered email to request a six-digit sign-in code. No password is needed.</p>
            </div>
        </div>
        <form method="POST" action="{{ route('vendor.register.submit') }}" class="vendor-register-form">
            @csrf
            <fieldset class="vendor-register-section">
                <legend>Your details</legend>
                <div class="vendor-registration-grid">
                    <div class="field">
                        <label for="first_name">First name</label>
                        <input id="first_name" name="first_name" value="{{ old('first_name') }}" maxlength="50" autocomplete="given-name" required>
                        @error('first_name') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="field">
                        <label for="middle_name">Middle name <span class="muted">(optional)</span></label>
                        <input id="middle_name" name="middle_name" value="{{ old('middle_name') }}" maxlength="50" autocomplete="additional-name">
                        @error('middle_name') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="field">
                        <label for="last_name">Last name</label>
                        <input id="last_name" name="last_name" value="{{ old('last_name') }}" maxlength="50" autocomplete="family-name" required>
                        @error('last_name') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="field">
                        <label for="business_name">Business name</label>
                        <input id="business_name" name="business_name" value="{{ old('business_name') }}" maxlength="150" required>
                        @error('business_name') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="field">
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
                        @error('business_type') <p id="business_type-error" class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="field">
                        <label for="contact_number">Mobile number</label>
                        <input id="contact_number" name="contact_number" type="tel" value="{{ old('contact_number') }}" inputmode="numeric" pattern="[0-9]{11}" maxlength="11" autocomplete="tel" data-digits-only required>
                        <p class="hint">Enter exactly 11 digits.</p>
                        @error('contact_number') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="field">
                        <label for="email">Email address</label>
                        <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="100" autocomplete="email" required>
                        @error('email') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="field vendor-registration-field--full">
                        <label for="address">Complete address</label>
                        <input id="address" name="address" value="{{ old('address') }}" maxlength="255" autocomplete="street-address" required>
                        @error('address') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>
            </fieldset>

            <button type="submit" class="btn btn-primary btn-block">Submit for review</button>
        </form>
        <div class="card-links">
            <a href="{{ route('vendor.login') }}">Already registered? Sign in</a>
        </div>
    </div>
</section>
@endsection
