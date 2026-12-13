@extends('layouts.admin')

@section('title', $reservation->code)
@section('section', 'Reservation Management')
@section('heading', $reservation->code)
@section('subheading', $reservation->vendor->full_name . ' · ' . ($reservation->stalls->isNotEmpty() ? $reservation->stalls->pluck('stall_number')->join(', ') : ($reservation->stall?->stall_number ?? 'No stall assigned')))
@section('back')
    <a class="back-link" href="{{ route('admin.reservations.index') }}">← Reservations</a>
@endsection

@section('content')
@php
    $pillFor = [
        'Confirmed' => 'pill-green',
        'Pending' => 'pill-yellow',
        'Cancelled' => 'pill-gray',
        'Completed' => 'pill-gray'
    ];

    $payPill = [
        'Up-to-Date' => 'pill-green',
        'Partial' => 'pill-yellow',
        'Unpaid' => 'pill-red'
    ];

    // Use the new multiple-stall relationship.
    // Keep compatibility with older reservations.
    $reservationStalls = $reservation->stalls;
    $responsibilitiesByStall = $reservation->stallResponsibilities->keyBy('stall_id');

    if ($reservationStalls->isEmpty() && $reservation->stall) {
        $reservationStalls = collect([$reservation->stall]);
    }

    $paymentBalance = max(0, (float) $reservation->total_amount - (float) $reservation->paid_total);
    $rentalMonths = max(0, (int) $reservation->rental_months);
    $monthlyInstallment = (float) $monthlyRentalAmount;
    $suggestedInstallment = min($monthlyInstallment, $paymentBalance);
    $isFinalized = $reservation->contract_finalization_status
        === \App\Models\Reservation::CONTRACT_FINALIZED;
@endphp
@php
    $contractStatus = $reservation->contract_finalization_status;
    $contractStatusLabel = $contractStatus === \App\Models\Reservation::CONTRACT_REQUIREMENTS_INCOMPLETE
        ? 'Requirements need review'
        : $contractStatus;
    $contractStatusClass = match ($contractStatus) {
        \App\Models\Reservation::CONTRACT_FINALIZED => 'pill-green',
        \App\Models\Reservation::CONTRACT_REQUIREMENTS_INCOMPLETE => 'pill-yellow',
        \App\Models\Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
        \App\Models\Reservation::CONTRACT_UNDER_VERIFICATION => 'pill-yellow',
        \App\Models\Reservation::CONTRACT_AWAITING_FINALIZATION => 'pill-gray',
        default => 'pill-gray',
    };
    $contractCanFinalize = $reservation->requirements_submitted_at
        && $allRequiredStallsVerified
        && $reservation->contractRequirements->isNotEmpty()
        && $reservation->contractRequirements->every(
            fn ($requirement): bool => $requirement->isCompleted()
        );
@endphp

