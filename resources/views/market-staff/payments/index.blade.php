@extends('market-staff.layouts.app')

@section('title', 'Payments')
@section('section', 'Payments')
@section('heading', 'Payment history')
@section('subheading', 'Shared reservation-level payment history for reservations with stalls assigned to you.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Payments for assigned reservations</h2>
                <p>{{ $payments->total() }} payment record(s) for reservations with stalls assigned to you.</p>
            </div>
            <a class="staff-button staff-button-primary" href="{{ route('market-staff.payments.reservations') }}">
                Manage rental payments
            </a>
        </div>

        <form method="GET" action="{{ route('market-staff.payments.index') }}" class="staff-filter-grid">
            <div class="staff-form-field">
                <label for="payment-search">Search</label>
                <input
                    id="payment-search"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    maxlength="100"
                    placeholder="Vendor, reservation, receipt, or stall"
                >
            </div>
            <div class="staff-form-field">
                <label for="payment-status">Payment status</label>
                <select id="payment-status" name="status">
                    <option value="">All statuses</option>
                    @foreach (['Paid', 'Recorded'] as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                            {{ $status }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="staff-form-field">
                <label for="payment-date-from">Payment date from</label>
                <input
                    id="payment-date-from"
                    type="date"
                    name="date_from"
                    value="{{ $filters['date_from'] ?? '' }}"
                >
            </div>
            <div class="staff-form-field">
                <label for="payment-date-to">Payment date to</label>
                <input
                    id="payment-date-to"
                    type="date"
                    name="date_to"
                    value="{{ $filters['date_to'] ?? '' }}"
                >
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-secondary" type="submit">Apply filters</button>
                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null) || filled($filters['date_from'] ?? null) || filled($filters['date_to'] ?? null))
                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.payments.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Payment date</th>
                        <th scope="col">Vendor</th>
                        <th scope="col">Reservation</th>
                        <th scope="col">Your assigned stalls</th>
                        <th scope="col">Reservation Staff</th>
                        <th scope="col">Processed by</th>
                        <th scope="col">Type</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Status</th>
                        <th scope="col">Official receipt</th>
                        <th scope="col">Details</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($payments as $payment)
                        <tr>
                            <td>{{ $payment->payment_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                            <td>
                                @if ($payment->reservation?->vendor)
                                    {{ $payment->reservation->vendor->full_name }}
                                    @if ($payment->reservation->vendor->business_name)
                                        <small>{{ $payment->reservation->vendor->business_name }}</small>
                                    @endif
                                @else
                                    Vendor no longer available
                                @endif
                            </td>
                            <td>
                                @if ($payment->reservation)
                                    <span class="staff-table-strong">{{ $payment->reservation->code }}</span>
                                @else
                                    Not available
                                @endif
                            </td>
                            <td>
                                @if ($payment->reservation?->stalls->isNotEmpty())
                                    {{ $payment->reservation->stalls->pluck('stall_number')->join(', ') }}
                                @else
                                    Not recorded
                                @endif
                            </td>
                            <td>{{ $payment->staff?->full_name ?: 'Not recorded' }}</td>
                            <td>{{ $payment->processor_name ?: 'Processor not recorded' }}</td>
                            <td>{{ $payment->payment_type ?: 'Not recorded' }}</td>
                            <td>₱{{ number_format((float) $payment->amount, 2) }}</td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($payment->payment_status ?: 'unknown') }}">
                                    {{ $payment->payment_status ?: 'Not recorded' }}
                                </span>
                            </td>
                            <td>{{ $payment->official_receipt_no ?: 'Not available' }}</td>
                            <td>
                                <a
                                    class="staff-button staff-button-secondary"
                                    href="{{ route('market-staff.payments.show', $payment->payment_id) }}"
                                >
                                    View details
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="staff-empty-cell">
                                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null) || filled($filters['date_from'] ?? null) || filled($filters['date_to'] ?? null))
                                    No payment records match these filters.
                                @else
                                    No payment records are available for your currently assigned vendors.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $payments->links('vendor.pagination.stallspace', ['recordLabel' => 'payments']) }}
    </section>
@endsection
