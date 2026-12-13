@extends('layouts.admin')

@section('title', 'Reservation Request #'.$reservationRequest->request_id)
@section('section', 'Reservation Management')
@section('heading', 'Reservation request details')
@section('subheading', 'Review the submitted terms and decision history.')

@section('back')
    <a class="btn btn-soft btn-sm" href="{{ route('admin.reservation-requests.index') }}">← Back to reservation requests</a>
@endsection

@section('content')
    @php
        $statusClass = [
            'Pending' => 'pill-yellow',
            'Approved' => 'pill-green',
            'Rejected' => 'pill-red',
        ][$reservationRequest->request_status] ?? 'pill-gray';
        $vendor = $reservationRequest->vendor;
        $responsibilitiesByStall = $reservationRequest->stallResponsibilities->keyBy('stall_id');
        $responsibilityLabel = $reservationRequest->request_status === \App\Models\ReservationRequest::STATUS_PENDING
            ? 'Current responsible Market Staff'
            : 'Responsible Market Staff at decision';
        $firstStall = $reservationRequest->stalls->first();
        $contractMonths = $firstStall?->pivot?->rental_months;
    @endphp

    <div class="reservation-request-details">
        @if ($errors->any())
            <div class="alert alert-error rr-validation-alert">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <section class="panel rr-overview" aria-label="Reservation request overview">
            <div class="rr-overview-main">
                <p class="rr-eyebrow">Reservation request</p>
                <div class="rr-overview-title">
                    <h2>Request #{{ $reservationRequest->request_id }}</h2>
                    <span class="pill {{ $statusClass }}">{{ $reservationRequest->request_status }}</span>
                </div>
                <p class="rr-vendor-summary">
                    {{ $vendor?->full_name ?? 'Vendor record unavailable' }}
                </p>
                <div class="rr-overview-meta">
                    <span>
                        <small>Submitted</small>
                        <strong>{{ $reservationRequest->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</strong>
                    </span>
                    <span>
                        <small>Submitted by</small>
                        @if ($reservationRequest->request_source === 'vendor')
                            <strong>Vendor (self-submitted) · #{{ $reservationRequest->vendor_id }}</strong>
                        @else
                            <strong>{{ $reservationRequest->staff?->full_name ?? 'Staff record unavailable' }} · Market Staff ID #{{ $reservationRequest->staff_id }}</strong>
                        @endif
                    </span>
                    <span>
                        <small>Original request coordinator</small>
                        <strong>{{ $reservationRequest->staff?->full_name ?? 'Not recorded' }}</strong>
                        <small>{{ $reservationRequest->staff?->status ?? 'Coordinator record unavailable' }}</small>
                    </span>
                    <span>
                        <small>Requested stalls</small>
                        <strong>{{ $reservationRequest->stalls->count() }}</strong>
                    </span>
                </div>
            </div>
            <div class="rr-overview-total">
                <small>Estimated rental total</small>
                <strong>₱{{ number_format($reservationRequest->estimated_total, 2) }}</strong>
                <span>Based on submitted per-stall estimates</span>
            </div>
        </section>

        @if ($reservationRequest->request_status === \App\Models\ReservationRequest::STATUS_PENDING)
            <section class="rr-review-actions" aria-labelledby="rr-review-actions-title">
                <div class="rr-section-heading">
                    <div>
                        <p class="rr-eyebrow">Decision required</p>
                        <h2 id="rr-review-actions-title">Review this request</h2>
                    </div>
                    <span class="pill pill-yellow">Pending review</span>
                </div>

                <div class="rr-action-grid">
                    <article class="rr-action-card rr-action-card-approve">
                        <div>
                            <span class="rr-action-kicker">Approval</span>
                            <h3>Approve and confirm</h3>
                            <p>Approve the request and create its confirmed reservation.</p>
                        </div>
                        <form
                            method="POST"
                            action="{{ route('admin.reservation-requests.approve', $reservationRequest->request_id) }}"
                            onsubmit="if (!confirm('Approve this request and create a confirmed reservation?')) return false; this.querySelector('button[type=submit]').disabled = true;"
                        >
                            @csrf
                            <div class="field">
                                <label for="approval-review-remarks">Approval remarks <span class="muted">(optional)</span></label>
                                <textarea id="approval-review-remarks" name="review_remarks" maxlength="1000" rows="3">{{ old('review_remarks') }}</textarea>
                                @error('review_remarks') <small class="error">{{ $message }}</small> @enderror
                            </div>
                            <button class="btn btn-primary rr-action-button" type="submit">Approve and confirm reservation</button>
                        </form>
                    </article>

                    <article class="rr-action-card rr-action-card-reject">
                        <div>
                            <span class="rr-action-kicker">Rejection</span>
                            <h3>Reject request</h3>
                            <p>Provide a reason so the submitter understands the decision.</p>
                        </div>
                        <form
                            method="POST"
                            action="{{ route('admin.reservation-requests.reject', $reservationRequest->request_id) }}"
                            onsubmit="if (!confirm('Reject this reservation request?')) return false; this.querySelector('button[type=submit]').disabled = true;"
                        >
                            @csrf
                            <div class="field">
                                <label for="rejection-review-remarks">Rejection remarks <span class="required">*</span></label>
                                <textarea id="rejection-review-remarks" name="review_remarks" maxlength="1000" rows="3" required>{{ old('review_remarks') }}</textarea>
                                @error('review_remarks') <small class="error">{{ $message }}</small> @enderror
                            </div>
                            <button class="btn btn-danger rr-action-button" type="submit">Reject request</button>
                        </form>
                    </article>
                </div>
            </section>
        @endif

        <section class="panel rr-section" aria-labelledby="rr-vendor-title">
            <div class="rr-section-heading">
                <div>
                    <p class="rr-eyebrow">Submitter details</p>
                    <h2 id="rr-vendor-title">Vendor information</h2>
                </div>
                @if ($vendor)
                    <span class="pill {{ ['Active' => 'pill-green', 'Pending' => 'pill-yellow', 'Inactive' => 'pill-gray'][$vendor->status] ?? 'pill-gray' }}">
                        {{ $vendor->status }}
                    </span>
                @endif
            </div>

            @if ($vendor)
                <div class="rr-info-grid">
                    <div class="rr-info-item">
                        <span>Vendor name</span>
                        <strong>{{ $vendor->full_name }}</strong>
                    </div>
                    <div class="rr-info-item">
                        <span>Vendor ID</span>
                        <strong>#{{ $vendor->vendor_id }}</strong>
                    </div>
                    <div class="rr-info-item">
                        <span>Business name</span>
                        <strong>{{ $vendor->business_name ?: 'Not provided' }}</strong>
                    </div>
                    <div class="rr-info-item">
                        <span>Business type</span>
                        <strong>{{ $vendor->business_type ?: 'Not provided' }}</strong>
                    </div>
                    <div class="rr-info-item">
                        <span>Contact number</span>
                        <strong>{{ $vendor->contact_number ?: 'Not provided' }}</strong>
                    </div>
                    <div class="rr-info-item">
                        <span>Email address</span>
                        <strong>{{ $vendor->email ?: 'Not provided' }}</strong>
                    </div>
                    <div class="rr-info-item rr-info-wide">
                        <span>Business address</span>
                        <strong>{{ $vendor->address ?: 'Not provided' }}</strong>
                    </div>
                </div>
            @else
                <p class="rr-empty-state">Vendor record is unavailable.</p>
            @endif
        </section>

        <section class="panel rr-section" aria-labelledby="rr-details-title">
            <div class="rr-section-heading">
                <div>
                    <p class="rr-eyebrow">Dates and terms</p>
                    <h2 id="rr-details-title">Requested reservation</h2>
                </div>
            </div>

            <div class="rr-request-grid">
                <div class="rr-info-item">
                    <span>Reservation date</span>
                    <strong>{{ $reservationRequest->reservation_date?->format('M d, Y') ?? 'Not available' }}</strong>
                </div>
                <div class="rr-info-item">
                    <span>Rental start date</span>
                    <strong>{{ $reservationRequest->start_date?->format('M d, Y') ?? 'Not available' }}</strong>
                </div>
                <div class="rr-info-item">
                    <span>Rental end date</span>
                    <strong>{{ $reservationRequest->end_date?->format('M d, Y') ?? 'Open-ended' }}</strong>
                </div>
                <div class="rr-info-item">
                    <span>Contract duration</span>
                    <strong>{{ $contractMonths ? $contractMonths.' months' : 'Not recorded' }}</strong>
                </div>
                <div class="rr-info-item">
                    <span>Submitted</span>
                    <strong>{{ $reservationRequest->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</strong>
                </div>
            </div>

            <div class="rr-installment-note" role="note">
                <strong>Rental installments</strong>
                <p>
                    Rental installments are monthly. The first installment is due one month after the rental start date, with later installments due monthly.
                    The installment schedule and exact due dates are generated when the Administrator finalizes the contract.
                </p>
            </div>

            <div class="rr-section-heading rr-table-heading">
                <div>
                    <p class="rr-eyebrow">Estimated costs</p>
                    <h2>Rental summary by stall</h2>
                </div>
                <span class="rr-table-count">{{ $reservationRequest->stalls->count() }} {{ \Illuminate\Support\Str::plural('stall', $reservationRequest->stalls->count()) }}</span>
            </div>

            <div class="table-wrap rr-rental-table-wrap">
                <table class="table rr-rental-table">
                    <thead>
                        <tr>
                            <th>Stall number</th>
                            <th>Map ID</th>
                            <th>Section / block</th>
                            <th>Rental period</th>
                            <th>Duration</th>
                            <th>Monthly rental rate</th>
                            <th>Total amount</th>
                            <th>{{ $responsibilityLabel }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($reservationRequest->stalls as $stall)
                            @php
                                $responsibility = $responsibilitiesByStall->get($stall->stall_id);
                                $responsibleStaff = $responsibility?->responsibleStaff;
                                $currentStallStaff = $stall->staff;
                                $responsibilityIsCurrent = $responsibility
                                    && $responsibleStaff?->isEligibleForResponsibilities()
                                    && (int) $responsibleStaff->staff_id === (int) $stall->staff_id;
                                $eligibleStaffForStall = $eligibleResponsibilityStaff
                                    ->where('staff_id', $stall->staff_id);
                            @endphp
                            <tr>
                                <td>
                                    <strong>{{ $stall->stall_number }}</strong>
                                    @if ($stall->stall_type)
                                        <small>{{ $stall->stall_type }}</small>
                                    @endif
                                </td>
                                <td>{{ $stall->map_id ?: 'Not recorded' }}</td>
                                <td>
                                    {{ $stall->section ?: 'Not recorded' }}
                                    <small>Block {{ $stall->block_number ?? 'Not recorded' }}</small>
                                </td>
                                <td>
                                    <strong>{{ $stall->pivot->start_date?->format('M d, Y') ?? $reservationRequest->start_date?->format('M d, Y') ?? 'Not available' }}</strong>
                                    <small>to {{ $stall->pivot->end_date?->format('M d, Y') ?? 'Open-ended' }}</small>
                                </td>
                                <td>{{ $stall->pivot->rental_months ?? 'Not recorded' }} months</td>
                                <td class="rr-currency">
                                    @if ($stall->pivot->monthly_rental_rate !== null)
                                        ₱{{ number_format((float) $stall->pivot->monthly_rental_rate, 2) }}<small>/month</small>
                                    @else
                                        Not recorded for this request
                                    @endif
                                </td>
                                <td class="rr-currency">₱{{ number_format((float) $stall->pivot->rental_amount, 2) }}</td>
                                <td>
                                    <strong>{{ $responsibleStaff?->full_name ?? 'Unassigned' }}</strong>
                                    <small>
                                        @if ($responsibleStaff)
                                            {{ $responsibleStaff->status }}
                                            · {{ $responsibleStaff->activation_required ? 'Activation pending' : 'Activated' }}
                                        @else
                                            No responsible Staff record
                                        @endif
                                    </small>
                                    <small>
                                        Current Stall owner:
                                        {{ $currentStallStaff?->full_name ?? 'Unassigned' }}
                                        @if ($currentStallStaff)
                                            · {{ $currentStallStaff->status }}
                                            · {{ $currentStallStaff->activation_required ? 'Activation pending' : 'Activated' }}
                                        @endif
                                    </small>
                                    @if (
                                        $reservationRequest->request_status === \App\Models\ReservationRequest::STATUS_PENDING
                                        && ! $responsibilityIsCurrent
                                    )
                                        @if ($eligibleStaffForStall->isNotEmpty())
                                            <form
                                                method="POST"
                                                action="{{ route('admin.reservation-requests.stalls.responsible-staff', [$reservationRequest->request_id, $stall->stall_id]) }}"
                                                style="display:grid;gap:6px;min-width:190px;margin-top:8px;"
                                            >
                                                @csrf
                                                @method('PATCH')
                                                <label class="sr-only" for="request-staff-{{ $stall->stall_id }}">
                                                    Repair responsible Staff for stall {{ $stall->stall_number }}
                                                </label>
                                                <select id="request-staff-{{ $stall->stall_id }}" name="responsible_staff_id" required>
                                                    <option value="">Select current Stall owner</option>
                                                    @foreach ($eligibleStaffForStall as $eligibleStaffMember)
                                                        <option value="{{ $eligibleStaffMember->staff_id }}">
                                                            {{ $eligibleStaffMember->full_name }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                                <button class="btn btn-outline btn-sm" type="submit">Repair responsibility</button>
                                            </form>
                                        @else
                                            <small>The current Stall owner is not eligible. Repair the Stall or block assignment first.</small>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="empty">No requested stalls are recorded.</td></tr>
                        @endforelse
                    </tbody>
                    @if ($reservationRequest->stalls->isNotEmpty())
                        <tfoot>
                            <tr>
                                <th colspan="7">Estimated total rental amount</th>
                                <th class="rr-currency">₱{{ number_format($reservationRequest->estimated_total, 2) }}</th>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>

            <div class="rr-original-remarks">
                <span class="rr-eyebrow">Original remarks from {{ $reservationRequest->request_source === 'vendor' ? 'Vendor' : 'Market Staff' }}</span>
                <p>{{ $reservationRequest->requested_remarks ?: 'No remarks provided.' }}</p>
            </div>
        </section>

        <div class="rr-history-grid">
            <section class="panel rr-section" aria-labelledby="rr-history-title">
                <div class="rr-section-heading">
                    <div>
                        <p class="rr-eyebrow">Decision record</p>
                        <h2 id="rr-history-title">Review history</h2>
                    </div>
                    <span class="pill {{ $statusClass }}">{{ $reservationRequest->request_status }}</span>
                </div>

                @if ($reservationRequest->reviewer || $reservationRequest->reviewed_at || $reservationRequest->review_remarks)
                    <ol class="rr-timeline">
                        <li>
                            <span class="rr-timeline-marker" aria-hidden="true"></span>
                            <div>
                                <strong>
                                    @if ($reservationRequest->reviewer)
                                        {{ trim($reservationRequest->reviewer->first_name.' '.$reservationRequest->reviewer->last_name) }}
                                        <small>Administrator ID #{{ $reservationRequest->reviewer_admin_id }}</small>
                                    @else
                                        Administrator record unavailable
                                    @endif
                                </strong>
                                <time>{{ $reservationRequest->reviewed_at?->format('M d, Y g:i A') ?? 'Not recorded' }}</time>
                                <p>{{ $reservationRequest->review_remarks ?: 'No review remarks recorded.' }}</p>
                            </div>
                        </li>
                    </ol>
                @else
                    <p class="rr-empty-state">No review information has been recorded.</p>
                @endif
            </section>

            @if ($reservationRequest->reservation_id || $reservationRequest->reservation)
                <section class="panel rr-section" aria-labelledby="rr-result-title">
                    <div class="rr-section-heading">
                        <div>
                            <p class="rr-eyebrow">Approval outcome</p>
                            <h2 id="rr-result-title">Resulting reservation</h2>
                        </div>
                    </div>
                    @if ($reservationRequest->reservation)
                        <p class="rr-result-code">{{ $reservationRequest->reservation->code }}</p>
                        <p class="rr-result-meta">
                            {{ $reservationRequest->reservation->reservation_status }}
                            · Reservation ID #{{ $reservationRequest->reservation_id }}
                        </p>
                        <p class="rr-result-total">₱{{ number_format((float) $reservationRequest->reservation->total_amount, 2) }}</p>
                        <a class="btn btn-primary rr-result-link" href="{{ route('admin.reservations.show', $reservationRequest->reservation) }}">
                            Open contract finalization details
                        </a>
                    @else
                        <p class="rr-empty-state">Reservation ID #{{ $reservationRequest->reservation_id }} · Reservation record unavailable.</p>
                    @endif
                </section>
            @endif
        </div>
    </div>
@endsection
