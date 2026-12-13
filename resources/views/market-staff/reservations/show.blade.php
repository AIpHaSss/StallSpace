@extends('market-staff.layouts.app')

@section('title', 'Reservation Request Details')
@section('section', 'Reservations')
@section('heading', 'Reservation request #'.$reservationRequest->request_id)
@section('subheading', 'View the request and only the stalls assigned to your Market Staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-request-meta">
            <span>Submitted {{ $reservationRequest->submitted_at?->format('M d, Y g:i A') ?? 'at an unknown time' }}</span>
            <span>
                Status:
                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservationRequest->request_status) }}">
                    {{ $reservationRequest->request_status }}
                </span>
            </span>
        </div>

        <div class="staff-section-heading">
            <div>
                <h2>Vendor information</h2>
                <p>Vendor details as currently available in StallSpace.</p>
            </div>
        </div>

        @if ($reservationRequest->vendor)
            <div class="staff-vendor-detail-grid">
                <div class="staff-readonly-field">
                    <span>Vendor</span>
                    <strong>#{{ $reservationRequest->vendor->vendor_id }} · {{ $reservationRequest->vendor->full_name }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Business name</span>
                    <strong>{{ $reservationRequest->vendor->business_name ?: 'Not provided' }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Business type</span>
                    <strong>{{ $reservationRequest->vendor->business_type ?: 'Not provided' }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Contact number</span>
                    <strong>{{ $reservationRequest->vendor->contact_number ?: 'Not provided' }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Email</span>
                    <strong>{{ $reservationRequest->vendor->email ?: 'Not provided' }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Address</span>
                    <strong>{{ $reservationRequest->vendor->address ?: 'Not provided' }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Assigned Market Staff</span>
                    <strong>{{ $marketStaff->full_name }}</strong>
                </div>
            </div>
        @else
            <div class="staff-empty">
                <strong>Vendor information is unavailable</strong>
                <p>The vendor record linked to this request could not be found.</p>
            </div>
        @endif

        <div class="staff-section-heading staff-actions-spaced">
            <div>
                <h2>Requested rental</h2>
                <p>Rental estimate uses the per-stall amounts saved when the request was submitted.</p>
            </div>
        </div>

        <div class="staff-vendor-detail-grid">
            <div class="staff-readonly-field">
                <span>Reservation date</span>
                <strong>{{ $reservationRequest->reservation_date?->format('M d, Y') ?? 'Not available' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Rental start date</span>
                <strong>
                    {{ $reservationRequest->start_date?->format('M d, Y') ?? 'Not available' }}
                </strong>
            </div>
            <div class="staff-readonly-field">
                <span>Rental end date</span>
                <strong>{{ $reservationRequest->end_date?->format('M d, Y') ?? 'Open-ended' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Contract duration</span>
                <strong>
                    @if ($reservationRequest->stalls->first()?->pivot?->rental_months)
                        {{ $reservationRequest->stalls->first()->pivot->rental_months }} months
                    @else
                        Not recorded
                    @endif
                </strong>
            </div>
            <div class="staff-readonly-field">
                <span>Subtotal for your assigned stalls</span>
                <strong>₱{{ number_format($reservationRequest->estimated_total, 2) }}</strong>
            </div>
        </div>

        <div class="staff-table-wrap staff-actions-spaced">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Stall</th>
                        <th scope="col">Map ID</th>
                        <th scope="col">Section / block</th>
                        <th scope="col">Rental period</th>
                        <th scope="col">Duration</th>
                        <th scope="col">Monthly price</th>
                        <th scope="col">Total amount</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservationRequest->stalls as $stall)
                        <tr>
                            <td><span class="staff-table-strong">{{ $stall->stall_number }}</span></td>
                            <td>{{ $stall->map_id ?: 'Not recorded' }}</td>
                            <td>
                                {{ $stall->section ?: 'Not recorded' }}
                                · Block {{ $stall->block_number ?? 'Not recorded' }}
                            </td>
                            <td>
                                {{ $stall->pivot->start_date?->format('M d, Y') ?? 'Not available' }}
                                – {{ $stall->pivot->end_date?->format('M d, Y') ?? 'Open-ended' }}
                            </td>
                            <td>{{ $stall->pivot->rental_months ?? 'Not recorded' }} months</td>
                            <td>
                                @if ($stall->pivot->monthly_rental_rate !== null)
                                    ₱{{ number_format((float) $stall->pivot->monthly_rental_rate, 2) }}/month
                                @else
                                    Not recorded for this request
                                @endif
                            </td>
                            <td>₱{{ number_format((float) $stall->pivot->rental_amount, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="staff-empty-cell">No stall details were recorded for this request.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="staff-readonly-field staff-actions-spaced">
            <span>Original requested remarks</span>
            <strong>{{ $reservationRequest->requested_remarks ?: 'No remarks supplied.' }}</strong>
        </div>

        <div class="staff-section-heading staff-actions-spaced">
            <div>
                <h2>Administrator review</h2>
                <p>Review information is shown when recorded by a Market Administrator.</p>
            </div>
        </div>

        <div class="staff-vendor-detail-grid">
            <div class="staff-readonly-field">
                <span>Reviewed by</span>
                <strong>
                    @if ($reservationRequest->reviewer)
                        {{ trim($reservationRequest->reviewer->first_name.' '.$reservationRequest->reviewer->last_name) }}
                    @elseif ($reservationRequest->request_status === 'Pending')
                        Awaiting review
                    @else
                        Not recorded
                    @endif
                </strong>
            </div>
            <div class="staff-readonly-field">
                <span>Review date</span>
                <strong>{{ $reservationRequest->reviewed_at?->format('M d, Y g:i A') ?? 'Not reviewed' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Review remarks</span>
                <strong>{{ $reservationRequest->review_remarks ?: 'No review remarks recorded.' }}</strong>
            </div>
        </div>

        @if ($reservationRequest->reservation)
            <div class="staff-review-note staff-actions-spaced">
                Resulting reservation:
                <strong>{{ $reservationRequest->reservation->code }}</strong>
                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservationRequest->reservation->reservation_status) }}">
                    {{ $reservationRequest->reservation->reservation_status }}
                </span>
            </div>

            <div class="staff-readonly-field staff-actions-spaced">
                <span>Shared reservation total</span>
                <strong>₱{{ number_format((float) $reservationRequest->reservation->total_amount, 2) }}</strong>
            </div>
        @endif

        <div class="staff-vendor-actions staff-actions-spaced">
            <a class="staff-button staff-button-secondary" href="{{ route('market-staff.reservations.index') }}">Back to request history</a>
        </div>
    </section>
@endsection
