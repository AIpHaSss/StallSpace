@extends('market-staff.layouts.app')

@section('title', 'Reservation Payments')
@section('section', 'Payments')
@section('heading', 'Payments · '.$reservation->code)
@section('subheading', 'Shared base-rental payment ledger for stalls assigned to your Market Staff account.')

@section('content')
    @if (session('success'))
        <div class="staff-alert staff-alert-success" role="status">{{ session('success') }}</div>
    @endif

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Reservation and balance</h2>
                <p>
                    {{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }}
                    · {{ $reservation->vendor?->business_name ?: 'Business name not recorded' }}
                </p>
            </div>
            <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservation->reservation_status ?: 'unknown') }}">
                {{ $reservation->reservation_status ?: 'Not recorded' }}
            </span>
        </div>

        @if ($errors->has('payment'))
            <div class="staff-alert staff-alert-error" role="alert">{{ $errors->first('payment') }}</div>
        @endif

        <div class="staff-vendor-detail-grid">
            <div class="staff-readonly-field">
                <span>Reservation</span>
                <strong>{{ $reservation->code }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Reservation Staff</span>
                <strong>{{ $reservation->staff?->full_name ?: 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Total rental amount</span>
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

        <div class="staff-section-heading staff-actions-spaced">
            <div>
                <h3>Your assigned stalls</h3>
                <p>Only stalls assigned to you are displayed. The balance and payment ledger remain shared by the reservation.</p>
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
                <p>Reservation-level payment details remain available.</p>
            </div>
        @endforelse
    </section>

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Record a payment</h2>
                <p>Receipt numbers are generated automatically. The payment processor is your authenticated Staff account.</p>
            </div>
        </div>

        @if ($reservation->reservation_status === 'Cancelled')
            <div class="staff-empty">
                <strong>Payments cannot be recorded</strong>
                <p>This reservation is cancelled.</p>
            </div>
        @elseif (! $reservation->staff_id)
            <div class="staff-empty">
                <strong>Payment recording is unavailable</strong>
                <p>This reservation has no assigned Market Staff member.</p>
            </div>
        @elseif ($balance <= 0)
            <div class="staff-empty">
                <strong>This reservation is fully paid</strong>
                <p>No additional base-rental payment is due.</p>
            </div>
        @else
            <form
                method="POST"
                action="{{ route('market-staff.payments.store', $reservation->reservation_id) }}"
                data-payment-form
            >
                @csrf
                <input
                    type="hidden"
                    name="submission_token"
                    value="{{ (string) \Illuminate\Support\Str::uuid() }}"
                >

                <div class="staff-filter-grid">
                    <div class="staff-form-field">
                        <label for="payment-type">Payment type</label>
                        <select id="payment-type" name="payment_type" required data-payment-type>
                            @foreach (['Full Payment', 'Installment Payment', 'Partial Payment'] as $type)
                                <option value="{{ $type }}" @selected(old('payment_type', 'Full Payment') === $type)>
                                    {{ $type }}
                                </option>
                            @endforeach
                        </select>
                        @error('payment_type')
                            <small class="field-error">{{ $message }}</small>
                        @enderror
                    </div>

                    <div class="staff-form-field">
                        <label for="payment-amount">Partial amount (₱)</label>
                        <input
                            id="payment-amount"
                            name="amount"
                            type="number"
                            min="0.01"
                            max="{{ number_format((float) $balance, 2, '.', '') }}"
                            step="0.01"
                            value="{{ old('amount') }}"
                            data-payment-amount
                        >
                        <small data-payment-hint>
                            Full payment uses the remaining reservation balance.
                        </small>
                        @error('amount')
                            <small class="field-error">{{ $message }}</small>
                        @enderror
                    </div>

                    <div class="staff-form-field">
                        <label for="payment-date">Payment date</label>
                        <input
                            id="payment-date"
                            name="payment_date"
                            type="date"
                            value="{{ old('payment_date', now()->toDateString()) }}"
                            required
                        >
                        @error('payment_date')
                            <small class="field-error">{{ $message }}</small>
                        @enderror
                    </div>
                </div>

                @error('submission_token')
                    <p class="field-error">{{ $message }}</p>
                @enderror

                <p class="staff-muted">
                    Installment payments apply to the next outstanding installment. Partial payments cannot exceed the remaining reservation balance.
                </p>
                <button class="staff-button staff-button-primary" type="submit">
                    Record payment
                </button>
            </form>

            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    const form = document.querySelector('[data-payment-form]');
                    if (!form) return;

                    const type = form.querySelector('[data-payment-type]');
                    const amount = form.querySelector('[data-payment-amount]');
                    const hint = form.querySelector('[data-payment-hint]');

                    const updateAmountField = function () {
                        const partial = type.value === 'Partial Payment';
                        amount.disabled = !partial;
                        amount.required = partial;
                        hint.textContent = partial
                            ? 'Enter an amount not greater than the remaining reservation balance.'
                            : type.value === 'Installment Payment'
                                ? 'The next outstanding installment balance will be applied.'
                                : 'Full payment uses the remaining reservation balance.';
                    };

                    type.addEventListener('change', updateAmountField);
                    updateAmountField();
                });
            </script>
        @endif
    </section>

    @if ($reservation->installmentSchedule)
        <section class="staff-panel">
            <div class="staff-section-heading">
                <div>
                    <h2>Installment schedule</h2>
                    <p>Installments are shared across the reservation and are not split by stall or Staff member.</p>
                </div>
                <span class="staff-status">{{ $reservation->installmentSchedule->schedule_status }}</span>
            </div>

            <div class="staff-vendor-detail-grid">
                <div class="staff-readonly-field">
                    <span>Contract duration</span>
                    <strong>{{ $reservation->installmentSchedule->number_of_months }} months</strong>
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
                            <th scope="col">Outstanding</th>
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

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Shared payment history</h2>
                <p>Base-rental receipts and payments for the whole reservation.</p>
            </div>
        </div>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Type</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Receipt</th>
                        <th scope="col">Reservation Staff</th>
                        <th scope="col">Processed by</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservation->payments as $payment)
                        <tr>
                            <td>{{ $payment->payment_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                            <td>{{ $payment->payment_type ?: 'Payment' }}</td>
                            <td>₱{{ number_format((float) $payment->amount, 2) }}</td>
                            <td>{{ $payment->official_receipt_no ?: 'Not available' }}</td>
                            <td>{{ $payment->staff?->full_name ?: 'Not recorded' }}</td>
                            <td>{{ $payment->processor_name ?: 'Processor not recorded' }}</td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($payment->payment_status ?: 'unknown') }}">
                                    {{ $payment->payment_status ?: 'Not recorded' }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="staff-empty-cell">No base-rental payments are recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="staff-vendor-actions">
        <a class="staff-button staff-button-secondary" href="{{ route('market-staff.payments.reservations') }}">
            Back to assigned reservations
        </a>
        <a class="staff-button staff-button-secondary" href="{{ route('market-staff.payments.index') }}">
            Payment history
        </a>
    </div>
@endsection
