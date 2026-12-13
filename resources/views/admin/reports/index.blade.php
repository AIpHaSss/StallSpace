@extends('layouts.admin')
@section('title', 'Reports')
@section('section', 'Reports')
@section('heading', 'Occupancy Reports')
@section('subheading', 'Review daily and monthly occupancy across stall reservations and vendor records.')

@section('actions')
<button class="btn btn-outline btn-sm report-print-action" type="button" onclick="window.print()">
    Print report
</button>
@endsection

@section('content')
@php
    $pillFor = ['Confirmed' => 'pill-green', 'Pending' => 'pill-yellow', 'Cancelled' => 'pill-gray'];
    $vPill = ['Active' => 'pill-green', 'Pending' => 'pill-yellow', 'Inactive' => 'pill-gray'];
@endphp

<style>
    .reports-page {
        display: grid;
        gap: 18px;
    }

    .reports-page .panel {
        margin: 0;
        padding: 20px 22px;
    }

    .report-period-panel {
        background: linear-gradient(120deg, var(--paper), #f5f3e8);
    }

    .report-panel-heading {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 16px;
    }

    .report-panel-heading h2 {
        color: var(--forest);
        font-size: 16px;
        font-weight: 900;
        letter-spacing: -.01em;
    }

    .report-panel-heading p {
        margin-top: 3px;
        color: var(--muted);
        font-size: 12px;
    }

    .report-period-form {
        display: flex;
        align-items: flex-end;
        flex-wrap: wrap;
        gap: 14px;
    }

    .report-date-field {
        width: min(220px, 100%);
        margin: 0;
    }

    .report-date-field span,
    .report-mode-field > span {
        display: block;
        margin-bottom: 6px;
        color: var(--muted);
        font-size: 11px;
        font-weight: 800;
        letter-spacing: .04em;
        text-transform: uppercase;
    }

    .report-mode-field {
        margin: 0;
    }

    .report-period-form .seg {
        gap: 3px;
        padding: 3px;
        border: 1px solid var(--line);
        border-radius: 10px;
        background: #f3f1e7;
    }

    .report-period-form .seg .btn {
        min-width: 82px;
        padding: 7px 12px;
        border: 0;
        border-radius: 7px;
        font-weight: 700;
    }

    .report-period-form .seg .btn:not(.on) {
        background: transparent;
        color: var(--muted);
    }

    .report-period-form .seg .btn:not(.on):hover {
        background: rgba(36, 80, 59, .08);
        color: var(--forest);
    }

    .report-period-caption {
        align-self: center;
        margin-left: auto;
        color: var(--muted);
        font-size: 12px;
    }

    .report-period-caption strong {
        color: var(--forest);
        text-transform: capitalize;
    }

    .report-summary-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 14px;
    }

    .report-stat {
        display: flex;
        min-height: 112px;
        align-items: flex-start;
        gap: 13px;
        padding: 17px;
        border: 1px solid var(--line);
        border-radius: var(--radius);
        background: var(--paper);
    }

    .report-stat-icon {
        display: grid;
        width: 38px;
        height: 38px;
        flex: none;
        place-items: center;
        border-radius: 11px;
        background: var(--green-soft);
        color: var(--forest-2);
    }

    .report-stat-icon .icon {
        width: 18px;
        height: 18px;
    }

    .report-stat-label {
        display: block;
        color: var(--muted);
        font-size: 12px;
        font-weight: 700;
    }

    .report-stat-value {
        display: block;
        margin: 2px 0 1px;
        color: var(--forest);
        font-size: 27px;
        font-weight: 900;
        line-height: 1.15;
    }

    .report-stat-note {
        color: var(--muted);
        font-size: 11px;
    }

    .report-reservation-overview {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 10px;
        margin-top: 16px;
    }

    .report-overview-item {
        padding: 12px 14px;
        border: 1px solid var(--line);
        border-radius: 10px;
        background: #fbfaf3;
    }

    .report-overview-item span {
        display: block;
        color: var(--muted);
        font-size: 11px;
        font-weight: 700;
    }

    .report-overview-item strong {
        display: block;
        margin-top: 2px;
        color: var(--forest);
        font-size: 23px;
        font-weight: 900;
        line-height: 1.2;
    }

    .report-period-totals {
        display: flex;
        flex-wrap: wrap;
        gap: 8px 22px;
        margin-top: 14px;
        color: var(--muted);
        font-size: 12px;
    }

    .report-period-totals strong {
        color: var(--forest);
    }

    .report-table-panel .report-panel-heading {
        align-items: center;
        margin-bottom: 10px;
    }

    .report-live-label {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 5px 9px;
        border-radius: 999px;
        background: var(--green-soft);
        color: var(--forest-2);
        font-size: 10px;
        font-weight: 800;
        letter-spacing: .04em;
        text-transform: uppercase;
    }

    .report-live-label::before {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: var(--green);
        content: '';
    }

    .report-table-wrap {
        overflow-x: auto;
        border: 1px solid var(--line);
        border-radius: 10px;
    }

    .reports-page table.table {
        min-width: 680px;
    }

    .reports-page .table th {
        padding: 11px 13px;
        background: #f4f2e7;
        color: #64746a;
        font-size: 10px;
        letter-spacing: .055em;
        text-transform: uppercase;
    }

    .reports-page .table td {
        padding: 12px 13px;
        font-size: 12px;
    }

    .reports-page .table tbody tr {
        transition: background .15s ease;
    }

    .reports-page .table tbody tr:hover {
        background: #faf9f1;
    }

    .report-table-primary {
        color: var(--forest);
        font-weight: 800;
    }

    .report-table-secondary {
        color: var(--muted);
        font-size: 11px;
    }

    .report-stall-list {
        color: #45594c;
        white-space: normal;
    }

    .report-vendor-summary {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 10px;
        margin: 2px 0 14px;
    }

    .report-vendor-summary > div {
        padding: 10px 12px;
        border: 1px solid var(--line);
        border-radius: 10px;
        background: #fbfaf3;
    }

    .report-vendor-summary small {
        display: block;
        color: var(--muted);
        font-size: 10px;
    }

    .report-vendor-summary strong {
        display: block;
        margin-top: 2px;
        color: var(--forest);
        font-size: 20px;
        font-weight: 900;
    }

    @media (max-width: 920px) {
        .report-summary-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }

        .report-period-caption {
            width: 100%;
            margin-left: 0;
        }
    }

    @media (max-width: 600px) {
        .reports-page .panel {
            padding: 16px;
        }

        .report-summary-grid {
            gap: 9px;
        }

        .report-stat {
            min-height: 100px;
            gap: 9px;
            padding: 12px;
        }

        .report-stat-icon {
            width: 32px;
            height: 32px;
            border-radius: 9px;
        }

        .report-stat-value {
            font-size: 23px;
        }

        .report-reservation-overview,
        .report-vendor-summary {
            gap: 7px;
        }

        .report-overview-item {
            padding: 10px;
        }

        .report-overview-item strong {
            font-size: 20px;
        }

        .report-vendor-summary > div {
            padding: 9px;
        }

        .report-vendor-summary strong {
            font-size: 18px;
        }

        .report-panel-heading {
            gap: 10px;
        }
    }

    @media print {
        body.app {
            display: block;
            background: #fff;
        }

        .sidebar,
        .topbar,
        .page-head > div:last-child {
            display: none !important;
        }

        .main {
            padding: 0;
        }

        .page-head {
            margin: 0 0 14px;
        }

        .page-head h1 {
            font-size: 21px;
        }

        .reports-page {
            gap: 10px;
        }

        .reports-page .panel,
        .report-stat {
            border-color: #c9c9c1;
            background: #fff;
            box-shadow: none;
            break-inside: avoid;
        }

        .report-period-panel {
            background: #fff;
        }

        .report-date-field,
        .report-mode-field {
            display: none;
        }

        .report-period-caption {
            width: auto;
            margin: 0;
        }

        .report-table-wrap {
            overflow: visible;
        }

        .reports-page table.table {
            min-width: 0;
            font-size: 9px;
        }

        .reports-page .table th,
        .reports-page .table td {
            padding: 6px;
        }
    }
