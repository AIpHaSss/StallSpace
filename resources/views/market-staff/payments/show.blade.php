@extends('market-staff.layouts.app')

@section('title', 'Payment Details')
@section('section', 'Payments')
@section('heading', 'Payment #'.$payment->payment_id)
@section('subheading', 'Reservation-level payment details for a reservation with stalls assigned to you.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Payment information</h2>
                <p>Payments are shared across the reservation and its installment schedule.</p>
            </div>
            <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($payment->payment_status ?: 'unknown') }}">
                {{ $payment->payment_status ?: 'Not recorded' }}
            </span>
        </div>

        <div class="staff-vendor-detail-grid">
            <div class="staff-readonly-field">
                <span>Payment reference</span>
                <strong>#{{ $payment->payment_id }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Payment date</span>
                <strong>{{ $payment->payment_date?->format('M d, Y') ?? 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Payment type</span>
                <strong>{{ $payment->payment_type ?: 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Amount</span>
                <strong>₱{{ number_format((float) $payment->amount, 2) }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Official receipt number</span>
                <strong>{{ $payment->official_receipt_no ?: 'Not available' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Reservation Staff</span>
                <strong>{{ $payment->staff?->full_name ?: 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Processed by</span>
                <strong>{{ $payment->processor_name ?: 'Processor not recorded' }}</strong>
            </div>
        </div>
    </section>

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Vendor and reservation</h2>
                <p>This payment applies to the reservation as a whole, not to an individual stall.</p>
            </div>
        </div>

        @if ($reservation->vendor)
            <div class="staff-vendor-detail-grid">
                <div class="staff-readonly-field">
                    <span>Vendor</span>
                    <strong>#{{ $reservation->vendor->vendor_id }} · {{ $reservation->vendor->full_name }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Business name</span>
                    <strong>{{ $reservation->vendor->business_name ?: 'Not provided' }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Vendor status</span>
                    <strong>{{ $reservation->vendor->status ?: 'Not recorded' }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Reservation reference</span>
                    <strong>{{ $reservation->code }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Reservation date</span>
                    <strong>{{ $reservation->reservation_date?->format('M d, Y') ?? 'Not recorded' }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Rental period</span>
                    <strong>
                        {{ $reservation->start_date?->format('M d, Y') ?? 'Not recorded' }}
                        – {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}
                    </strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Reservation status</span>
                    <strong>
                        <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservation->reservation_status ?: 'unknown') }}">
                            {{ $reservation->reservation_status ?: 'Not recorded' }}
                        </span>
                    </strong>
                </div>
            </div>
        @else
            <div class="staff-empty">
                <strong>Vendor information is unavailable</strong>
                <p>The vendor linked to this reservation could not be found.</p>
            </div>
        @endif

        <div class="staff-section-heading staff-actions-spaced">
            <div>
                <h3>Your assigned stalls</h3>
                <p>Only stalls assigned to your Market Staff account are listed. Payment records and summaries remain reservation-level.</p>
            </div>
        </div>
        @forelse ($reservation->stalls as $stall)
            <div class="staff-change-item">
                <strong>{{ $stall->stall_number }} · {{ $stall->stall_type ?: 'Category not recorded' }}</strong>
                <p>{{ $stall->stall_location ?: 'Location not recorded' }}</p>
                @if ($stall->map_id)
                    <small>{{ $stall->map_id }}</small>
                @endif
            </div>
        @empty
            <div class="staff-empty">
                <strong>No stall details are assigned to your account</strong>
                <p>Reservation-level payment information remains available.</p>
            </div>
        @endforelse
    </section>

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Reservation balance</h2>
                <p>Totals use the existing reservation calculations and exclude additional rental charges.</p>
            </div>
        </div>
        <div class="staff-vendor-detail-grid">
            <div class="staff-readonly-field">
                <span>Reservation total</span>
                <strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Total paid</span>
                <strong>₱{{ number_format((float) $paidTotal, 2) }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Remaining balance</span>
                <strong>₱{{ number_format((float) $balance, 2) }}</strong>
            </div>
        </div>
    </section>

    @if ($reservation->installmentSchedule)
        <section class="staff-panel">
            <div class="staff-section-heading">
                <div>
                    <h2>Installment schedule</h2>
                    <p>Installment amounts are shown from the existing schedule; payment records are not linked to individual installments.</p>
                </div>
            </div>

            <div class="staff-vendor-detail-grid">
                <div class="staff-readonly-field">
                    <span>Schedule status</span>
                    <strong>{{ $reservation->installmentSchedule->schedule_status }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Number of months</span>
                    <strong>{{ $reservation->installmentSchedule->number_of_months }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Monthly amount</span>
                    <strong>₱{{ number_format((float) $reservation->installmentSchedule->monthly_amount, 2) }}</strong>
                </div>
            </div>

            <div class="staff-table-wrap staff-actions-spaced">
                <table class="staff-table">
                    <thead>
                        <tr>
                            <th scope="col">Installment</th>
                            <th scope="col">Due date</th>
                            <th scope="col">Amount due</th>
                            <th scope="col">Amount paid</th>
                            <th scope="col">Outstanding balance</th>
                            <th scope="col">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($reservation->installmentSchedule->items as $item)
                            <tr>
                                <td>{{ $item->installment_number }}</td>
                                <td>{{ $item->due_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                                <td>₱{{ number_format((float) $item->amount_due, 2) }}</td>
                                <td>₱{{ number_format((float) $item->amount_paid, 2) }}</td>
                                <td>₱{{ number_format($item->outstanding_balance, 2) }}</td>
                                <td>
                                    <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($item->installment_status ?: 'unknown') }}">
                                        {{ $item->installment_status ?: 'Not recorded' }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="staff-empty-cell">No installment items are recorded.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <div class="staff-vendor-actions">
        <a
            class="staff-button staff-button-primary"
            href="{{ route('market-staff.payments.reservation', $reservation->reservation_id) }}"
        >
            View and record reservation payments
        </a>
        <a class="staff-button staff-button-secondary" href="{{ route('market-staff.payments.index') }}">Back to payment history</a>
    </div>
@endsection
