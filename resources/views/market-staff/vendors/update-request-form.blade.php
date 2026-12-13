@extends('market-staff.layouts.app')

@section('title', 'Request Vendor Information Update')
@section('section', 'Vendor Management')
@section('heading', 'Request vendor information update')
@section('subheading', 'The existing vendor record will remain unchanged unless a Market Administrator approves your request.')

@section('content')
    @php
        $businessTypes = config('vendor.business_types', []);
        $selectedBusinessType = old('business_type', $vendor->business_type);
        $legacyBusinessType = filled($vendor->business_type)
            && ! in_array($vendor->business_type, $businessTypes, true)
            ? $vendor->business_type
            : null;
    @endphp

    <section class="staff-panel">
        <div class="staff-request-meta">
            <span>Vendor #{{ $vendor->vendor_id }}</span>
            <span>{{ $vendor->full_name }}</span>
            <span>Current status: {{ $vendor->status }}</span>
        </div>

        <form method="POST" action="{{ route('market-staff.vendor-requests.update.store', $vendor->vendor_id) }}">
            @csrf
            <div class="staff-form-grid">
                <div class="staff-form-field">
                    <label for="first_name">First name <span aria-hidden="true">*</span></label>
                    <input id="first_name" name="first_name" value="{{ old('first_name', $vendor->first_name) }}" maxlength="50" required>
                    @error('first_name') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="middle_name">Middle name</label>
                    <input id="middle_name" name="middle_name" value="{{ old('middle_name', $vendor->middle_name) }}" maxlength="50">
                    @error('middle_name') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="last_name">Last name <span aria-hidden="true">*</span></label>
                    <input id="last_name" name="last_name" value="{{ old('last_name', $vendor->last_name) }}" maxlength="50" required>
                    @error('last_name') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="business_name">Business name <span aria-hidden="true">*</span></label>
                    <input id="business_name" name="business_name" value="{{ old('business_name', $vendor->business_name) }}" maxlength="150" required>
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
                        @if ($legacyBusinessType !== null)
                            <option value="{{ $legacyBusinessType }}" @selected($selectedBusinessType === $legacyBusinessType)>
                                {{ $legacyBusinessType }} (legacy)
                            </option>
                        @endif
                        @foreach ($businessTypes as $businessType)
                            <option value="{{ $businessType }}" @selected($selectedBusinessType === $businessType)>
                                {{ $businessType }}
                            </option>
                        @endforeach
                    </select>
                    @error('business_type') <p id="business_type-error" class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="contact_number">Mobile number <span aria-hidden="true">*</span></label>
                    <input id="contact_number" name="contact_number" type="tel" value="{{ old('contact_number', $vendor->contact_number) }}" inputmode="numeric" pattern="[0-9]{11}" maxlength="11" data-digits-only required>
                    <small class="staff-field-hint">Enter exactly 11 digits.</small>
                    @error('contact_number') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="email">Email address</label>
                    <input id="email" type="email" name="email" value="{{ old('email', $vendor->email) }}" maxlength="100">
                    @error('email') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
                <div class="staff-form-field">
                    <label for="address">Address <span aria-hidden="true">*</span></label>
                    <input id="address" name="address" value="{{ old('address', $vendor->address) }}" maxlength="255" required>
                    @error('address') <p class="staff-field-error">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-primary" type="submit">Submit update request</button>
                <a class="staff-button staff-button-secondary" href="{{ route('market-staff.vendors.show', $vendor->vendor_id) }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