</style>

<div class="reports-page">
    <section class="panel report-period-panel">
        <div class="report-panel-heading">
            <div>
                <h2>Reporting period</h2>
                <p>Choose a date and report view to review market activity.</p>
            </div>
            <span class="report-live-label">Live</span>
        </div>

        <form method="GET" action="{{ route('admin.reports.index') }}" class="report-period-form">
            <label class="report-date-field">
                <span>Reporting date</span>
                <input type="date" name="date" value="{{ $date->toDateString() }}">
            </label>

            <div class="report-mode-field">
                <span>View by</span>
                <div class="seg" role="group" aria-label="Reporting period">
                    <button
                        type="submit"
                        name="period"
                        value="daily"
                        class="btn btn-sm {{ $mode === 'daily' ? 'on btn-primary' : 'btn-soft' }}"
                        @if ($mode === 'daily') aria-pressed="true" @else aria-pressed="false" @endif
                    >
                        Daily
                    </button>
                    <button
                        type="submit"
                        name="period"
                        value="monthly"
                        class="btn btn-sm {{ $mode === 'monthly' ? 'on btn-primary' : 'btn-soft' }}"
                        @if ($mode === 'monthly') aria-pressed="true" @else aria-pressed="false" @endif
                    >
                        Monthly
                    </button>
                </div>
            </div>

            <p class="report-period-caption">
                Showing <strong>{{ $mode }}</strong> report for <strong>{{ $label }}</strong>
            </p>
        </form>
    </section>

    <section class="report-summary-grid" aria-label="Vendor summary">
        <article class="report-stat">
            <span class="report-stat-icon">@include('partials.icon', ['name' => 'users'])</span>
            <div>
                <span class="report-stat-label">Total vendors</span>
                <strong class="report-stat-value">{{ $totalVendors }}</strong>
                <span class="report-stat-note">Registered in the market</span>
            </div>
        </article>

        <article class="report-stat">
            <span class="report-stat-icon">@include('partials.icon', ['name' => 'user-check'])</span>
            <div>
                <span class="report-stat-label">Active vendors</span>
                <strong class="report-stat-value">{{ $activeVendors }}</strong>
                <span class="report-stat-note">Currently operating</span>
            </div>
        </article>

        <article class="report-stat">
            <span class="report-stat-icon">@include('partials.icon', ['name' => 'clock'])</span>
            <div>
                <span class="report-stat-label">Pending vendors</span>
                <strong class="report-stat-value">{{ $pendingVendors }}</strong>
                <span class="report-stat-note">Awaiting activation</span>
            </div>
        </article>

        <article class="report-stat">
            <span class="report-stat-icon">@include('partials.icon', ['name' => 'users'])</span>
            <div>
                <span class="report-stat-label">Inactive vendors</span>
                <strong class="report-stat-value">{{ $inactiveVendors }}</strong>
                <span class="report-stat-note">Records retained</span>
            </div>
        </article>
    </section>

    <section class="panel report-table-panel">
        <div class="report-panel-heading">
            <div>
                <h2>Stall reservations</h2>
                <p>Reservation activity for the selected reporting period.</p>
            </div>
            <span class="report-live-label">Live</span>
        </div>

        <div class="report-reservation-overview">
            <div class="report-overview-item">
                <span>Total reservations</span>
                <strong>{{ $reservations->count() }}</strong>
            </div>
            <div class="report-overview-item">
                <span>Confirmed</span>
                <strong>{{ $confirmed }}</strong>
            </div>
            <div class="report-overview-item">
                <span>Pending</span>
                <strong>{{ $pending }}</strong>
            </div>
        </div>

        <div class="report-period-totals">
            <span>Cancelled: <strong>{{ $cancelled }}</strong></span>
            <span>Payments collected in period: <strong>₱{{ number_format($collected, 2) }}</strong></span>
        </div>
    </section>

    <section class="panel report-table-panel">
        <div class="report-panel-heading">
            <div>
                <h2>Reservation records</h2>
                <p>Vendor, stall, date, and status details.</p>
            </div>
            <span class="report-live-label">Live</span>
        </div>

        <div class="report-table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reservation</th>
                        <th>Date</th>
                        <th>Status</th>
                        <th>Vendor</th>
                        <th>Stalls</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($reservations as $r)
                    <tr>
                        <td class="report-table-primary">{{ $r->code }}</td>
                        <td>{{ $r->reservation_date->format('M d') }}</td>
                        <td>
                            <span class="pill plain {{ $pillFor[$r->reservation_status] ?? '' }}">
                                {{ $r->reservation_status }}
                            </span>
                        </td>
                        <td>{{ $r->vendor->full_name }}</td>
                        <td class="report-stall-list">
                            @forelse ($r->stalls as $stall)
                                <span>{{ $stall->stall_number }}</span>@if (!$loop->last), @endif
                            @empty
                                —
                            @endforelse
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
    </section>

    <section class="panel report-table-panel">
        <div class="report-panel-heading">
            <div>
                <h2>Vendor records</h2>
                <p>Current vendor activity and assigned stalls.</p>
            </div>
            <span class="report-live-label">Live</span>
        </div>

        <div class="report-vendor-summary">
            <div>
                <small>Active vendors</small>
                <strong>{{ $activeVendors }}</strong>
            </div>
            <div>
                <small>Assigned stalls</small>
                <strong>{{ $assignedStalls }}</strong>
            </div>
            <div>
                <small>Pending records</small>
                <strong>{{ $pendingVendors }}</strong>
            </div>
        </div>

        <div class="report-table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Vendor</th>
                        <th>Business</th>
                        <th>Status</th>
                        <th>Stalls</th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($vendors as $v)
                    <tr>
                        <td class="report-table-primary">{{ $v->full_name }}</td>
                        <td>{{ $v->business_name }}</td>
                        <td>
                            <span class="pill plain {{ $vPill[$v->status] ?? '' }}">
                                {{ $v->status }}
                            </span>
                        </td>
                        <td class="report-stall-list">
                            @forelse ($v->currentReservation?->stalls ?? [] as $stall)
                                <span>{{ $stall->stall_number }}</span>@if (!$loop->last), @endif
                            @empty
                                —
                            @endforelse
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