<div class="two-col">

    {{-- RESERVATION DETAILS --}}
    <section class="panel reservation-details-panel">
        <div style="display:flex;justify-content:flex-end;margin-bottom:12px;">
            <a class="btn btn-outline btn-sm" href="{{ route('admin.reservations.rental-summary', $reservation) }}">
                View consolidated Rental Summary
            </a>
        </div>
        <div class="panel-head">
            <h3>Details</h3>
            <span class="pill {{ $pillFor[$reservation->reservation_status] ?? '' }}">
                {{ $reservation->reservation_status }}
            </span>
        </div>

        <div class="kv">
            <span>Vendor</span>
            <b>{{ $reservation->vendor->full_name }} ({{ $reservation->vendor->code }})</b>
        </div>

        <div class="kv">
            <span>Business</span>
            <b>{{ $reservation->vendor->business_name }}</b>
        </div>

        <div class="kv">
            <span>Selected stalls</span>
            <b>{{ $reservationStalls->count() }} stall(s)</b>
        </div>

        <div class="kv">
            <span>Stall information</span>
            <b>
                @forelse ($reservationStalls as $stall)
                    @php
                        $responsibility = $responsibilitiesByStall->get($stall->stall_id);
                        $responsibleStaff = $responsibility?->responsibleStaff;
                    @endphp
                    <div style="margin-bottom: 8px;">
                        {{ $stall->stall_number }} · {{ $stall->stall_type }}
                        <small style="display: block;">
                            {{ $stall->stall_location ?? 'Location not specified' }}
                        </small>
                        <small style="display: block;">
                            {{ $isFinalized ? 'Historical responsible Market Staff (at finalization):' : 'Current responsible Market Staff:' }}
                            {{ $responsibleStaff?->full_name ?? 'Unassigned' }}
                            @if ($responsibleStaff)
                                ({{ $responsibleStaff->status }})
                            @endif
                        </small>
                        @if ($isFinalized)
                            <small style="display: block;">
                                Current Stall owner: {{ $stall->staff?->full_name ?? 'Unassigned' }}
                                @if ($stall->staff)
                                    ({{ $stall->staff->status }})
                                @endif
                            </small>
                        @endif
                    </div>
                @empty
                    No stall assigned
                @endforelse
            </b>
        </div>

        <div class="kv">
            <span>Reservation date</span>
            <b>{{ $reservation->reservation_date->format('M d, Y') }}</b>
        </div>

        <div class="kv">
            <span>Period</span>
            <b>
                {{ $reservation->start_date?->format('M d, Y') ?? '—' }}
                to
                {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}
            </b>
        </div>

        <div class="kv">
            <span>Rental duration</span>
            <b>{{ $reservation->rental_months }} month(s)</b>
        </div>

        <div class="kv">
            <span>Original request coordinator</span>
            <b>
                {{ $reservation->staff?->full_name ?? 'Not recorded' }}
                @if ($reservation->staff)
                    <small>({{ $reservation->staff->status }})</small>
                @endif
            </b>
        </div>

        <div class="kv">
            <span>Recorded by</span>
            <b>{{ $reservation->admin?->full_name ?? 'Not available' }}</b>
        </div>

        @if ($reservation->remarks)
            <div class="kv">
                <span>Remarks</span>
                <b>{{ $reservation->remarks }}</b>
            </div>
        @endif

        {{-- RESERVATION STATUS CONTROLS --}}
        @php
            $hasRecordedPayments = $reservation->payments->contains(
                fn ($payment): bool => in_array($payment->payment_status, ['Paid', 'Recorded'], true)
            );
        @endphp
        <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap;">

            <form
                method="POST"
                action="{{ route('admin.reservations.status', $reservation) }}"
                style="display:flex;gap:8px;flex-wrap:wrap;"
            >
                @csrf
                @method('PATCH')

                @if ($reservation->reservation_status === 'Pending')
                    <button
                        class="btn btn-primary btn-sm"
                        name="reservation_status"
                        value="Confirmed"
                    >
                        Confirm
                    </button>
                @endif

                @if ($reservation->reservation_status === 'Confirmed')
                    @if ($reservation->end_date && $reservation->end_date->lt(today()))
                        <button
                            class="btn btn-primary btn-sm"
                            name="reservation_status"
                            value="Completed"
                            onclick="return confirm('Complete this reservation? Its stalls will be released if no other active reservation applies.');"
                        >
                            Complete Reservation
                        </button>
                    @else
                        <span class="hint">
                            Rental period has not ended yet.
                        </span>
                    @endif
                @endif

                @if (
                    ! $hasRecordedPayments
                    && (
                        $reservation->reservation_status === 'Pending'
                        || (
                            $reservation->reservation_status === 'Confirmed'
                            && $reservation->start_date
                            && $reservation->start_date->isFuture()
                        )
                    )
                )
                    <button
                        class="btn btn-danger btn-sm"
                        name="reservation_status"
                        value="Cancelled"
                        onclick="return confirm('Cancel this reservation?')"
                    >
                        Cancel
                    </button>
                @elseif ($hasRecordedPayments && in_array($reservation->reservation_status, ['Pending', 'Confirmed']))
                    <span class="hint">
                        Reservations with recorded payments cannot be cancelled.
                    </span>
                @endif

            </form>

        </div>

        @error('reservation_status')
            <p class="field-error">{{ $message }}</p>
        @enderror

    </section>

    {{-- PAYMENT INFORMATION --}}
    <section class="panel">

        <div class="panel-head">
            <h3>Payments</h3>

            <span class="pill plain {{ $payPill[$reservation->payment_status_label] ?? 'pill-gray' }}">
                {{ $reservation->payment_status_label }}
            </span>
        </div>

        <div class="mini-stats">
            <div>
                <small>Total</small>
                <strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong>
            </div>

            <div>
                <small>Paid</small>
                <strong>₱{{ number_format((float) $reservation->paid_total, 2) }}</strong>
            </div>

            <div>
                <small>Balance</small>
                <strong>₱{{ number_format((float) $reservation->balance, 2) }}</strong>
            </div>
        </div>

        {{-- PAYMENT HISTORY --}}
        <table class="table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Amount</th>
                    <th>OR no.</th>
                    <th>Reservation Staff</th>
                    <th>Processed by</th>
                </tr>
            </thead>

            <tbody>
                @forelse ($reservation->payments as $p)
                    <tr>
                        <td>{{ $p->payment_date->format('M d, Y') }}</td>
                        <td>{{ $p->payment_type }}</td>
                        <td>₱{{ number_format($p->amount, 2) }}</td>
                        <td>{{ $p->official_receipt_no ?? '—' }}</td>
                        <td>{{ $p->staff?->full_name ?? '—' }}</td>
                        <td>{{ $p->processor_name ?: 'Processor not recorded' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="empty">No payments recorded.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        {{-- INSTALLMENT SCHEDULE --}}
        @if ($reservation->installmentSchedule)
            @php
                $schedule = $reservation->installmentSchedule;
                $scheduleItems = $schedule->items;
            @endphp

            <div style="margin-top:24px;">
                <h4>Monthly Installment Schedule</h4>

                <div class="mini-stats">
                    <div>
                        <small>Rental Months</small>
                        <strong>{{ $schedule->number_of_months }}</strong>
                    </div>

                    <div>
                        <small>Monthly Amount</small>
                        <strong>₱{{ number_format($schedule->monthly_amount, 2) }}</strong>
                    </div>

                    <div>
                        <small>Plan Status</small>
                        <strong>{{ $schedule->schedule_status }}</strong>
                    </div>
                </div>

                <table class="table" id="installment-schedule-table">
                    <thead>
                        <tr>
                            <th>Month</th>
                            <th>Due Date</th>
                            <th>Amount Due</th>
                            <th>Amount Paid</th>
                            <th>Balance</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>
                        @foreach ($scheduleItems as $item)
                            <tr @if ($loop->iteration > 5) hidden @endif>
                                <td>{{ $item->installment_number }}</td>

                                <td>{{ $item->due_date->format('M d, Y') }}</td>

                                <td>
                                    ₱{{ number_format($item->amount_due, 2) }}
                                </td>

                                <td>
                                    ₱{{ number_format($item->amount_paid, 2) }}
                                </td>

                                <td>
                                    ₱{{ number_format(
                                        max(0, (float) $item->amount_due - (float) $item->amount_paid),
                                        2
                                    ) }}
                                </td>

                                <td>
                                    <span class="pill
                                        {{ $item->installment_status === 'Paid' ? 'pill-green' : '' }}
                                        {{ in_array($item->installment_status, ['Partially Paid', 'Due'], true) ? 'pill-yellow' : '' }}
                                        {{ $item->installment_status === 'Overdue' ? 'pill-red' : '' }}
                                        {{ $item->installment_status === 'Upcoming' ? 'pill-gray' : '' }}
                                    ">
                                        {{ $item->installment_status }}
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                @if ($scheduleItems->count() > 5)
                    <div class="stallspace-pagination" id="installment-schedule-pagination">
                        <p
                            class="stallspace-pagination-summary"
                            id="installment-schedule-summary"
                            role="status"
                            aria-live="polite"
                        ></p>
                        <nav
                            class="stallspace-pager"
                            id="installment-schedule-controls"
                            aria-label="Installment schedule pages"
                        ></nav>
                    </div>
                @endif
            </div>
        @endif

        @if ($reservation->additionalRentalCharges->isNotEmpty())
            <div style="margin-top:24px;">
                <h4>Additional Stall Charges</h4>
                <p class="muted tiny">
                    These payments are separate from the reservation's monthly installment schedule.
                </p>

                @foreach ($reservation->additionalRentalCharges as $charge)
                    <div class="panel" style="margin:12px 0;padding:16px;">
                        <h5>
                            {{ $charge->stall?->stall_number ?? 'Additional stall' }}
                            · {{ $charge->start_date?->format('M d, Y') ?? 'Not recorded' }}
                            to {{ $charge->end_date?->format('M d, Y') ?? 'Not recorded' }}
                        </h5>

                        <div class="mini-stats">
                            <div>
                                <small>Charge</small>
                                <strong>₱{{ number_format((float) $charge->rental_amount, 2) }}</strong>
                            </div>
                            <div>
                                <small>Paid</small>
                                <strong>₱{{ number_format((float) $charge->amount_paid, 2) }}</strong>
                            </div>
                            <div>
                                <small>Balance · {{ $charge->payment_status }}</small>
                                <strong>₱{{ number_format($charge->balance, 2) }}</strong>
                            </div>
                        </div>

                        <h6>Additional-charge payment history</h6>
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Amount</th>
                                    <th>Reference</th>
                                    <th>Remarks</th>
                                    <th>Recorded by</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($charge->payments as $chargePayment)
                                    <tr>
                                        <td>{{ $chargePayment->payment_date->format('M d, Y') }}</td>
                                        <td>₱{{ number_format((float) $chargePayment->amount, 2) }}</td>
                                        <td>{{ $chargePayment->reference ?: '—' }}</td>
                                        <td>{{ $chargePayment->remarks ?: '—' }}</td>
                                        <td>
                                            {{ trim(($chargePayment->admin?->first_name ?? '').' '.($chargePayment->admin?->last_name ?? '')) ?: 'Not available' }}
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="empty">No additional-charge payments recorded.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>

                        @if ($charge->balance > 0)
                            <h6>Record additional-charge payment</h6>
                            <form
                                method="POST"
                                action="{{ route('admin.reservations.additional-rental-charges.payments.store', [
                                    'reservation' => $reservation,
                                    'charge' => $charge,
                                ]) }}"
                            >
                                @csrf
                                <input
                                    type="hidden"
                                    name="additional_charge_payment[submission_token]"
                                    value="{{ (string) \Illuminate\Support\Str::uuid() }}"
                                >

                                <div class="row-3 field">
                                    <div>
                                        <label>Amount (₱)</label>
                                        <input
                                            type="number"
                                            name="additional_charge_payment[amount]"
                                            min="0.01"
                                            max="{{ number_format($charge->balance, 2, '.', '') }}"
                                            step="0.01"
                                            required
                                        >
                                        @error('additional_charge_payment.amount')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label>Payment date</label>
                                        <input
                                            type="date"
                                            name="additional_charge_payment[payment_date]"
                                            value="{{ now()->toDateString() }}"
                                            required
                                        >
                                        @error('additional_charge_payment.payment_date')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label>Reference</label>
                                        <input
                                            type="text"
                                            name="additional_charge_payment[reference]"
                                            maxlength="100"
                                        >
                                        @error('additional_charge_payment.reference')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>
                                <div class="field">
                                    <label>Remarks</label>
                                    <textarea
                                        name="additional_charge_payment[remarks]"
                                        maxlength="2000"
                                        rows="2"
                                    ></textarea>
                                    @error('additional_charge_payment.remarks')
                                        <p class="field-error">{{ $message }}</p>
                                    @enderror
                                </div>
                                @error('additional_charge_payment.submission_token')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror

                                <button class="btn btn-primary btn-sm" type="submit">
                                    Record charge payment
                                </button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        {{-- RECORD PAYMENT --}}
        <h4>Record a payment</h4>

        <p class="muted tiny" style="margin:-4px 0 10px">
            Vendors pay in person through Market Staff. No online payments are processed.
        </p>

        <form
            method="POST"
            action="{{ route('admin.reservations.payments.store', $reservation) }}"
            onsubmit="
                const button = this.querySelector('button[type=submit]');
                if (button.disabled) return false;
                button.disabled = true;
                button.textContent = 'Recording Payment...';
            "
        >
            @csrf

            <input
                type="hidden"
                name="submission_token"
                value="{{ (string) \Illuminate\Support\Str::uuid() }}"
            >

            <div class="row-3 field">
                <div>
                    <label>Type</label>
                    <select name="payment_type" id="payment_type" required>
                        @foreach ([
                            'Full Payment',
                            'Installment Payment',
                            'Partial Payment',
                        ] as $t)
                            <option value="{{ $t }}" @selected(
                                old('payment_type', 'Full Payment') === $t
                            )>
                                {{ $t }}
                            </option>
                        @endforeach
                    </select>

                    @error('payment_type')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label>Amount (₱)</label>
                    <input
                        name="amount"
                        id="payment_amount"
                        type="number"
                        step="0.01"
                        min="0.01"
                        max="{{ number_format($paymentBalance, 2, '.', '') }}"
                        value="{{ old('amount', number_format($paymentBalance, 2, '.', '')) }}"
                        required
                    >

                    <small class="muted" id="payment_amount_hint">
                        Full payment: remaining balance.
                    </small>

                    @error('amount')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label>Payment date</label>
                    <input
                        name="payment_date"
                        type="date"
                        value="{{ old('payment_date', now()->toDateString()) }}"
                        required
                    >

                    @error('payment_date')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="row-2 field">
                <div>
                    <label>Received through</label>

                    <input
                        type="text"
                        value="{{ $reservation->staff?->full_name ?? 'Not assigned' }}"
                        readonly
                    >

                    <small class="muted">
                        Automatically assigned based on the reservation.
                    </small>
                </div>

                <div>
                    <label for="official_receipt_no">Official Receipt No.</label>

                    <input
                        type="text"
                        id="official_receipt_no"
                        value="Automatically generated after recording payment"
                        readonly
                    >

                    <small>
                        The system will automatically generate the receipt number.
                    </small>
                </div>
            </div>

            <button class="btn btn-primary btn-sm" type="submit">
                Record payment
            </button>
        </form>

        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const paymentType = document.getElementById('payment_type');
                const amountInput = document.getElementById('payment_amount');
                const amountHint = document.getElementById('payment_amount_hint');
                const schedulePagination = document.getElementById(
                    'installment-schedule-pagination'
                );

                if (schedulePagination) {
                    const scheduleRows = Array.from(
                        document.querySelectorAll(
                            '#installment-schedule-table tbody tr'
                        )
                    );
                    const scheduleSummary = document.getElementById(
                        'installment-schedule-summary'
                    );
                    const pageControls = document.getElementById(
                        'installment-schedule-controls'
                    );
                    const pageSize = 5;
                    const lastPage = Math.ceil(scheduleRows.length / pageSize);
                    let currentPage = 1;

                    function addSchedulePageButton(label, page, disabled, current) {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.textContent = label;

                        if (/^\d+$/.test(label)) {
                            button.setAttribute('aria-label', 'Page ' + page);
                        }

                        if (current) {
                            button.classList.add('current');
                            button.setAttribute('aria-current', 'page');
                        } else if (disabled) {
                            button.classList.add('disabled');
                            button.disabled = true;
                            button.setAttribute('aria-disabled', 'true');
                        } else {
                            button.addEventListener('click', function () {
                                showSchedulePage(page);
                            });
                        }

                        pageControls.appendChild(button);
                    }

                    function renderSchedulePagination() {
                        pageControls.replaceChildren();
                        addSchedulePageButton(
                            'Previous',
                            currentPage - 1,
                            currentPage === 1,
                            false
                        );

                        window.StallSpaceGetCompactPageItems(
                            currentPage,
                            lastPage
                        ).forEach((pageItem) => {
                            if (pageItem === 'ellipsis') {
                                const ellipsis = document.createElement('span');
                                ellipsis.className = 'ellipsis';
                                ellipsis.textContent = '\u2026';
                                ellipsis.setAttribute('aria-hidden', 'true');
                                pageControls.appendChild(ellipsis);
                                return;
                            }

                            addSchedulePageButton(
                                String(pageItem),
                                pageItem,
                                false,
                                pageItem === currentPage
                            );
                        });

                        addSchedulePageButton(
                            'Next',
                            currentPage + 1,
                            currentPage === lastPage,
                            false
                        );
                    }

                    function showSchedulePage(page) {
                        currentPage = Math.min(Math.max(page, 1), lastPage);
                        const firstRow = (currentPage - 1) * pageSize;
                        const lastRow = Math.min(
                            firstRow + pageSize,
                            scheduleRows.length
                        );

                        scheduleRows.forEach((row, index) => {
                            row.hidden = index < firstRow || index >= lastRow;
                        });

                        scheduleSummary.textContent =
                            'Showing ' + (firstRow + 1) + '\u2013' + lastRow
                            + ' of ' + scheduleRows.length + ' installments';
                        renderSchedulePagination();
                    }

                    showSchedulePage(currentPage);
                }

                if (!paymentType || !amountInput || !amountHint) {
                    return;
                }

                const remainingBalance = Number(@json($paymentBalance));
                const monthlyInstallment = Number(@json($monthlyInstallment));
                const rentalMonths = Number(@json($rentalMonths));

                function updatePaymentAmount() {
                    if (paymentType.value === 'Partial Payment') {
                        amountInput.readOnly = false;
                        amountInput.value = '';
                        amountInput.max = remainingBalance.toFixed(2);
                        amountHint.textContent =
                            'Enter the amount received. Any unpaid balance remains due.';
                        return;
                    }

                    amountInput.readOnly = true;
                    amountInput.max = remainingBalance.toFixed(2);

                    if (paymentType.value === 'Full Payment') {
                        amountInput.value = remainingBalance.toFixed(2);
                        amountHint.textContent =
                            'Full payment: the entire remaining balance.';
                        return;
                    }

                    if (rentalMonths <= 0 || monthlyInstallment <= 0) {
                        amountInput.value = '';
                        amountHint.textContent =
                            'A valid rental duration is required to calculate installments.';
                        return;
                    }

                    const installmentAmount = Math.min(
                        monthlyInstallment,
                        remainingBalance
                    );

                    amountInput.value = installmentAmount.toFixed(2);
                    amountHint.textContent =
                        'Agreed monthly rental amount, limited to the outstanding installment balance.';
                }

                paymentType.addEventListener('change', updatePaymentAmount);
                updatePaymentAmount();
            });
        </script>

    </section>

