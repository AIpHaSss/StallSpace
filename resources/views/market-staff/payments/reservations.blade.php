@extends('market-staff.layouts.app')

@section('title', 'Manage Rental Payments')
@section('section', 'Payments')
@section('heading', 'Manage rental payments')
@section('subheading', 'Reservation payment ledgers for stalls assigned to your Market Staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Assigned reservations</h2>
                <p>Payment balances and installment schedules are shared at the reservation level.</p>
            </div>
            <a class="staff-button staff-button-secondary" href="{{ route('market-staff.payments.index') }}">
                Payment history
            </a>
        </div>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Reservation</th>
                        <th scope="col">Vendor</th>
                        <th scope="col">Your assigned stalls</th>
                        <th scope="col">Status</th>
                        <th scope="col">Total</th>
                        <th scope="col">Paid</th>
                        <th scope="col">Balance</th>
                        <th scope="col">Payments</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservations as $reservation)
                        @php
                            $paidTotal = (float) $reservation->qualifying_paid_total;
                            $balance = max(0, (float) $reservation->total_amount - $paidTotal);
                        @endphp
                        <tr>
                            <td class="staff-table-strong">{{ $reservation->code }}</td>
                            <td>
                                {{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }}
                                @if ($reservation->vendor?->business_name)
                                    <small>{{ $reservation->vendor->business_name }}</small>
                                @endif
                            </td>
                            <td>
                                @if ($reservation->stalls->isNotEmpty())
                                    {{ $reservation->stalls->pluck('stall_number')->join(', ') }}
                                @else
                                    Not recorded
                                @endif
                            </td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservation->reservation_status ?: 'unknown') }}">
                                    {{ $reservation->reservation_status ?: 'Not recorded' }}
                                </span>
                            </td>
                            <td>₱{{ number_format((float) $reservation->total_amount, 2) }}</td>
                            <td>₱{{ number_format($paidTotal, 2) }}</td>
                            <td>₱{{ number_format($balance, 2) }}</td>
                            <td>
                                <a
                                    class="staff-button staff-button-secondary"
                                    href="{{ route('market-staff.payments.reservation', $reservation->reservation_id) }}"
                                >
                                    View payments
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="staff-empty-cell">
                                No reservations are currently assigned to your stalls.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $reservations->links('vendor.pagination.stallspace', ['recordLabel' => 'reservations']) }}
    </section>
@endsection
