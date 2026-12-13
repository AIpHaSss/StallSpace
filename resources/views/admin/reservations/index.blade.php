    @extends('layouts.admin')
@section('title', 'Reservations')
@section('section', 'Reservation Management')
@section('heading', 'Reservations')
@section('subheading', 'Record and track stall requests relayed by Market Staff.')

@section('content')
@php
    $pillFor = [
        'Confirmed' => 'pill-green',
        'Pending' => 'pill-yellow',
        'Cancelled' => 'pill-gray'
    ];

    $payPill = [
        'Up-to-Date' => 'pill-green',
        'Partial' => 'pill-yellow',
        'Unpaid' => 'pill-red'
    ];
@endphp

<section class="panel">

    {{-- SUCCESS AND ERROR MESSAGES --}}
    @if (session('success'))
        <div class="alert alert-success" style="margin-bottom: 15px;">
            {{ session('success') }}
        </div>
    @endif

    @if (session('error'))
        <div class="alert alert-error" style="margin-bottom: 15px;">
            {{ session('error') }}
        </div>
    @endif

    {{-- SEARCH AND STATUS FILTER --}}
    <form method="GET"
          action="{{ route('admin.reservations.index') }}"
          class="filters"
          style="grid-template-columns: 1fr 180px">

        <div class="search">
            @include('partials.icon', ['name' => 'search'])
            <input
                type="search"
                name="q"
                value="{{ request('q') }}"
                placeholder="Search vendor, business, or stall..."
            >
        </div>

        <select name="status" data-autosubmit>
            <option value="">All statuses ({{ $counts->sum() }})</option>

            @foreach (\App\Models\Reservation::STATUSES as $s)
                <option value="{{ $s }}" @selected(request('status') === $s)>
                    {{ $s }} ({{ $counts[$s] ?? 0 }})
                </option>
            @endforeach
        </select>
    </form>

    {{-- RESERVATION TABLE --}}
    <div class="table-wrap">
        <table class="table">

            <thead>
                <tr>
                    <th>Reservation</th>
                    <th>Date</th>
                    <th>Vendor</th>
                    <th>Stalls</th>
                    <th>Total</th>
                    <th>Paid</th>
                    <th>Payment</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>

            <tbody>
            @forelse ($reservations as $r)
                <tr>

                    {{-- RESERVATION CODE --}}
                    <td class="strong">
                        {{ $r->code }}
                    </td>

                    {{-- RESERVATION DATE --}}
                    <td>
                        {{ $r->reservation_date->format('M d, Y') }}
                    </td>

                    {{-- VENDOR INFORMATION --}}
                    <td>
                        {{ $r->vendor->full_name }}
                        <small>{{ $r->vendor->business_name }}</small>
                    </td>

                    {{-- RESERVED STALLS --}}
                    <td>
                        @if ($r->stalls->isNotEmpty())

                            @foreach ($r->stalls as $stall)
                                <span style="display: inline-block; margin: 2px 3px 2px 0;">
                                    {{ $stall->stall_number }}
                                </span>
                            @endforeach

                        @elseif ($r->stall)

                            {{-- Compatibility with older reservations --}}
                            {{ $r->stall->stall_number }}

                        @else

                            <span class="hint">No stall assigned</span>

                        @endif
                    </td>

                    {{-- TOTAL AMOUNT --}}
                    <td>
                        ₱{{ number_format($r->total_amount, 2) }}
                    </td>

                    {{-- PAID AMOUNT --}}
                    <td>
                        ₱{{ number_format($r->paid_total, 2) }}
                    </td>

                    {{-- PAYMENT STATUS --}}
                    <td>
                        <span class="pill plain {{ $payPill[$r->payment_status_label] ?? 'pill-gray' }}">
                            {{ $r->payment_status_label }}
                        </span>
                    </td>

                    {{-- RESERVATION STATUS --}}
                    <td>
                        <span class="pill plain {{ $pillFor[$r->reservation_status] ?? '' }}">
                            {{ $r->reservation_status }}
                        </span>
                    </td>

                    {{-- ACTIONS --}}
                    <td>
                        <div style="display: flex; align-items: center; gap: 12px; white-space: nowrap;">

                            {{-- OPEN RESERVATION DETAILS --}}
                            <a class="edit-link"
                               href="{{ route('admin.reservations.show', $r) }}">
                                Open
                            </a>

                            {{-- Do not show cancellation for cancelled reservations. --}}
                            @if ($r->reservation_status !== 'Cancelled')

                                @if ($r->payments->contains(
                                    fn ($payment): bool => in_array($payment->payment_status, ['Paid', 'Recorded'], true)
                                ))

                                    <span style="color: #6b7280;">
                                        Cannot cancel: recorded payments require a refund workflow.
                                    </span>

                                @elseif ($r->payments->isNotEmpty())

                                    <form
                                        method="POST"
                                        action="{{ route('admin.reservations.status', $r) }}"
                                        onsubmit="return confirm('Cancel {{ $r->code }}?');"
                                        style="display: inline;"
                                    >
                                        @csrf
                                        @method('PATCH')

                                        <input
                                            type="hidden"
                                            name="reservation_status"
                                            value="Cancelled"
                                        >

                                        <button
                                            type="submit"
                                            style="background: none; border: none; padding: 0; color: #d97706; cursor: pointer; font: inherit;"
                                        >
                                            Cancel
                                        </button>
                                    </form>

                                @endif

                            @endif

                        </div>
                    </td>

                </tr>

            @empty

                <tr>
                    <td colspan="9" class="empty">
                        No reservations found.
                    </td>
                </tr>

            @endforelse
            </tbody>

        </table>
    </div>

    {{ $reservations->links('vendor.pagination.stallspace', ['recordLabel' => 'reservations']) }}

</section>
@endsection
