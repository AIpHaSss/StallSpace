@extends('layouts.admin')
@section('title', 'Dashboard')
@section('section', 'Market overview')
@section('heading', 'Overall dashboard')
@section('subheading', 'A market-wide view of vendors, stall assignments, and reservations.')

@section('actions')
<form method="GET" action="{{ route('admin.dashboard') }}" class="range-pill">
    @include('partials.icon', ['name' => 'calendar'])
    <input type="date" name="from" value="{{ $from->toDateString() }}" aria-label="From">
    <span>–</span>
    <input type="date" name="to" value="{{ $to->toDateString() }}" aria-label="To">
    <button class="btn btn-soft btn-sm" type="submit">Apply</button>
</form>
@endsection

@section('content')
@php
    $pct = fn ($n) => $periodTotal ? round($n / $periodTotal * 100) : 0;
    $vTotal = max($totalVendors, 1);

    $stats = [
        ['Total vendors', $totalVendors, 'Registered in the market', 'users'],
        ['Active vendors', $activeVendors, 'Currently operating', 'user-check'],
        ['Assigned stalls', $assignedStalls, 'Confirmed stall assignments', 'store'],
        ['Pending reservations', $pendingReservations, 'Awaiting confirmation', 'calendar'],
        ['Active reservations', $activeReservations, 'Currently within rental period', 'calendar'],
        ['Expiring soon', $expiringSoonReservations, 'Ending within 30 days', 'clock'],
        ['Awaiting completion', $awaitingCompletionReservations, 'Rental period has ended', 'alert-circle'],
        ['Completed reservations', $completedReservations, 'Marked completed by admin', 'check-circle'],
    ];

    $pillFor = [
        'Confirmed' => 'pill-green',
        'Pending' => 'pill-yellow',
        'Cancelled' => 'pill-gray',
        'Completed' => 'pill-gray',
    ];
@endphp

<x-portal-welcome-banner
    workspace="ADMINISTRATION WORKSPACE"
    :name="$administratorName"
    description="Oversee vendors, stall assignments, reservations, and market operations."
    mark="A"
/>

{{-- DASHBOARD STATISTICS --}}
<div class="stat-grid">
    @foreach ($stats as [$label, $value, $note, $icon])
        <div class="stat">
            <div class="stat-top">
                <span>{{ $label }}</span>
                @include('partials.icon', ['name' => $icon])
            </div>
            <strong>{{ $value }}</strong>
            <small>{{ $note }}</small>
        </div>
    @endforeach
</div>

<section class="panel" style="margin-top:20px;">
    <h3>Monthly rental payment overview</h3>
    <p class="muted tiny">
        Expected income and collected payments use the selected date range. Outstanding balances and installment counts cover all recorded schedules.
    </p>
    <div class="stat-grid">
        <div class="stat">
            <div class="stat-top"><span>Expected rental income</span></div>
            <strong>₱{{ number_format((float) $expectedMonthlyRentalIncome, 2) }}</strong>
            <small>Installments due {{ $from->format('M d') }}–{{ $to->format('M d, Y') }}</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Collected payments</span></div>
            <strong>₱{{ number_format((float) $collectedRentalPayments, 2) }}</strong>
            <small>Recorded in the selected date range</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Outstanding balance</span></div>
            <strong>₱{{ number_format((float) $rentalOutstandingBalance, 2) }}</strong>
            <small>All unpaid scheduled amounts</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Paid installments</span></div>
            <strong>{{ $paidInstallments }}</strong>
            <small>Balance is zero</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Partially paid</span></div>
            <strong>{{ $partiallyPaidInstallments }}</strong>
            <small>Remaining balance is still due</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Unpaid installments</span></div>
            <strong>{{ $unpaidInstallments }}</strong>
            <small>No payment allocated</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Overdue installments</span></div>
            <strong>{{ $overdueInstallments }}</strong>
            <small>Outstanding after the due date</small>
        </div>
    </div>
</section>

