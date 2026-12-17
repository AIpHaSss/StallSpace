@extends('layouts.admin')
@section('title', 'Reports')
@section('section', 'Reports')
@section('heading', 'Reports')
@section('subheading', 'Review market activity using clearly defined dates and current snapshots.')

@section('actions')
    <button class="btn btn-outline btn-sm report-print-action" type="button" onclick="window.print()">
        Print report
    </button>
@endsection

@section('content')
    @php
        $periodLabels = [
            'daily' => 'Daily',
            'weekly' => 'Weekly',
            'monthly' => 'Monthly',
            'quarterly' => 'Quarterly',
            'yearly' => 'Yearly',
            'custom' => 'Custom range',
        ];
        $reservationDateDirection = $sort === 'reservation_date' && $direction === 'asc'
            ? 'desc'
            : 'asc';
        $reservationIdDirection = $sort === 'reservation_id' && $direction === 'asc'
            ? 'desc'
            : 'asc';
        $reservationStatusDirection = $sort === 'reservation_status' && $direction === 'asc'
            ? 'desc'
            : 'asc';
    @endphp

    <style>
        .reports-workspace { display: grid; gap: 18px; }
        .reports-workspace .panel { margin: 0; padding: 20px; }
        .report-section-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 15px; }
        .report-section-heading h2 { margin: 0; color: var(--forest); font-size: 16px; font-weight: 900; }
        .report-section-heading p { margin: 4px 0 0; color: var(--muted); font-size: 12px; }
        .report-filter-form { display: grid; gap: 14px; }
        .report-filter-primary, .report-custom-range, .report-secondary-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); align-items: end; gap: 12px; }
        .report-custom-range { grid-column: span 2; }
        .report-filter-form .filter-field { min-width: 0; margin: 0; }
        .report-filter-form .filter-field > span, .report-filter-form label > span { display: block; margin-bottom: 5px; color: var(--muted); font-size: 10px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
        .report-filter-form input, .report-filter-form select { width: 100%; min-height: 40px; }
        .report-filter-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .report-more-filters { border-top: 1px solid var(--line); padding-top: 11px; }
        .report-more-filters summary { width: fit-content; color: var(--forest); cursor: pointer; font-size: 12px; font-weight: 800; }
        .report-more-filters summary:focus-visible, .report-sort-link:focus-visible { outline: 3px solid var(--forest); outline-offset: 3px; border-radius: 4px; }
        .report-secondary-grid { margin-top: 13px; }
        .report-error { display: block; margin-top: 4px; color: var(--danger, #a13d35); font-size: 11px; }
        .report-filter-summary { display: grid; gap: 9px; padding: 14px 17px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--paper); }
        .report-filter-summary-top { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 8px 16px; }
        .report-filter-summary-top strong { color: var(--forest); font-size: 13px; }
        .report-filter-summary-top span { color: var(--muted); font-size: 11px; }
        .report-filter-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .report-filter-chip { display: inline-flex; align-items: center; gap: 5px; padding: 4px 8px; border: 1px solid var(--line); border-radius: 999px; background: #fbfaf3; color: var(--forest); font-size: 10px; font-weight: 700; }
        .report-clear-filters { color: var(--forest); font-size: 11px; font-weight: 800; }
        .report-summary-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 11px; }
        .report-stat { min-width: 0; padding: 15px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--paper); }
        .report-stat-label { display: block; color: var(--muted); font-size: 11px; font-weight: 800; }
        .report-stat-value { display: block; margin: 8px 0 4px; color: var(--forest); font-size: 23px; font-weight: 900; line-height: 1.15; overflow-wrap: anywhere; }
        .report-stat-note { display: block; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .report-definition-note { padding: 13px 15px; border-left: 3px solid var(--forest-2); border-radius: 7px; background: #f4f6f1; color: var(--muted); font-size: 11px; line-height: 1.55; }
        .report-status-summary, .report-vendor-summary { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 11px 13px; border: 1px solid var(--line); border-radius: 10px; background: #fbfaf3; }
        .report-status-summary span, .report-vendor-summary span { color: var(--muted); font-size: 11px; }
        .report-status-summary strong, .report-vendor-summary strong { color: var(--forest); }
        .report-result-count { flex: none; color: var(--muted); font-size: 11px; font-weight: 700; }
        .report-table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; }
        .reports-workspace table.table { min-width: 720px; margin: 0; }
        .reports-workspace .table th { padding: 10px 12px; background: #f4f2e7; color: #64746a; font-size: 10px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        .reports-workspace .table td { padding: 11px 12px; font-size: 12px; }
        .report-sort-link { color: inherit; text-decoration: none; }
        .report-sort-indicator { margin-left: 3px; color: var(--forest); }
        .report-table-primary { color: var(--forest); font-weight: 800; }
        .report-table-secondary { display: block; color: var(--muted); font-size: 10px; }
        .report-empty { padding: 22px !important; color: var(--muted); text-align: center; }
        .report-panel-heading { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
        .report-panel-heading h2 { margin: 0; color: var(--forest); font-size: 16px; font-weight: 900; }
        .report-panel-heading p { margin: 4px 0 0; color: var(--muted); font-size: 11px; }
        .report-pagination { margin-top: 12px; }
        [hidden] { display: none !important; }

        @media (max-width: 1100px) {
            .report-summary-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 850px) {
            .report-filter-primary, .report-custom-range, .report-secondary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 560px) {
            .reports-workspace .panel { padding: 15px; }
            .report-custom-range { grid-column: auto; }
            .report-panel-heading { align-items: flex-start; }
            .report-result-count { white-space: nowrap; }
        }
        @media print {
            .sidebar, .topbar, .page-head > div:last-child, .report-categories-panel,
            .report-filter-panel, .report-clear-filters, .report-pagination { display: none !important; }
            .reports-workspace { gap: 10px; }
            .reports-workspace .panel, .report-stat { break-inside: avoid; box-shadow: none; }
            .report-table-wrap { overflow: visible; }
            .reports-workspace table.table { min-width: 0; font-size: 9px; }
        }
    </style>

    <div class="reports-workspace">
        <section class="panel report-categories-panel" aria-labelledby="report-categories-heading">
            <div class="report-section-heading">
                <div>
                    <h2 id="report-categories-heading">Report categories</h2>
                    <p>Choose a category to open its reporting workspace.</p>
                </div>
            </div>
            @include('admin.reports.partials.category-navigation', ['currentCategory' => 'overview'])
        </section>

        <section class="panel report-filter-panel" aria-labelledby="report-filters-heading">
            <div class="report-section-heading">
                <div>
                    <h2 id="report-filters-heading">Reporting workspace</h2>
                    <p>Choose a date range and apply optional filters to the detail tables.</p>
                </div>
            </div>

            <form id="report-filter-form" class="report-filter-form" method="GET" action="{{ route('admin.reports.index') }}">
                <div class="report-filter-primary">
                    <label class="filter-field">
                        <span>Date range</span>
                        <select id="report-period" name="period">
                            @foreach ($periodLabels as $value => $label)
                                <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="filter-field" id="report-anchor-date" @if ($period === 'custom') hidden @endif>
                        <span>Reference date</span>
                        <input type="date" name="date" value="{{ old('date', $date) }}" @if ($period === 'custom') disabled @endif>
                    </label>

                    <div class="report-custom-range" id="report-custom-range" @if ($period !== 'custom') hidden @endif>
                        <label class="filter-field">
                            <span>Start date</span>
                            <input type="date" name="date_from" value="{{ old('date_from', $period === 'custom' ? $dateFrom : '') }}" @if ($period !== 'custom') disabled @endif>
                            @error('date_from') <small class="report-error">{{ $message }}</small> @enderror
                        </label>
                        <label class="filter-field">
                            <span>End date</span>
                            <input type="date" name="date_to" value="{{ old('date_to', $period === 'custom' ? $dateTo : '') }}" @if ($period !== 'custom') disabled @endif>
                            @error('date_to') <small class="report-error">{{ $message }}</small> @enderror
                        </label>
                    </div>

                    <label class="filter-field">
                        <span>Search reservations and vendors</span>
                        <input type="search" name="search" maxlength="100" value="{{ $search }}" placeholder="Name, business, or reservation ID">
                    </label>
                </div>

                <details class="report-more-filters" @if ($hasSecondaryFilters) open @endif>
                    <summary>
                        More filters
                        @if ($hasSecondaryFilters)
                            <span class="report-category-state">Active</span>
                        @endif
                    </summary>
                    <div class="report-secondary-grid">
                        <label class="filter-field">
                            <span>Reservation status</span>
                            <select name="status">
                                <option value="">All reservation statuses</option>
                                @foreach (\App\Models\Reservation::STATUSES as $status)
                                    <option value="{{ $status }}" @selected($selectedStatus === $status)>{{ $status }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="filter-field">
                            <span>Vendor</span>
                            <select name="vendor_id">
                                <option value="">All vendors</option>
                                @foreach ($vendorOptions as $vendorOption)
                                    <option value="{{ $vendorOption->vendor_id }}" @selected((string) $selectedVendorId === (string) $vendorOption->vendor_id)>
                                        {{ $vendorOption->full_name }}
                                    </option>
                                @endforeach
                            </select>
                        </label>
                        <label class="filter-field">
                            <span>Sort reservations by</span>
                            <select name="sort">
                                <option value="reservation_date" @selected($sort === 'reservation_date')>Reservation date</option>
                                <option value="reservation_id" @selected($sort === 'reservation_id')>Reservation number</option>
                                <option value="reservation_status" @selected($sort === 'reservation_status')>Status</option>
                            </select>
                        </label>
                        <label class="filter-field">
                            <span>Sort order</span>
                            <select name="direction">
                                <option value="asc" @selected($direction === 'asc')>Ascending</option>
                                <option value="desc" @selected($direction === 'desc')>Descending</option>
                            </select>
                        </label>
                    </div>
                </details>

                <div class="report-filter-actions">
                    <button class="btn btn-primary btn-sm" type="submit">Apply filters</button>
                    @if ($hasFilters)
                        <a class="btn btn-soft btn-sm" href="{{ route('admin.reports.index') }}">Clear filters</a>
                    @endif
                </div>
            </form>
        </section>

        <section class="report-filter-summary" aria-live="polite">
            <div class="report-filter-summary-top">
                <strong>{{ $periodLabels[$period] }}: {{ $rangeLabel }}</strong>
                <span>Dates interpreted in {{ $timezone }}.</span>
            </div>
            <div class="report-filter-chips" aria-label="Active report filters">
                <span class="report-filter-chip">{{ $periodLabels[$period] }} · {{ $rangeLabel }}</span>
                @if ($search !== '')
                    <span class="report-filter-chip">Search: {{ $search }}</span>
                @endif
                @if ($selectedStatus)
                    <span class="report-filter-chip">Status: {{ $selectedStatus }}</span>
                @endif
                @if ($selectedVendor)
                    <span class="report-filter-chip">Vendor: {{ $selectedVendor->full_name }}</span>
                @endif
                @if ($sort !== 'reservation_date' || $direction !== 'asc')
                    <span class="report-filter-chip">Sort: {{ \Illuminate\Support\Str::headline($sort) }} ({{ $direction }})</span>
                @endif
            </div>
        </section>

        <section class="report-summary-grid" aria-label="Report summary">
            <article class="report-stat">
                <span class="report-stat-label">Reservations in period</span>
                <strong class="report-stat-value">{{ number_format($metrics['reservations']['total']) }}</strong>
                <span class="report-stat-note">Based on reservation date; status counts are current.</span>
            </article>
            <article class="report-stat">
                <span class="report-stat-label">Rental payments collected</span>
                <strong class="report-stat-value">₱{{ number_format($metrics['collected'], 2) }}</strong>
                <span class="report-stat-note">Payment date; Paid and Recorded, including partial payments. Additional charges are separate.</span>
            </article>
            <article class="report-stat">
                <span class="report-stat-label">Active stall inventory</span>
                <strong class="report-stat-value">{{ number_format($metrics['active_stalls']) }}</strong>
                <span class="report-stat-note">Current non-archived inventory.</span>
            </article>
            <article class="report-stat">
                <span class="report-stat-label">Archived stalls</span>
                <strong class="report-stat-value">{{ number_format($metrics['archived_stalls']) }}</strong>
                <span class="report-stat-note">Shown separately; excluded from active inventory.</span>
            </article>
            <article class="report-stat">
                <span class="report-stat-label">Current scheduled balance</span>
                <strong class="report-stat-value">₱{{ number_format($metrics['current_installment_outstanding'], 2) }}</strong>
                <span class="report-stat-note">Outstanding installments for confirmed/completed reservations as of {{ now($timezone)->format('M j, Y') }}; not historical.</span>
            </article>
        </section>

        <div class="report-definition-note" role="note">
            Overview uses <strong>reservation date</strong> for reservations and <strong>payment date</strong> for collections.
            Request submission and approval/review dates are not mixed into these totals. Vendor status, inventory,
            occupied/assigned stalls, and the scheduled balance are current snapshots, not historical values for the selected range.
            The seven-calendar-day delinquency rule is unchanged; detailed delinquency reporting is planned for its category.
        </div>

        <section class="panel" aria-labelledby="reservation-report-heading">
            <div class="report-panel-heading">
                <div>
                    <h2 id="reservation-report-heading">Reservation records</h2>
                    <p>Filtered by reservation date. Shared multi-stall reservations appear once.</p>
                </div>
                <span class="report-result-count">{{ number_format($reservations->total()) }} results</span>
            </div>

            <div class="report-status-summary" aria-label="Reservation statuses in selected period">
                <span>Total: <strong>{{ number_format($metrics['reservations']['total']) }}</strong></span>
                <span>Confirmed: <strong>{{ number_format($metrics['reservations']['confirmed']) }}</strong></span>
                <span>Pending: <strong>{{ number_format($metrics['reservations']['pending']) }}</strong></span>
                <span>Cancelled: <strong>{{ number_format($metrics['reservations']['cancelled']) }}</strong></span>
                <span>Completed: <strong>{{ number_format($metrics['reservations']['completed']) }}</strong></span>
            </div>

            <div class="report-table-wrap" style="margin-top: 12px">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col" aria-sort="{{ $sort === 'reservation_id' ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                                <a class="report-sort-link" href="{{ route('admin.reports.index', array_merge(request()->query(), ['sort' => 'reservation_id', 'direction' => $reservationIdDirection, 'reservation_page' => 1])) }}">
                                    Reservation <span class="report-sort-indicator" aria-hidden="true">{{ $sort === 'reservation_id' ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span>
                                </a>
                            </th>
                            <th scope="col" aria-sort="{{ $sort === 'reservation_date' ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                                <a class="report-sort-link" href="{{ route('admin.reports.index', array_merge(request()->query(), ['sort' => 'reservation_date', 'direction' => $reservationDateDirection, 'reservation_page' => 1])) }}">
                                    Reservation date <span class="report-sort-indicator" aria-hidden="true">{{ $sort === 'reservation_date' ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span>
                                </a>
                            </th>
                            <th scope="col" aria-sort="{{ $sort === 'reservation_status' ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                                <a class="report-sort-link" href="{{ route('admin.reports.index', array_merge(request()->query(), ['sort' => 'reservation_status', 'direction' => $reservationStatusDirection, 'reservation_page' => 1])) }}">
                                    Status <span class="report-sort-indicator" aria-hidden="true">{{ $sort === 'reservation_status' ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span>
                                </a>
                            </th>
                            <th scope="col">Vendor</th>
                            <th scope="col">Stalls</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($reservations as $reservation)
                            <tr>
                                <td class="report-table-primary">{{ $reservation->code }}</td>
                                <td>{{ $reservation->reservation_date?->format('M j, Y') ?? 'Not recorded' }}</td>
                                <td>
                                    <span class="pill plain {{ ['Confirmed' => 'pill-green', 'Pending' => 'pill-yellow', 'Cancelled' => 'pill-gray', 'Completed' => 'pill-gray'][$reservation->reservation_status] ?? '' }}">
                                        {{ $reservation->reservation_status }}
                                    </span>
                                </td>
                                <td>{{ $reservation->vendor?->full_name ?? 'Not recorded' }}</td>
                                <td>
                                    @forelse ($reservation->stalls as $stall)
                                        {{ $stall->stall_number }}@if (! $loop->last), @endif
                                    @empty
                                        —
                                    @endforelse
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td class="report-empty" colspan="5">No reservation records match the selected date range and filters.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="report-pagination">
                {{ $reservations->links('vendor.pagination.stallspace', ['recordLabel' => 'reservations', 'ariaLabel' => 'Reservation report pages']) }}
            </div>
        </section>

        <section class="panel" aria-labelledby="vendor-snapshot-heading">
            <div class="report-panel-heading">
                <div>
                    <h2 id="vendor-snapshot-heading">Current vendor snapshot</h2>
                    <p>Current records and assignments; not filtered by the selected reporting dates. Document contents are not displayed.</p>
                </div>
                <span class="report-result-count">{{ number_format($vendors->total()) }} results</span>
            </div>

            <div class="report-vendor-summary" aria-label="Current vendor status totals">
                <span>Total: <strong>{{ number_format($metrics['vendors']['total']) }}</strong></span>
                <span>Active: <strong>{{ number_format($metrics['vendors']['active']) }}</strong></span>
                <span>Pending: <strong>{{ number_format($metrics['vendors']['pending']) }}</strong></span>
                <span>Inactive: <strong>{{ number_format($metrics['vendors']['inactive']) }}</strong></span>
                <span>Stalls linked to confirmed reservations: <strong>{{ number_format($metrics['assigned_stalls']) }}</strong></span>
                <span>Currently occupied: <strong>{{ number_format($metrics['occupied_stalls']) }}</strong></span>
            </div>

            <div class="report-table-wrap" style="margin-top: 12px">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col">Vendor</th>
                            <th scope="col">Business</th>
                            <th scope="col">Current status</th>
                            <th scope="col">Current reservation stalls</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($vendors as $vendor)
                            <tr>
                                <td class="report-table-primary">{{ $vendor->full_name }}</td>
                                <td>{{ $vendor->business_name ?: 'Not recorded' }}</td>
                                <td>
                                    <span class="pill plain {{ ['Active' => 'pill-green', 'Pending' => 'pill-yellow', 'Inactive' => 'pill-gray'][$vendor->status] ?? '' }}">
                                        {{ $vendor->status }}
                                    </span>
                                </td>
                                <td>
                                    @forelse ($vendor->currentReservation?->stalls ?? [] as $stall)
                                        {{ $stall->stall_number }}@if (! $loop->last), @endif
                                    @empty
                                        —
                                    @endforelse
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td class="report-empty" colspan="4">No vendor records match this search.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="report-pagination">
                {{ $vendors->links('vendor.pagination.stallspace', ['recordLabel' => 'vendors', 'ariaLabel' => 'Vendor snapshot pages']) }}
            </div>
        </section>
    </div>

    <script>
        (() => {
            const period = document.getElementById('report-period');
            const anchorDate = document.getElementById('report-anchor-date');
            const customRange = document.getElementById('report-custom-range');

            if (!period || !anchorDate || !customRange) {
                return;
            }

            const updateDateFields = () => {
                const custom = period.value === 'custom';
                anchorDate.hidden = custom;
                anchorDate.querySelector('input').disabled = custom;
                customRange.hidden = !custom;
                customRange.querySelectorAll('input').forEach((input) => {
                    input.disabled = !custom;
                    input.required = custom;
                });
            };

            period.addEventListener('change', updateDateFields);
            updateDateFields();
        })();
    </script>
@endsection
