@extends('market-staff.layouts.app')

@section('title', 'Stall Verification')
@section('section', 'Reservations')
@section('heading', 'Stall verification')
@section('subheading', 'Review the reservation details and record your verification decision.')

@section('content')
    @php
        $stall = $verification->stall;
        $reservation = $verification->reservation;
        $status = $verification->staff_verification_status ?: \App\Models\ReservationStall::VERIFICATION_PENDING;
        $statusClass = match ($status) {
            \App\Models\ReservationStall::VERIFICATION_VERIFIED => 'staff-status-verified',
            \App\Models\ReservationStall::VERIFICATION_REJECTED => 'staff-status-rejected',
            default => 'staff-status-pending',
        };
    @endphp

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>{{ $reservation->code }} · {{ $stall?->stall_number ?? 'Stall unavailable' }}</h2>
                <p>{{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }} · {{ $reservation->vendor?->business_type ?: 'Business type not recorded' }}</p>
            </div>
            <span class="staff-status {{ $statusClass }}">{{ $status }}</span>
        </div>

        <div class="staff-vendor-detail-grid">
            <div class="staff-readonly-field">
                <span>Reservation</span>
                <strong>{{ $reservation->code }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Vendor</span>
                <strong>{{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Business type</span>
                <strong>{{ $reservation->vendor?->business_type ?: 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Assigned Market Staff</span>
                <strong>{{ $verification->responsibleStaff?->full_name ?? $marketStaff->full_name }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Stall number</span>
                <strong>{{ $stall?->stall_number ?? 'Stall unavailable' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Map ID</span>
                <strong>{{ $stall?->map_id ?: 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Section / block</span>
                <strong>{{ $stall?->section ?: 'Not recorded' }} · Block {{ $stall?->block_number ?? 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Rental period</span>
                <strong>
                    {{ $verification->start_date?->format('M d, Y') ?? $reservation->start_date?->format('M d, Y') ?? 'Not recorded' }}
                    – {{ $verification->end_date?->format('M d, Y') ?? $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}
                </strong>
            </div>
            <div class="staff-readonly-field">
                <span>Monthly rental rate</span>
                <strong>
                    {{ $verification->monthly_rental_rate !== null
                        ? '₱'.number_format((float) $verification->monthly_rental_rate, 2).'/month'
                        : 'Not recorded' }}
                </strong>
            </div>
            <div class="staff-readonly-field">
                <span>Verification date</span>
                <strong>{{ $verification->staff_verified_at?->format('M d, Y g:i A') ?? 'Not verified' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Verified by</span>
                <strong>{{ $verification->staff_verified_by_name ?: 'Not verified' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Verification remarks</span>
                <strong>{{ $verification->staff_verification_remarks ?: 'No remarks recorded.' }}</strong>
            </div>
        </div>

        @if ($canVerify)
            <form
                method="POST"
                action="{{ route('market-staff.stall-verifications.update', [$verification->reservation_id, $verification->stall_id]) }}"
                class="staff-actions-spaced"
                onsubmit="return confirm(this.querySelector('[name=status]').value === 'Verified' ? 'Submit this stall as verified?' : 'Reject this stall verification and record the reason?')"
            >
                @csrf
                @method('PATCH')
                <div class="staff-form-grid">
                    <div class="staff-form-field">
                        <label for="verification-status">Verification decision <span aria-hidden="true">*</span></label>
                        <select id="verification-status" name="status" required>
                            <option value="">Select a decision</option>
                            @foreach (\App\Models\ReservationStall::SUBMITTABLE_VERIFICATION_STATUSES as $option)
                                <option value="{{ $option }}" @selected(old('status') === $option)>{{ $option }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="staff-form-field">
                        <label for="verification-remarks">Remarks</label>
                        <textarea
                            id="verification-remarks"
                            name="remarks"
                            maxlength="2000"
                            rows="3"
                            placeholder="Required when rejecting; include any follow-up details."
                        >{{ old('remarks') }}</textarea>
                    </div>
                </div>
                <p class="staff-field-hint">A rejected stall can be reviewed again after the issue is addressed. Each submission is recorded in the activity log.</p>
                <button class="staff-button staff-button-primary" type="submit">
                    {{ $status === \App\Models\ReservationStall::VERIFICATION_REJECTED ? 'Resubmit verification' : 'Submit verification' }}
                </button>
            </form>
        @elseif ($reservation->contract_finalization_status === \App\Models\Reservation::CONTRACT_FINALIZED)
            <div class="staff-review-note staff-actions-spaced">
                This rental contract has been finalized. Verification records are read-only.
            </div>
        @else
            <div class="staff-review-note staff-actions-spaced">
                This stall has already been verified. Verification records are read-only.
            </div>
        @endif

        <div class="staff-vendor-actions staff-actions-spaced">
            <a
                class="staff-button staff-button-primary"
                href="{{ route('market-staff.stall-verifications.summary', $verification->reservation_id) }}"
            >
                View Rental Summary
            </a>
            <a class="staff-button staff-button-secondary" href="{{ route('market-staff.stall-verifications.index') }}">Back to stall verifications</a>
        </div>
    </section>
@endsection
