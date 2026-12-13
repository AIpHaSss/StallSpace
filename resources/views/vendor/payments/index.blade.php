@extends('layouts.vendor')

@section('title', 'Rentals and Payments')
@section('heading', 'Rentals and Payments')

@section('content')
    <div class="vendor-page-intro">
        <p>Review confirmed rental information, recorded payments, and installment details. Payments must be made face-to-face with authorized Market Staff; this page is read-only.</p>
        <p>Your verified digital vendor documents may be shared across your eligible reservations. Physical document receipt and office verification are handled separately for each reservation.</p>
    </div>

    @forelse ($reservations as $reservation)
        @php
            $paidTotal = (float) $reservation->payments
                ->whereIn('payment_status', ['Paid', 'Recorded'])
                ->sum('amount');
            $baseBalance = max(0, (float) $reservation->total_amount - $paidTotal);
            $reservationStatusClass = match ($reservation->reservation_status) {
                'Confirmed', 'Completed' => 'vendor-status-approved',
                'Cancelled' => 'vendor-status-inactive',
                default => 'vendor-status-pending',
            };
        @endphp
        <article class="vendor-payment-card">
            <header class="vendor-payment-heading">
                <div>
                    <h2>{{ $reservation->code }}</h2>
                    <p class="vendor-muted">
                        {{ $reservation->start_date?->format('M d, Y') ?? 'Start date not recorded' }}
                        to {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}
                    </p>
                </div>
                <span class="vendor-status-badge {{ $reservationStatusClass }}">
                    {{ $reservation->reservation_status }}
                </span>
            </header>

            <dl class="vendor-payment-summary">
                <div>
                    <dt>Confirmed reservation amount</dt>
                    <dd>₱{{ number_format((float) $reservation->total_amount, 2) }}</dd>
                </div>
                <div>
                    <dt>Paid toward base reservation</dt>
                    <dd>₱{{ number_format($paidTotal, 2) }}</dd>
                </div>
                <div>
                    <dt>Base reservation balance</dt>
                    <dd>₱{{ number_format($baseBalance, 2) }}</dd>
                </div>
            </dl>

            @if ($reservation->contract_finalization_status)
                <section class="vendor-payment-section" aria-label="Rental contract finalization">
                    <h3>Rental contract finalization</h3>
                    <p class="vendor-status-badge {{ $reservation->contract_finalization_status === \App\Models\Reservation::CONTRACT_FINALIZED ? 'vendor-status-approved' : 'vendor-status-pending' }}">
                        {{ $reservation->contract_finalization_status }}
                    </p>
                    <p>
                        Your reservation is {{ strtolower($reservation->reservation_status) }}, but approval does not mean your rental contract is finalized.
                        Visit the Market Admin office to sign/finalize your contract and submit the required physical documents.
                    </p>
                    <p class="vendor-muted">
                        Rental period:
                        {{ $reservation->start_date?->format('M d, Y') ?? 'Not recorded' }}
                        to {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}
                        · {{ $reservation->rental_months }} month(s)
                    </p>
                    @if ($reservation->requirements_submitted_at)
                        <p class="vendor-muted">
                            Physical requirements received {{ $reservation->requirements_submitted_at->format('M d, Y g:i A') }}.
                        </p>
                    @else
                        <p class="vendor-muted">The office has not yet recorded receipt of your physical requirements.</p>
                    @endif

                    <div class="vendor-payment-table-wrap">
                        <table class="vendor-payment-table">
                            <thead>
                                <tr>
                                    <th scope="col">Required item</th>
                                    <th scope="col">Uploaded document</th>
                                    <th scope="col">Office check</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($reservation->contractRequirements as $requirement)
                                    <tr>
                                        <td data-label="Required item">{{ $requirement->requirement_type }}</td>
                                        <td data-label="Uploaded document">
                                            {{ $requirement->vendorDocument?->verification_status
                                                ?? ($requirement->requirement_type === 'Signed Rental Contract' ? 'No upload required' : 'Not submitted') }}
                                            @if ($requirement->vendorDocument?->hasValidStoredFile())
                                                <br>
                                                <a href="{{ route('vendor.documents.file', $requirement->vendorDocument) }}" target="_blank" rel="noopener">View submitted file</a>
                                            @endif
                                            @if ($requirement->vendorDocument?->verification_remarks)
                                                <br><small>{{ $requirement->vendorDocument->verification_remarks }}</small>
                                            @endif
                                        </td>
                                        <td data-label="Office check">
                                            {{ $requirement->displayStatus() }}
                                            @if ($requirement->remarks)
                                                <br><small>Remarks: {{ $requirement->remarks }}</small>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($reservation->contract_finalized_at)
                        <p class="vendor-muted">
                            Finalized {{ $reservation->contract_finalized_at->format('M d, Y g:i A') }}.
                        </p>
                    @else
                        <p class="vendor-muted">
                            Contact the Market Admin office if any listed requirement is incomplete or you need clarification.
                        </p>
                    @endif
                    <a class="vendor-card-link" href="{{ route('vendor.documents.index') }}">Review your required document submissions</a>
                </section>
            @endif

            <section class="vendor-payment-section" aria-label="Reserved stalls">
                <h3>Stalls</h3>
                @forelse ($reservation->stalls as $stall)
                    <div class="vendor-payment-stall">
                        <strong>{{ $stall->stall_number }}</strong>
                        <span>{{ $stall->stall_type ?: 'Category not recorded' }}</span>
                        <span>{{ $stall->stall_location ?: 'Location not recorded' }}</span>
                        @if ($stall->pivot?->rental_months)
                            <span>{{ $stall->pivot->rental_months }} rental months</span>
                        @endif
                        @if ($stall->pivot?->monthly_rental_rate !== null)
                            <span>Monthly rental rate: ₱{{ number_format((float) $stall->pivot->monthly_rental_rate, 2) }}</span>
                        @endif
                        @if ($stall->pivot?->rental_amount !== null)
                            <span>Recorded stall amount: ₱{{ number_format((float) $stall->pivot->rental_amount, 2) }}</span>
                        @endif
                    </div>
                @empty
                    <p class="vendor-muted">No stall details are linked to this reservation.</p>
                @endforelse
            </section>

            <section class="vendor-payment-section" aria-label="Recorded payments">
                <h3>Recorded payments</h3>
                @if ($reservation->payments->isNotEmpty())
                    <div class="vendor-payment-table-wrap">
                        <table class="vendor-payment-table">
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">Type</th>
                                    <th scope="col">Receipt</th>
                                    <th scope="col">Amount</th>
                                    <th scope="col">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($reservation->payments as $payment)
                                    <tr>
                                        <td data-label="Date">{{ $payment->payment_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                                        <td data-label="Type">{{ $payment->payment_type ?: 'Not recorded' }}</td>
                                        <td data-label="Receipt">{{ $payment->official_receipt_no ?: 'Not available' }}</td>
                                        <td data-label="Amount">₱{{ number_format((float) $payment->amount, 2) }}</td>
                                        <td data-label="Status">{{ $payment->payment_status ?: 'Not recorded' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="vendor-muted">No payment records are available for this reservation.</p>
                @endif
            </section>

            @if ($reservation->installmentSchedule)
                <section class="vendor-payment-section" aria-label="Installment schedule">
                    <h3>Installment schedule</h3>
                    <dl class="vendor-payment-summary">
                        <div>
                            <dt>Schedule status</dt>
                            <dd>{{ $reservation->installmentSchedule->schedule_status }}</dd>
                        </div>
                        <div>
                            <dt>Number of months</dt>
                            <dd>{{ $reservation->installmentSchedule->number_of_months }}</dd>
                        </div>
                        <div>
                            <dt>Monthly amount</dt>
                            <dd>₱{{ number_format((float) $reservation->installmentSchedule->monthly_amount, 2) }}</dd>
                        </div>
                    </dl>
                    <p class="vendor-muted">Payments are allocated to the earliest outstanding installment. Only the unpaid balance remains due after a partial payment.</p>

                    @if ($reservation->installmentSchedule->items->isNotEmpty())
                        <p class="vendor-muted">
                            Rental installments are monthly. The first installment is due one month after the rental start date, with later installments due monthly.
                            The exact due dates below are from the finalized installment schedule.
                        </p>
                        <div class="vendor-payment-table-wrap">
                            <table class="vendor-payment-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Installment</th>
                                        <th scope="col">Due date</th>
                                        <th scope="col">Amount due</th>
                                        <th scope="col">Amount paid</th>
                                        <th scope="col">Remaining balance</th>
                                        <th scope="col">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($reservation->installmentSchedule->items as $item)
                                        <tr>
                                            <td data-label="Installment">{{ $item->installment_number }}</td>
                                            <td data-label="Due date">{{ $item->due_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                                            <td data-label="Amount due">₱{{ number_format((float) $item->amount_due, 2) }}</td>
                                            <td data-label="Amount paid">₱{{ number_format((float) $item->amount_paid, 2) }}</td>
                                            <td data-label="Remaining balance">₱{{ number_format($item->outstanding_balance, 2) }}</td>
                                            <td data-label="Status">{{ $item->installment_status ?: 'Not recorded' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p class="vendor-muted">No installment items are recorded.</p>
                    @endif
                </section>
            @else
                <section class="vendor-payment-section" aria-label="Rental payment terms">
                    <h3>Rental payment terms</h3>
                    <p class="vendor-muted">
                        Rental installments are monthly. The first installment is due one month after the rental start date, with later installments due monthly.
                        The installment schedule and exact due dates are generated when the Administrator finalizes the contract.
                    </p>
                </section>
            @endif

            @if ($reservation->additionalRentalCharges->isNotEmpty())
                <section class="vendor-payment-section" aria-label="Additional rental charges">
                    <h3>Additional rental charges</h3>
                    <p class="vendor-muted">These charges are displayed separately and are not combined with the base reservation balance.</p>
                    <div class="vendor-payment-table-wrap">
                        <table class="vendor-payment-table">
                            <thead>
                                <tr>
                                    <th scope="col">Stall</th>
                                    <th scope="col">Rental period</th>
                                    <th scope="col">Months</th>
                                    <th scope="col">Charge</th>
                                    <th scope="col">Paid</th>
                                    <th scope="col">Balance</th>
                                    <th scope="col">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($reservation->additionalRentalCharges as $charge)
                                    <tr>
                                        <td data-label="Stall">{{ $charge->stall?->stall_number ?? 'Not recorded' }}</td>
                                        <td data-label="Rental period">
                                            {{ $charge->start_date?->format('M d, Y') ?? 'Not recorded' }}
                                            to {{ $charge->end_date?->format('M d, Y') ?? 'Open-ended' }}
                                        </td>
                                        <td data-label="Months">{{ $charge->rental_months }}</td>
                                        <td data-label="Charge">₱{{ number_format((float) $charge->rental_amount, 2) }}</td>
                                        <td data-label="Paid">₱{{ number_format((float) $charge->amount_paid, 2) }}</td>
                                        <td data-label="Balance">₱{{ number_format($charge->balance, 2) }}</td>
                                        <td data-label="Status">{{ $charge->payment_status ?: 'Not recorded' }}</td>
                                    </tr>
                                    @if ($charge->payments->isNotEmpty())
                                        <tr>
                                            <td colspan="7">
                                                <strong>Payment history</strong>
                                                <div class="vendor-payment-table-wrap">
                                                    <table class="vendor-payment-table">
                                                        <thead>
                                                            <tr>
                                                                <th scope="col">Date</th>
                                                                <th scope="col">Amount</th>
                                                                <th scope="col">Reference</th>
                                                                <th scope="col">Remarks</th>
                                                                <th scope="col">Recorded by</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            @foreach ($charge->payments as $chargePayment)
                                                                <tr>
                                                                    <td data-label="Date">{{ $chargePayment->payment_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                                                                    <td data-label="Amount">₱{{ number_format((float) $chargePayment->amount, 2) }}</td>
                                                                    <td data-label="Reference">{{ $chargePayment->reference ?: 'Not recorded' }}</td>
                                                                    <td data-label="Remarks">{{ $chargePayment->remarks ?: '—' }}</td>
                                                                    <td data-label="Recorded by">
                                                                        {{ trim(($chargePayment->admin?->first_name ?? '').' '.($chargePayment->admin?->last_name ?? '')) ?: 'Not available' }}
                                                                    </td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </td>
                                        </tr>
                                    @else
                                        <tr>
                                            <td colspan="7" class="vendor-muted">
                                                No additional-charge payments recorded.
                                            </td>
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        </article>
    @empty
        <div class="vendor-empty-state">
            <strong>No rental history is available yet.</strong>
            <p>Approved reservation requests will appear here after they are confirmed.</p>
            <a class="vendor-card-link" href="{{ route('vendor.reservations.index') }}">Review reservation requests</a>
        </div>
    @endforelse

    {{ $reservations->links('vendor.pagination.stallspace', ['recordLabel' => 'reservations']) }}
@endsection