<div class="dash-grid">
    <div>
        {{-- RESERVATION OVERVIEW --}}
        <section class="panel">
            <h3>Reservation overview</h3>

            <div class="big">
                {{ $periodTotal }}
                <small>total reservations this period</small>
            </div>

            <div class="bar-row">
                <span>Confirmed</span>
                <div class="bar">
                    <i style="width: {{ $pct($periodConfirmed) }}%; background: var(--green)"></i>
                </div>
                <b>{{ $periodConfirmed }}</b>
            </div>

            <div class="bar-row">
                <span>Pending</span>
                <div class="bar">
                    <i style="width: {{ $pct($periodPending) }}%; background: #e0bf55"></i>
                </div>
                <b>{{ $periodPending }}</b>
            </div>
        </section>

        {{-- RECENT RESERVATIONS --}}
        <section class="panel">
            <h3>Recent reservations</h3>

            <p class="muted tiny" style="margin:-8px 0 8px">
                Latest records in the selected reporting period
            </p>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Reservation</th>
                            <th>Date</th>
                            <th>Vendor</th>
                            <th>Stalls</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>
                    @forelse ($recent as $r)
                        <tr>
                            <td class="strong">
                                <a href="{{ route('admin.reservations.show', $r) }}" style="text-decoration:none">
                                    {{ $r->code }}
                                </a>
                            </td>

                            <td>{{ $r->reservation_date->format('M d') }}</td>

                            <td>{{ $r->vendor->full_name }}</td>

                            <td>
                                @forelse ($r->stalls as $stall)
                                    <span>{{ $stall->stall_number }}</span>@if (!$loop->last), @endif
                                @empty
                                    —
                                @endforelse
                            </td>

                            <td>
                                <span class="pill plain {{ $pillFor[$r->reservation_status] ?? '' }}">
                                    {{ $r->reservation_status }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No reservations in this period.</td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            <p class="muted tiny" style="margin-top:10px">
                Showing {{ $recent->count() }} reservation records
            </p>
        </section>
    </div>

    <div>
        {{-- VENDOR STATUS --}}
        <section class="panel">
            <h3>Vendor status</h3>

            <p class="muted tiny" style="margin-top:-8px">
                {{ $totalVendors }} registered vendors
            </p>

            <div class="stack-bar">
                <i style="width: {{ $activeVendors / $vTotal * 100 }}%; background: var(--green)"></i>
                <i style="width: {{ $pendingVendors / $vTotal * 100 }}%; background: #e0bf55"></i>
                <i style="width: {{ $inactiveVendors / $vTotal * 100 }}%; background: #b9b8ad"></i>
            </div>

            <ul class="legend">
                <li>
                    <span class="dot" style="background: var(--green)"></span>
                    Active <b>{{ $activeVendors }}</b>
                </li>
                <li>
                    <span class="dot" style="background: #e0bf55"></span>
                    Pending activation <b>{{ $pendingVendors }}</b>
                </li>
                <li>
                    <span class="dot" style="background: #b9b8ad"></span>
                    Inactive <b>{{ $inactiveVendors }}</b>
                </li>
            </ul>
        </section>

        {{-- NEEDS ATTENTION --}}
        <section class="panel">
            <h3>Needs attention</h3>

            <div class="attn attn-yellow">
                <strong>{{ $pendingReservations }}</strong>
                <div>
                    <b>Pending reservations</b><br>
                    <small>Review and confirm requests</small>
                </div>
            </div>

            <div class="attn attn-gray">
                <strong>{{ $pendingVendors }}</strong>
                <div>
                    <b>Vendors awaiting activation</b><br>
                    <small>Verify pending vendor records</small>
                </div>
            </div>

            <div class="attn attn-yellow">
                <strong>{{ $expiringSoonReservations }}</strong>
                <div>
                    <b>Expiring reservations</b><br>
                    <small>Review upcoming rental endings</small>
                </div>
            </div>

            <div class="attn attn-gray">
                <strong>{{ $awaitingCompletionReservations }}</strong>
                <div>
                    <b>Awaiting completion</b><br>
                    <small>Review reservations past their end date</small>
                </div>
            </div>

            <p class="muted tiny">Quick access</p>

            <div class="quick">
                <a class="btn btn-primary btn-sm" href="{{ route('admin.vendors.index') }}">
                    Manage vendors
                </a>

                <a class="btn btn-soft btn-sm" href="{{ route('admin.reports.index') }}">
                    View reports
                </a>
            </div>
        </section>
    </div>
</div>
@endsection