</div>

{{-- CONTRACT FINALIZATION --}}
<section class="panel" style="margin-top:20px;">
    <div class="panel-head">
        <div>
            <h3>Contract finalization and physical requirements</h3>
            <p class="muted tiny" style="margin:4px 0 0;">
                This status is separate from the reservation status. Approval does not finalize the rental contract.
            </p>
        </div>
        @if ($contractStatus)
            <span class="pill {{ $contractStatusClass }}">{{ $contractStatusLabel }}</span>
        @else
            <span class="pill pill-gray">Not started</span>
        @endif
    </div>

    <section class="staff-panel" style="margin:16px 0;">
        <div class="panel-head">
            <div>
                <h4>Per-stall Market Staff verification</h4>
                <p class="muted tiny" style="margin:4px 0 0;">
                    One responsible Market Staff member must verify each stall before this reservation can be finalized.
                </p>
            </div>
            <span class="pill {{ $allRequiredStallsVerified ? 'pill-green' : 'pill-yellow' }}">
                {{ $verifiedStallCount }} of {{ $stallVerifications->count() }} stalls verified
            </span>
        </div>

        <div class="mini-stats">
            <div>
                <small>Vendor</small>
                <strong>{{ $reservation->vendor->full_name }}</strong>
            </div>
            <div>
                <small>Business type</small>
                <strong>{{ $reservation->vendor->business_type ?: 'Not provided' }}</strong>
            </div>
            <div>
                <small>Reservation</small>
                <strong>{{ $reservation->code }}</strong>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Stall</th>
                        <th>Map ID</th>
                        <th>Section / block</th>
                        <th>Assigned Market Staff</th>
                        <th>Verification</th>
                        <th>Remarks</th>
                        <th>Verified</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($stallVerifications as $verification)
                        @php
                            $verificationStatus = $verification->staff_verification_status ?: \App\Models\ReservationStall::VERIFICATION_PENDING;
                            $currentStallStaff = $verification->stall?->staff;
                            $assignmentNeedsRepair = ! $verification->responsibleStaff?->isEligibleForResponsibilities() || (int) $verification->responsible_staff_id !== (int) $verification->stall?->staff_id;
                            $eligibleStaffForStall = $eligibleResponsibilityStaff->where('staff_id', $verification->stall?->staff_id);
                        @endphp
                        <tr>
                            <td>{{ $verification->stall?->stall_number ?? 'Stall unavailable' }}</td>
                            <td>{{ $verification->stall?->map_id ?: 'Not recorded' }}</td>
                            <td>
                                {{ $verification->stall?->section ?: 'Not recorded' }}
                                · Block {{ $verification->stall?->block_number ?? 'Not recorded' }}
                            </td>
                            <td>
                                {{ $verification->responsibleStaff?->full_name ?? 'Not assigned' }}
                                @if ($verification->responsibleStaff)
                                    <small style="display:block;">
                                        {{ $verification->responsibleStaff->status }}
                                        · {{ $verification->responsibleStaff->activation_required ? 'Activation pending' : 'Activated' }}
                                    </small>
                                @endif
                                <small style="display:block;">
                                    Current Stall owner: {{ $currentStallStaff?->full_name ?? 'Unavailable' }}
                                    @if ($currentStallStaff)
                                        · {{ $currentStallStaff->status }}
                                        · {{ $currentStallStaff->activation_required ? 'Activation pending' : 'Activated' }}
                                    @endif
                                </small>
                                @if (
                                    $reservation->contract_finalization_status !== \App\Models\Reservation::CONTRACT_FINALIZED
                                    && $assignmentNeedsRepair
                                )
                                    @if ($eligibleStaffForStall->isNotEmpty())
                                        <form method="POST" action="{{ route('admin.reservations.stalls.responsible-staff', [$reservation, $verification->stall_id]) }}" style="display:grid;gap:6px;min-width:190px;margin-top:8px;">
                                            @csrf
                                            @method('PATCH')
                                            <label class="sr-only" for="responsible-staff-{{ $verification->stall_id }}">Repair responsible Market Staff</label>
                                            <select id="responsible-staff-{{ $verification->stall_id }}" name="responsible_staff_id" required>
                                                <option value="">Select current Stall owner</option>
                                                @foreach ($eligibleStaffForStall as $eligibleStaffMember)
                                                    <option value="{{ $eligibleStaffMember->staff_id }}">{{ $eligibleStaffMember->full_name }}</option>
                                                @endforeach
                                            </select>
                                            <button class="btn btn-outline btn-sm" type="submit">Repair assignment</button>
                                        </form>
                                    @else
                                        <small>The current Stall owner is not eligible. Repair the Stall or block assignment first.</small>
                                    @endif
                                @endif
                            </td>
                            <td>
                                <span class="pill {{ $verificationStatus === 'Verified' ? 'pill-green' : ($verificationStatus === 'Rejected' ? 'pill-red' : 'pill-yellow') }}">
                                    {{ $verificationStatus }}
                                </span>
                            </td>
                            <td>{{ $verification->staff_verification_remarks ?: '—' }}</td>
                            <td>
                                @if ($verification->staff_verified_at)
                                    {{ $verification->staff_verified_at->format('M d, Y g:i A') }}
                                    <small>{{ $verification->staff_verified_by_name ?: 'Verifier unavailable' }}</small>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">
                                No reservation-stall responsibility rows are linked. Only a linked approved request or an explicit legacy single-stall record can establish the correct stalls; otherwise manual Admin investigation is required.
                            </td>
                        </tr>
                    @endforelse
                    @foreach ($missingLegacyStalls as $missingLegacyStall)
                        @php
                            $legacyStall = $missingLegacyStall['stall'];
                            $eligibleLegacyStaff = $eligibleResponsibilityStaff->where('staff_id', $legacyStall?->staff_id);
                        @endphp
                        <tr>
                            <td>{{ $legacyStall?->stall_number ?? 'Stall unavailable' }}</td>
                            <td>{{ $legacyStall?->map_id ?: 'Not recorded' }}</td>
                            <td>{{ $legacyStall?->section ?: 'Not recorded' }} · Block {{ $legacyStall?->block_number ?? 'Not recorded' }}</td>
                            <td colspan="4">
                                <strong>Missing reservation-stall responsibility row</strong>
                                @if ($missingLegacyStall['source_request_id'])
                                    <small style="display:block;">Stall list identified from approved request #{{ $missingLegacyStall['source_request_id'] }}; the server will validate all linked rows before repair.</small>
                                @else
                                    <small style="display:block;">Stall identified from the legacy reservation record.</small>
                                @endif
                                @if ($reservation->contract_finalization_status !== \App\Models\Reservation::CONTRACT_FINALIZED)
                                    @if ($eligibleLegacyStaff->isNotEmpty())
                                        <form method="POST" action="{{ route('admin.reservations.stalls.responsible-staff', [$reservation, $legacyStall->stall_id]) }}" style="display:flex;gap:6px;margin-top:8px;">
                                            @csrf
                                            @method('PATCH')
                                            <select name="responsible_staff_id" required aria-label="Assign responsible Staff for missing stall row">
                                                <option value="">Select current Stall owner</option>
                                                @foreach ($eligibleLegacyStaff as $eligibleStaffMember)
                                                    <option value="{{ $eligibleStaffMember->staff_id }}">{{ $eligibleStaffMember->full_name }}</option>
                                                @endforeach
                                            </select>
                                            <button class="btn btn-outline btn-sm" type="submit">Repair missing row</button>
                                        </form>
                                    @else
                                        <small>The current Stall owner is not eligible. Repair the Stall or block assignment first.</small>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    @foreach ($manualInvestigationStalls as $manualStall)
                        <tr>
                            <td>{{ $manualStall['stall']?->stall_number ?? 'Stall #'.$manualStall['stall_id'] }}</td>
                            <td>{{ $manualStall['stall']?->map_id ?: 'Not recorded' }}</td>
                            <td colspan="4">
                                <strong>Missing reservation-stall responsibility row</strong>
                                <small style="display:block;">
                                    Multiple approved requests are linked to this reservation. The expected stall set is ambiguous; investigate manually before creating a responsibility row.
                                </small>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($stallVerifications->contains(fn ($verification) => $verification->responsible_staff_id === null))
            <p class="field-error" style="margin-top:10px;">
                Contract finalization is blocked until every stall has an assigned responsible Market Staff member and that Staff member has verified it. Assignments can only be made to the Active Staff member responsible for the stall.
            </p>
        @endif

        @if ($stallVerifications->contains(fn ($verification) => ($verification->staff_verification_status ?: \App\Models\ReservationStall::VERIFICATION_PENDING) !== \App\Models\ReservationStall::VERIFICATION_VERIFIED))
            <p class="muted tiny" style="margin-top:10px;">
                Pending or rejected stalls must be verified by their assigned Market Staff member before finalization.
            </p>
        @endif
    </section>

    @if (! $contractStatus)
        <p class="muted">Contract finalization tracking has not been started for this reservation.</p>
    @else
        <div class="mini-stats">
            <div>
                <small>Vendor</small>
                <strong>{{ $reservation->vendor->full_name }}</strong>
            </div>
            <div>
                <small>Business</small>
                <strong>{{ $reservation->vendor->business_name ?: 'Not provided' }}</strong>
            </div>
            <div>
                <small>Assigned Market Staff</small>
                <strong>{{ $reservation->staff?->full_name ?? 'Not assigned' }}</strong>
            </div>
            <div>
                <small>Rental period</small>
                <strong>
                    {{ $reservation->start_date?->format('M d, Y') ?? 'Not recorded' }}
                    to {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}
                </strong>
            </div>
            <div>
                <small>Contract duration</small>
                <strong>{{ $reservation->rental_months }} month(s)</strong>
            </div>
            <div>
                <small>Total rental amount</small>
                <strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong>
            </div>
        </div>

        <div class="table-wrap" style="margin-top:16px;">
            <table class="table">
                <thead>
                    <tr>
                        <th>Stall</th>
                        <th>Monthly rental rate</th>
                        <th>Duration</th>
                        <th>Agreed stall amount</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservationStalls as $stall)
                        <tr>
                            <td>{{ $stall->stall_number }}</td>
                            <td>
                                @if ($stall->pivot?->monthly_rental_rate !== null)
                                    ₱{{ number_format((float) $stall->pivot->monthly_rental_rate, 2) }}/month
                                @else
                                    Not recorded
                                @endif
                            </td>
                            <td>{{ $stall->pivot?->rental_months ?? $reservation->rental_months }} month(s)</td>
                            <td>₱{{ number_format((float) ($stall->pivot?->rental_amount ?? 0), 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty">No stall details are linked to this reservation.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @php
            $physicalRequirements = $reservation->contractRequirements;
            $physicalRequirementCount = $physicalRequirements->count();
            $completedPhysicalRequirementCount = $physicalRequirements->filter(
                fn ($requirement): bool => $requirement->isCompleted()
            )->count();
            $pendingPhysicalRequirementCount = $physicalRequirementCount
                - $completedPhysicalRequirementCount;
        @endphp

        <section class="contract-requirements-checklist" aria-labelledby="physical-requirements-heading">
            <header class="contract-requirements-header">
                <div>
                    <h4 id="physical-requirements-heading">Physical requirements checklist</h4>
                    <p class="muted tiny">
                        Vendor digital submissions are shared across eligible reservations. Record office receipt
                        and verify each reservation's physical requirements separately.
                    </p>
                </div>
                <div class="contract-requirements-receipt">
                    @if ($reservation->requirements_submitted_at)
                        <span class="pill pill-green">Requirements received</span>
                        <span class="muted tiny">
                            {{ $reservation->requirements_submitted_at->format('M d, Y g:i A') }}
                        </span>
                    @else
                        <span class="pill pill-yellow">Receipt not recorded</span>
                    @endif
                </div>
            </header>

            <div class="contract-requirements-summary" role="group" aria-label="Physical requirements summary">
                <div><span>Total</span><strong>{{ $physicalRequirementCount }}</strong></div>
                <div class="is-completed"><span>Completed</span><strong>{{ $completedPhysicalRequirementCount }}</strong></div>
                <div><span>Pending</span><strong>{{ $pendingPhysicalRequirementCount }}</strong></div>
            </div>

            @if ($physicalRequirementCount > 0)
                <div
                    class="table-wrap contract-requirements-table-wrap"
                    role="region"
                    aria-label="Scrollable physical requirements table"
                    tabindex="0"
                >
                    <table class="table contract-requirements-table" aria-label="Physical requirements">
                        <thead>
                            <tr>
                                <th scope="col">Requirement</th>
                                <th scope="col">Office Verification Status</th>
                                <th scope="col">Linked Digital File</th>
                                <th scope="col">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($physicalRequirements as $requirement)
                                @php
                                    $vendorDocument = $requirement->vendorDocument;
                                    $hasValidSubmittedFile = $vendorDocument?->hasValidStoredFile() ?? false;
                                    $officeVerificationStatus = $requirement->displayStatus();
                                    $officeStatusPill = $officeVerificationStatus === 'Completed'
                                        ? 'pill-green'
                                        : 'pill-yellow';
                                @endphp

                                <tr>
                                    <td class="contract-requirements-table-name">{{ $requirement->requirement_type }}</td>
                                    <td>
                                        <span class="pill {{ $officeStatusPill }}">{{ $officeVerificationStatus }}</span>
                                    </td>
                                    <td>
                                        @if ($hasValidSubmittedFile)
                                            <a
                                                class="document-view-link"
                                                href="{{ route('admin.documents.file', $vendorDocument) }}"
                                                target="_blank"
                                                rel="noopener"
                                            >View File</a>
                                        @else
                                            <span class="muted tiny">No linked file.</span>
                                        @endif
                                    </td>
                                    <td>
                                        <button
                                            class="btn btn-outline btn-sm"
                                            type="button"
                                            aria-haspopup="dialog"
                                            aria-controls="requirement-review-{{ $requirement->id }}"
                                            aria-label="Review {{ $requirement->requirement_type }}"
                                            data-requirement-review-trigger="requirement-review-{{ $requirement->id }}"
                                        >Review</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @foreach ($physicalRequirements as $requirement)
                    @php
                        $vendorDocument = $requirement->vendorDocument;
                        $hasValidSubmittedFile = $vendorDocument?->hasValidStoredFile() ?? false;
                        $officeVerificationStatus = $requirement->displayStatus();
                        $officeStatusPill = $officeVerificationStatus === 'Completed'
                            ? 'pill-green'
                            : 'pill-yellow';
                        $selectedOfficeStatus = old(
                            'status',
                            $requirement->displayStatus()
                        );
                    @endphp

                    <dialog
                        id="requirement-review-{{ $requirement->id }}"
                        class="contract-requirement-dialog"
                        aria-labelledby="requirement-review-title-{{ $requirement->id }}"
                        aria-describedby="requirement-review-description-{{ $requirement->id }}"
                        aria-modal="true"
                    >
                        <div class="contract-requirement-dialog__content">
                            <header class="contract-requirement-dialog__header">
                                <div>
                                    <p class="contract-requirement-dialog__eyebrow">Physical Requirement Review</p>
                                    <h2
                                        id="requirement-review-title-{{ $requirement->id }}"
                                        tabindex="-1"
                                        data-requirement-review-initial-focus
                                    >{{ $requirement->requirement_type }}</h2>
                                    <p id="requirement-review-description-{{ $requirement->id }}">
                                        Review office receipt and verification separately from any linked digital upload.
                                    </p>
                                </div>
                                <button
                                    class="btn btn-outline btn-sm"
                                    type="button"
                                    aria-label="Close review for {{ $requirement->requirement_type }}"
                                    data-requirement-review-close
                                >Close</button>
                            </header>

                            <div class="contract-requirement-dialog__body">
                                <section class="contract-requirement-dialog__section" aria-labelledby="requirement-receipt-heading-{{ $requirement->id }}">
                                    <h3 id="requirement-receipt-heading-{{ $requirement->id }}">Physical Receipt</h3>
                                    <div class="contract-requirement-dialog__section-content">
                                        @if ($reservation->requirements_submitted_at)
                                            <span class="pill pill-green">Requirements received</span>
                                            <span>{{ $reservation->requirements_submitted_at->format('M d, Y g:i A') }}</span>
                                        @else
                                            <span class="pill pill-yellow">Receipt not recorded</span>
                                        @endif
                                    </div>
                                </section>

                                <section class="contract-requirement-dialog__section" aria-labelledby="requirement-office-heading-{{ $requirement->id }}">
                                    <h3 id="requirement-office-heading-{{ $requirement->id }}">Office Verification</h3>
                                    <div class="contract-requirement-dialog__section-content">
                                        <dl class="contract-requirement-dialog__details">
                                            <div>
                                                <dt>Current status</dt>
                                                <dd><span class="pill {{ $officeStatusPill }}">{{ $officeVerificationStatus }}</span></dd>
                                            </div>
                                            <div>
                                                <dt>Last office review</dt>
                                                <dd>
                                                    @if ($requirement->verified_at)
                                                        {{ $requirement->verified_by_name ?: 'Not recorded' }}
                                                        · {{ $requirement->verified_at->format('M d, Y g:i A') }}
                                                    @else
                                                        Not reviewed
                                                    @endif
                                                </dd>
                                            </div>
                                        </dl>

                                        @if ($contractStatus !== \App\Models\Reservation::CONTRACT_FINALIZED && $reservation->requirements_submitted_at)
                                            <form
                                                id="requirement-verification-form-{{ $requirement->id }}"
                                                method="POST"
                                                action="{{ route('admin.reservations.contract-requirements.update', [$reservation, $requirement]) }}"
                                                class="contract-requirement-dialog__form"
                                            >
                                                @csrf
                                                @method('PATCH')

                                                <div class="contract-requirement-dialog__form-grid">
                                                    <div class="field">
                                                        <label for="requirement-status-{{ $requirement->id }}">Verification status</label>
                                                        <select id="requirement-status-{{ $requirement->id }}" name="status" required>
                                                            <option value="{{ \App\Models\RentalContractRequirement::STATUS_PENDING }}" @selected($selectedOfficeStatus === \App\Models\RentalContractRequirement::STATUS_PENDING)>Pending</option>
                                                            <option value="{{ \App\Models\RentalContractRequirement::STATUS_COMPLETED }}" @selected($selectedOfficeStatus === \App\Models\RentalContractRequirement::STATUS_COMPLETED)>Completed</option>
                                                        </select>
                                                    </div>
                                                    <div class="field">
                                                        <label for="requirement-remarks-{{ $requirement->id }}">Verification remarks</label>
                                                        <textarea
                                                            id="requirement-remarks-{{ $requirement->id }}"
                                                            name="remarks"
                                                            rows="3"
                                                            maxlength="1000"
                                                        >{{ old('remarks', $requirement->remarks) }}</textarea>
                                                    </div>
                                                </div>
                                            </form>
                                        @else
                                            @if ($requirement->remarks)
                                                <p class="contract-requirement-dialog__remarks">
                                                    <strong>Saved verification remarks:</strong>
                                                    {{ $requirement->remarks }}
                                                </p>
                                            @endif

                                            <p class="contract-requirement-dialog__notice muted tiny">
                                                @if ($contractStatus === \App\Models\Reservation::CONTRACT_FINALIZED)
                                                    This contract is finalized; verification is read-only.
                                                @else
                                                    Record the physical requirements as submitted before verifying checklist items.
                                                @endif
                                            </p>
                                        @endif
                                    </div>
                                </section>

                                <section class="contract-requirement-dialog__section" aria-labelledby="requirement-digital-heading-{{ $requirement->id }}">
                                    <h3 id="requirement-digital-heading-{{ $requirement->id }}">Linked Digital Submission</h3>
                                    @if ($vendorDocument)
                                        <dl class="contract-requirement-dialog__details">
                                            <div>
                                                <dt>Document record status</dt>
                                                <dd>{{ $vendorDocument->document_status }}</dd>
                                            </div>
                                            <div>
                                                <dt>Digital verification status</dt>
                                                <dd>{{ $vendorDocument->verification_status }}</dd>
                                            </div>
                                            @if ($vendorDocument->original_filename)
                                                <div class="contract-requirement-dialog__detail-wide">
                                                    <dt>File name</dt>
                                                    <dd>{{ $vendorDocument->original_filename }}</dd>
                                                </div>
                                            @endif
                                        </dl>

                                        @if ($hasValidSubmittedFile)
                                            <a
                                                class="document-view-link"
                                                href="{{ route('admin.documents.file', $vendorDocument) }}"
                                                target="_blank"
                                                rel="noopener"
                                            >View submitted file</a>
                                        @elseif ($requirement->vendor_document_id)
                                            <p class="contract-requirement-dialog__file-note muted tiny">The linked file is unavailable.</p>
                                        @endif

                                        @if ($vendorDocument->verification_remarks)
                                            <p class="contract-requirement-dialog__remarks">
                                                <strong>Digital verification remarks:</strong>
                                                {{ $vendorDocument->verification_remarks }}
                                            </p>
                                        @endif
                                    @else
                                        <p class="contract-requirement-dialog__file-note muted tiny">
                                            @if ($requirement->requirement_type === 'Signed Rental Contract')
                                                Office-only requirement; no digital upload is linked.
                                            @else
                                                No linked digital document.
                                            @endif
                                        </p>
                                    @endif
                                </section>
                            </div>

                            <footer class="contract-requirement-dialog__footer">
                                <button
                                    class="btn btn-outline"
                                    type="button"
                                    data-requirement-review-close
                                >Close</button>
                                @if ($contractStatus !== \App\Models\Reservation::CONTRACT_FINALIZED && $reservation->requirements_submitted_at)
                                    <button
                                        class="btn btn-primary"
                                        type="submit"
                                        form="requirement-verification-form-{{ $requirement->id }}"
                                    >Save Verification</button>
                                @endif
                            </footer>
                        </div>
                    </dialog>
                @endforeach

                <script>
                    (() => {
                        document.querySelectorAll('[data-requirement-review-trigger]').forEach((trigger) => {
                            const dialog = document.getElementById(trigger.dataset.requirementReviewTrigger);

                            if (!dialog || typeof dialog.showModal !== 'function') {
                                return;
                            }

                            trigger.addEventListener('click', () => {
                                if (!dialog.open) {
                                    dialog.showModal();
                                    dialog.querySelector('[data-requirement-review-initial-focus]')?.focus();
                                }
                            });

                            dialog.querySelectorAll('[data-requirement-review-close]').forEach((button) => {
                                button.addEventListener('click', () => dialog.close());
                            });

                            dialog.addEventListener('click', (event) => {
                                if (event.target === dialog) {
                                    dialog.close();
                                }
                            });

                            dialog.addEventListener('close', () => {
                                if (trigger.isConnected) {
                                    trigger.focus();
                                }
                            });
                        });
                    })();
                </script>
            @else
                <div class="contract-requirements-empty">
                    No physical requirements are recorded for this reservation.
                </div>
            @endif
        </section>

        @if ($contractStatus !== \App\Models\Reservation::CONTRACT_FINALIZED)
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;">
                @if ($reservation->reservation_status === 'Confirmed')
                    <form method="POST" action="{{ route('admin.reservations.contract-requirements.submit', $reservation) }}">
                        @csrf
                        @method('PATCH')
                        <button class="btn btn-outline btn-sm" type="submit">
                            {{ $reservation->requirements_submitted_at ? 'Record requirements resubmission' : 'Record requirements submitted' }}
                        </button>
                    </form>
                @endif
                @if ($contractCanFinalize)
                    <form method="POST" action="{{ route('admin.reservations.contract-finalize', $reservation) }}" onsubmit="return confirm('Finalize this rental contract?')">
                        @csrf
                        <button class="btn btn-primary btn-sm" type="submit">Finalize contract</button>
                    </form>
                @endif
            </div>
        @endif

        @if ($reservation->contract_finalized_at)
            <p class="muted tiny">
                Finalized {{ $reservation->contract_finalized_at->format('M d, Y g:i A') }}
                by {{ $reservation->contract_finalized_by_name ?: 'Not recorded' }}.
            </p>
        @endif
    @endif

    @error('contract_finalization') <p class="field-error">{{ $message }}</p> @enderror
    @error('contract_requirements') <p class="field-error">{{ $message }}</p> @enderror
    @error('status') <p class="field-error">{{ $message }}</p> @enderror
    @error('remarks') <p class="field-error">{{ $message }}</p> @enderror
</section>
@endsection
