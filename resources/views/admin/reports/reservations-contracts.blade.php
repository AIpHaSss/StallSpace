@extends('layouts.admin')
@section('title', 'Reservations & Contracts Report')
@section('section', 'Reports')
@section('heading', 'Reservations & Contracts')
@section('subheading', 'Request decisions, reservation history, staff verification, and contract progress.')

@section('actions')
    <a class="btn btn-outline btn-sm reservation-report-print-action" href="{{ $exportUrl }}">Export CSV</a>
    <button class="btn btn-outline btn-sm reservation-report-print-action" type="button" onclick="window.print()">Print report</button>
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
        $contractStatuses = [
            \App\Models\Reservation::CONTRACT_AWAITING_FINALIZATION,
            \App\Models\Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            \App\Models\Reservation::CONTRACT_UNDER_VERIFICATION,
            \App\Models\Reservation::CONTRACT_REQUIREMENTS_INCOMPLETE,
            \App\Models\Reservation::CONTRACT_FINALIZED,
        ];
        $sortLabels = [
            'reservation_date' => 'Reservation date',
            'reservation_id' => 'Reservation reference',
            'reservation_status' => 'Reservation status',
            'total_amount' => 'Saved rental total',
            'stall_count' => 'Stall count',
        ];
        $requestSortLabels = [
            'submitted_at' => 'Submission date',
            'request_status' => 'Request status',
            'request_id' => 'Request reference',
        ];
        $activeFilters = [
            'Search' => $filters['search'] ?? null,
            'Request status' => $filters['request_status'] ?? null,
            'Reservation status' => $filters['reservation_status'] ?? null,
            'Section' => $filters['section'] ?? null,
            'Contract status' => ($filters['contract_status'] ?? '') === 'not-initialized'
                ? 'Not initialized'
                : ($filters['contract_status'] ?? null),
            'Multi-stall reservations' => ($filters['multi_stall'] ?? '') === 'yes'
                ? 'Yes'
                : (($filters['multi_stall'] ?? '') === 'no' ? 'No' : null),
        ];
    @endphp

    <style>
        .reservation-report { display: grid; gap: 18px; }
        .reservation-report .panel { margin: 0; padding: 20px; }
        .reservation-report-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 14px; }
        .reservation-report-heading h2 { margin: 0; color: var(--forest); font-size: 16px; font-weight: 900; }
        .reservation-report-heading p { margin: 4px 0 0; color: var(--muted); font-size: 11px; line-height: 1.5; }
        .reservation-report-form { display: grid; gap: 13px; }
        .reservation-report-primary, .reservation-report-secondary, .reservation-report-custom { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); align-items: end; gap: 11px; }
        .reservation-report-custom { grid-column: span 2; }
        .reservation-report-form label { min-width: 0; margin: 0; }
        .reservation-report-form label > span { display: block; margin-bottom: 5px; color: var(--muted); font-size: 10px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
        .reservation-report-form input, .reservation-report-form select { width: 100%; min-height: 40px; }
        .reservation-report-more { border-top: 1px solid var(--line); padding-top: 11px; }
        .reservation-report-more summary { width: fit-content; color: var(--forest); cursor: pointer; font-size: 12px; font-weight: 800; }
        .reservation-report-more summary:focus-visible { outline: 3px solid var(--forest); outline-offset: 3px; border-radius: 4px; }
        .reservation-report-secondary { margin-top: 13px; }
        .reservation-report-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .reservation-report-error { display: block; margin-top: 4px; color: var(--danger, #a13d35); font-size: 11px; }
        .reservation-report-period { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px 16px; padding: 13px 15px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--paper); }
        .reservation-report-period strong { color: var(--forest); font-size: 12px; }
        .reservation-report-period span { color: var(--muted); font-size: 10px; }
        .reservation-report-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 9px; }
        .reservation-report-chip { padding: 4px 8px; border: 1px solid var(--line); border-radius: 999px; background: #fbfaf3; color: var(--forest); font-size: 10px; font-weight: 700; }
        .reservation-report-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 11px; }
        .reservation-report-stat { min-width: 0; padding: 14px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--paper); }
        .reservation-report-stat span { display: block; color: var(--muted); font-size: 10px; font-weight: 800; }
        .reservation-report-stat strong { display: block; margin: 7px 0 4px; color: var(--forest); font-size: 23px; line-height: 1.15; overflow-wrap: anywhere; }
        .reservation-report-stat small { display: block; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .reservation-report-note { padding: 12px 14px; border-left: 3px solid var(--forest-2); border-radius: 7px; background: #f4f6f1; color: var(--muted); font-size: 10px; line-height: 1.55; }
        .reservation-report-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .reservation-report-grid .panel { min-width: 0; }
        .reservation-report-table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; }
        .reservation-report table.table { min-width: 680px; margin: 0; }
        .reservation-report table.reservation-directory { min-width: 1500px; }
        .reservation-report table.request-directory { min-width: 1300px; }
        .reservation-report .table th { padding: 10px 11px; background: #f4f2e7; color: #64746a; font-size: 10px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        .reservation-report .table td { padding: 10px 11px; font-size: 11px; vertical-align: top; }
        .reservation-report-primary-text { color: var(--forest); font-weight: 800; }
        .reservation-report-secondary-text { display: block; margin-top: 3px; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .reservation-report-empty { padding: 22px !important; color: var(--muted); text-align: center; }
        .reservation-report-result-count { color: var(--muted); font-size: 11px; font-weight: 700; }
        .reservation-report-pagination { margin-top: 12px; }
        .reservation-report-badge { display: inline-flex; padding: 3px 7px; border-radius: 999px; background: #eef0ec; color: var(--forest); font-size: 9px; font-weight: 800; white-space: nowrap; }
        .reservation-report-badge.pending, .reservation-report-badge.awaiting { background: #fff3d8; color: #745a22; }
        .reservation-report-badge.verified, .reservation-report-badge.confirmed, .reservation-report-badge.finalized { background: #e4f2e6; color: #315d3a; }
        .reservation-report-badge.rejected, .reservation-report-badge.cancelled, .reservation-report-badge.incomplete { background: #f9e7e5; color: #8a3833; }
        .reservation-report-caption { margin: 9px 0 0; color: var(--muted); font-size: 10px; line-height: 1.5; }
        @media (max-width: 1000px) { .reservation-report-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 850px) {
            .reservation-report-primary, .reservation-report-secondary, .reservation-report-custom { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .reservation-report-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) {
            .reservation-report .panel { padding: 15px; }
            .reservation-report-custom { grid-column: auto; }
        }
        @media print {
            .sidebar, .topbar, .page-head > div:last-child, .reservation-report-categories-panel,
            .reservation-report-filter-panel, .reservation-report-actions, .reservation-report-pagination { display: none !important; }
            .reservation-report { gap: 9px; }
            .reservation-report .panel, .reservation-report-stat { break-inside: avoid; box-shadow: none; }
            .reservation-report-table-wrap { overflow: visible; }
            .reservation-report table.table { min-width: 0; font-size: 8px; }
        }
    </style>

    <main class="reservation-report">
        <section class="panel reservation-report-categories-panel" aria-labelledby="reservation-report-categories-heading">
            <div class="reservation-report-heading">
                <div>
                    <h2 id="reservation-report-categories-heading">Report categories</h2>
                    <p>Each workspace separates date-based activity from current operational snapshots.</p>
                </div>
            </div>
            @include('admin.reports.partials.category-navigation', ['currentCategory' => 'reservations-contracts'])
        </section>

        <section class="panel reservation-report-filter-panel" aria-labelledby="reservation-report-filter-heading">
            <div class="reservation-report-heading">
                <div>
                    <h2 id="reservation-report-filter-heading">Reporting workspace</h2>
                    <p>Requests use submission/review timestamps, reservations use their scheduled reservation date, and event totals use recorded audit or workflow timestamps. Status cards are current snapshots.</p>
                </div>
            </div>
            <form id="reservation-report-form" class="reservation-report-form" method="GET" action="{{ route('admin.reports.index') }}">
                <input type="hidden" name="category" value="reservations-contracts">
                <div class="reservation-report-primary">
                    <label>
                        <span>Date range</span>
                        <select id="reservation-report-period" name="period">
                            @foreach ($periodLabels as $value => $label)
                                <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label id="reservation-report-anchor" @if ($period === 'custom') hidden @endif>
                        <span>Reference date</span>
                        <input type="date" name="date" value="{{ $date }}" @disabled($period === 'custom')>
                    </label>
                    <div class="reservation-report-custom" id="reservation-report-custom" @if ($period !== 'custom') hidden @endif>
                        <label>
                            <span>Start date</span>
                            <input type="date" name="date_from" value="{{ $period === 'custom' ? $dateFrom : '' }}" @disabled($period !== 'custom')>
                            @error('date_from') <small class="reservation-report-error">{{ $message }}</small> @enderror
                        </label>
                        <label>
                            <span>End date</span>
                            <input type="date" name="date_to" value="{{ $period === 'custom' ? $dateTo : '' }}" @disabled($period !== 'custom')>
                            @error('date_to') <small class="reservation-report-error">{{ $message }}</small> @enderror
                        </label>
                    </div>
                    <label>
                        <span>Search records</span>
                        <input type="search" name="search" maxlength="100" value="{{ $filters['search'] ?? '' }}" placeholder="Vendor, stall, or reference">
                    </label>
                </div>

                <details class="reservation-report-more" @if ($hasSecondaryFilters) open @endif>
                    <summary>More filters @if ($hasSecondaryFilters)<span class="reservation-report-chip">Active</span>@endif</summary>
                    <div class="reservation-report-secondary">
                        <label>
                            <span>Request status</span>
                            <select name="request_status">
                                <option value="">All request statuses</option>
                                @foreach (\App\Models\ReservationRequest::STATUSES as $status)
                                    <option value="{{ $status }}" @selected(($filters['request_status'] ?? '') === $status)>{{ $status }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Reservation status</span>
                            <select name="reservation_status">
                                <option value="">All reservation statuses</option>
                                @foreach (\App\Models\Reservation::STATUSES as $status)
                                    <option value="{{ $status }}" @selected(($filters['reservation_status'] ?? '') === $status)>{{ $status }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Market section</span>
                            <select name="section">
                                <option value="">All sections</option>
                                @foreach ($sections as $section)
                                    <option value="{{ $section }}" @selected(($filters['section'] ?? '') === $section)>{{ $section }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Responsible Market Staff</span>
                            <select name="staff_id">
                                <option value="">All staff assignments</option>
                                @foreach ($staffOptions as $staff)
                                    <option value="{{ $staff->staff_id }}" @selected((string) ($filters['staff_id'] ?? '') === (string) $staff->staff_id)>{{ $staff->full_name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Contract status</span>
                            <select name="contract_status">
                                <option value="">All contract statuses</option>
                                <option value="not-initialized" @selected(($filters['contract_status'] ?? '') === 'not-initialized')>Not initialized</option>
                                @foreach ($contractStatuses as $status)
                                    <option value="{{ $status }}" @selected(($filters['contract_status'] ?? '') === $status)>{{ $status }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Reservation size</span>
                            <select name="multi_stall">
                                <option value="">All reservation sizes</option>
                                <option value="yes" @selected(($filters['multi_stall'] ?? '') === 'yes')>Multi-stall only</option>
                                <option value="no" @selected(($filters['multi_stall'] ?? '') === 'no')>Single-stall only</option>
                            </select>
                        </label>
                        <label>
                            <span>Sort reservations</span>
                            <select name="sort">
                                @foreach ($sortLabels as $value => $label)
                                    <option value="{{ $value }}" @selected(($filters['sort'] ?? 'reservation_date') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Sort requests</span>
                            <select name="request_sort">
                                @foreach ($requestSortLabels as $value => $label)
                                    <option value="{{ $value }}" @selected(($filters['request_sort'] ?? 'submitted_at') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Sort order</span>
                            <select name="direction">
                                <option value="desc" @selected(($filters['direction'] ?? 'desc') === 'desc')>Descending</option>
                                <option value="asc" @selected(($filters['direction'] ?? '') === 'asc')>Ascending</option>
                            </select>
                        </label>
                    </div>
                </details>

                <div class="reservation-report-actions">
                    <button class="btn btn-primary btn-sm" type="submit">Apply filters</button>
                    @if ($hasFilters)
                        <a class="btn btn-soft btn-sm" href="{{ route('admin.reports.index', ['category' => 'reservations-contracts']) }}">Clear filters</a>
                    @endif
                </div>
            </form>
        </section>

        <section class="reservation-report-period" aria-live="polite">
            <strong>{{ $periodLabels[$period] }}: {{ $rangeLabel }}</strong>
            <span>Dates interpreted in {{ $timezone }}. Generated {{ now($timezone)->format('M j, Y g:i A') }}.</span>
        </section>
        <div class="reservation-report-chips" aria-label="Active report filters">
            <span class="reservation-report-chip">{{ $periodLabels[$period] }} · {{ $rangeLabel }}</span>
            @foreach ($activeFilters as $label => $value)
                @if (filled($value))
                    <span class="reservation-report-chip">{{ $label }}: {{ $value }}</span>
                @endif
            @endforeach
            @if (filled($filters['staff_id'] ?? null))
                <span class="reservation-report-chip">Responsible staff: {{ $staffNames[(string) $filters['staff_id']] ?? 'Selected staff' }}</span>
            @endif
            @if (($filters['sort'] ?? 'reservation_date') !== 'reservation_date' || ($filters['request_sort'] ?? 'submitted_at') !== 'submitted_at' || ($filters['direction'] ?? 'desc') !== 'desc')
                <span class="reservation-report-chip">Sort: reservations by {{ $sortLabels[$filters['sort'] ?? 'reservation_date'] }}; requests by {{ $requestSortLabels[$filters['request_sort'] ?? 'submitted_at'] }} ({{ $filters['direction'] ?? 'desc' }})</span>
            @endif
        </div>

        <section class="reservation-report-summary" aria-label="Reservation and contract summary">
            <article class="reservation-report-stat">
                <span>Requests submitted in period</span>
                <strong>{{ number_format($summary['metrics']['requests_submitted_in_period']) }}</strong>
                <small>Based on request submitted_at timestamps.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Pending requests</span>
                <strong>{{ number_format($summary['metrics']['pending_requests']) }}</strong>
                <small>Current requests awaiting Admin review.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Decisions in period</span>
                <strong>{{ number_format($summary['metrics']['requests_approved_in_period'] + $summary['metrics']['requests_rejected_in_period']) }}</strong>
                <small>{{ number_format($summary['metrics']['requests_approved_in_period']) }} approved, {{ number_format($summary['metrics']['requests_rejected_in_period']) }} rejected by reviewed_at.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Reservations by scheduled date</span>
                <strong>{{ number_format($summary['metrics']['reservations_by_date_in_period']) }}</strong>
                <small>Current reservation records whose reservation_date falls in this period; not confirmation dates.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Reservation status events</span>
                <strong>{{ number_format($summary['metrics']['confirmations_in_period'] + $summary['metrics']['cancellations_in_period'] + $summary['metrics']['completions_in_period']) }}</strong>
                <small>{{ number_format($summary['metrics']['confirmations_in_period']) }} confirmed, {{ number_format($summary['metrics']['cancellations_in_period']) }} cancelled, {{ number_format($summary['metrics']['completions_in_period']) }} completed based on audit history.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Current contracts</span>
                <strong>{{ number_format($summary['metrics']['total_contracts']) }}</strong>
                <small>Reservations with an initialized contract status; one contract per overall reservation.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Finalized contracts</span>
                <strong>{{ number_format($summary['metrics']['finalized_contracts']) }}</strong>
                <small>Current status snapshot. Finalizations this period: {{ number_format($summary['metrics']['contracts_finalized_in_period']) }}.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Outstanding requirements</span>
                <strong>{{ number_format($summary['metrics']['requirements_outstanding']) }}</strong>
                <small>Current initialized contracts with incomplete or unverified checklist items.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Current verified stall responsibilities</span>
                <strong>{{ number_format($summary['metrics']['verified_stall_responsibilities']) }}</strong>
                <small>Current stall-level verification matching the assigned responsible staff.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Pending or rejected verifications</span>
                <strong>{{ number_format($summary['metrics']['pending_stall_verifications'] + $summary['metrics']['rejected_stall_verifications']) }}</strong>
                <small>Current verification snapshot; audit events below represent period activity.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Multi-stall reservations</span>
                <strong>{{ number_format($summary['metrics']['multi_stall_reservations']) }}</strong>
                <small>Distinct overall reservations containing more than one stall.</small>
            </article>
            <article class="reservation-report-stat">
                <span>Request rows missing responsibility</span>
                <strong>{{ number_format($summary['metrics']['pending_requests_missing_responsibility']) }}</strong>
                <small>Current pending requests with at least one unassigned stall responsibility.</small>
            </article>
        </section>

        <section class="reservation-report-note" aria-label="Report definitions">
            <strong>How to read this report:</strong>
            Request submission and review counts use stored timestamps. Reservation-date counts describe scheduled dates, not historical confirmations. Reservation status, verification, contract, and requirement cards are current snapshots. Audit-derived status and verification events are best-effort because audit logging may not cover older changes. Rental Summary endorsements and Admin decisions use their saved event timestamps. A request-stage staff verification status is not stored, so pending requests are not labeled as awaiting staff verification.
        </section>

        <section class="reservation-report-grid" aria-label="Current status breakdowns">
            @foreach ([
                'Request status (current snapshot)' => $summary['request_statuses'],
                'Reservation status (current snapshot)' => $summary['reservation_statuses'],
                'Contract status (current snapshot)' => $summary['contract_statuses'],
                'Current stall verification status' => $summary['verification_statuses'],
                'Latest Rental Summary review cycle' => $summary['latest_review_cycle_statuses'],
            ] as $title => $rows)
                <section class="panel" aria-label="{{ $title }}">
                    <div class="reservation-report-heading">
                        <div>
                            <h2>{{ $title }}</h2>
                            <p>Distinct stored records, grouped by the current saved status.</p>
                        </div>
                    </div>
                    <div class="reservation-report-table-wrap">
                        <table class="table">
                            <thead><tr><th>Status</th><th>Count</th><th>Share</th></tr></thead>
                            <tbody>
                                @forelse ($rows as $row)
                                    <tr>
                                        <td>{{ $row['label'] }}</td>
                                        <td>{{ number_format($row['total']) }}</td>
                                        <td>{{ number_format($row['percentage'], 1) }}%</td>
                                    </tr>
                                @empty
                                    <tr><td class="reservation-report-empty" colspan="3">No records are available for this breakdown.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            @endforeach
        </section>

        <section class="panel" aria-labelledby="reservation-requirements-heading">
            <div class="reservation-report-heading">
                <div>
                    <h2 id="reservation-requirements-heading">Contract checklist by requirement type</h2>
                    <p>Completion requires a completed status plus stored verifier type and verification timestamp.</p>
                </div>
            </div>
            <div class="reservation-report-table-wrap">
                <table class="table">
                    <thead><tr><th>Requirement type</th><th>Items</th><th>Completed</th><th>Outstanding</th></tr></thead>
                    <tbody>
                        @forelse ($summary['requirement_types'] as $row)
                            <tr>
                                <td>{{ $row['type'] }}</td>
                                <td>{{ number_format($row['total']) }}</td>
                                <td>{{ number_format($row['completed']) }}</td>
                                <td>{{ number_format($row['outstanding']) }}</td>
                            </tr>
                        @empty
                            <tr><td class="reservation-report-empty" colspan="4">No contract checklist requirements have been recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel" aria-labelledby="reservation-report-trend-heading">
            <div class="reservation-report-heading">
                <div>
                    <h2 id="reservation-report-trend-heading">Recorded activity by {{ $summary['trends']['unit'] }}</h2>
                    <p>Each series uses its own stored event date. Reservation status events come from audit logs and may be incomplete for older records.</p>
                </div>
            </div>
            <div class="reservation-report-table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Period</th><th>Submitted</th><th>Approved</th><th>Rejected</th>
                            <th>Confirmed</th><th>Cancelled</th><th>Completed</th><th>Staff verification</th>
                            <th>Staff endorsements</th><th>Admin approvals</th><th>Returned</th><th>Finalized</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($summary['trends']['rows'] as $row)
                            <tr>
                                <td>{{ $row['period'] }}</td>
                                <td>{{ number_format($row['requests_submitted']) }}</td>
                                <td>{{ number_format($row['requests_approved']) }}</td>
                                <td>{{ number_format($row['requests_rejected']) }}</td>
                                <td>{{ number_format($row['reservations_confirmed']) }}</td>
                                <td>{{ number_format($row['reservations_cancelled']) }}</td>
                                <td>{{ number_format($row['reservations_completed']) }}</td>
                                <td>{{ number_format($row['staff_verification_events']) }}</td>
                                <td>{{ number_format($row['staff_endorsements']) }}</td>
                                <td>{{ number_format($row['admin_summary_approvals']) }}</td>
                                <td>{{ number_format($row['admin_summary_returns']) }}</td>
                                <td>{{ number_format($row['contracts_finalized']) }}</td>
                            </tr>
                        @empty
                            <tr><td class="reservation-report-empty" colspan="12">No activity was recorded for this reporting period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="reservation-report-grid" aria-label="Recorded staff activity">
            <section class="panel">
                <div class="reservation-report-heading">
                    <div><h2>Staff verification activity</h2><p>Audit actor attribution, when recorded, within this period.</p></div>
                </div>
                <div class="reservation-report-table-wrap">
                    <table class="table">
                        <thead><tr><th>Recorded actor</th><th>Actor type</th><th>Events</th><th>Verified</th><th>Rejected</th></tr></thead>
                        <tbody>
                            @forelse ($summary['verification_activity_by_staff'] as $row)
                                <tr><td>{{ $row['name'] }}</td><td>{{ $row['type'] }}</td><td>{{ $row['events'] }}</td><td>{{ $row['verified'] }}</td><td>{{ $row['rejected'] }}</td></tr>
                            @empty
                                <tr><td class="reservation-report-empty" colspan="5">No attributed verification audit events in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
            <section class="panel">
                <div class="reservation-report-heading">
                    <div><h2>Rental Summary endorsements</h2><p>Saved staff identity snapshots for endorsements submitted within this period.</p></div>
                </div>
                <div class="reservation-report-table-wrap">
                    <table class="table">
                        <thead><tr><th>Recorded staff name</th><th>Endorsements</th></tr></thead>
                        <tbody>
                            @forelse ($summary['staff_endorsements_by_staff'] as $row)
                                <tr><td>{{ $row['name'] ?: 'Not recorded' }}</td><td>{{ $row['endorsements'] }}</td></tr>
                            @empty
                                <tr><td class="reservation-report-empty" colspan="2">No staff endorsements were recorded in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
            <section class="panel">
                <div class="reservation-report-heading">
                    <div><h2>Admin Rental Summary decisions</h2><p>Decision events grouped by the saved reviewer name, where available.</p></div>
                </div>
                <div class="reservation-report-table-wrap">
                    <table class="table">
                        <thead><tr><th>Recorded reviewer</th><th>Decisions</th><th>Approved</th><th>Returned</th></tr></thead>
                        <tbody>
                            @forelse ($summary['admin_review_activity_by_admin'] as $row)
                                <tr><td>{{ $row['name'] }}</td><td>{{ $row['decisions'] }}</td><td>{{ $row['approved'] }}</td><td>{{ $row['returned'] }}</td></tr>
                            @empty
                                <tr><td class="reservation-report-empty" colspan="4">No Admin Rental Summary decisions were recorded in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </section>

        <section class="panel" aria-labelledby="reservation-directory-heading">
            <div class="reservation-report-heading">
                <div>
                    <h2 id="reservation-directory-heading">Reservation &amp; contract directory</h2>
                    <p>Each row represents one overall reservation and shared contract, regardless of stall count.</p>
                </div>
                <span class="reservation-report-result-count">{{ number_format($reservations->total()) }} matching reservations</span>
            </div>
            <div class="reservation-report-table-wrap">
                <table class="table reservation-directory">
                    <thead>
                        <tr>
                            <th>Reservation</th><th>Vendor / business</th><th>Stalls &amp; sections</th>
                            <th>Reservation date</th><th>Submitted</th><th>Request</th><th>Reservation status</th>
                            <th>Staff verification</th><th>Contract status</th><th>Latest summary review</th>
                            <th>Requirements</th><th>Signed rental contract</th><th>Saved monthly rates</th>
                            <th>Saved rental total</th><th>Finalized at</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($reservations as $row)
                            <tr>
                                <td><span class="reservation-report-primary-text">{{ $row['reference'] }}</span><span class="reservation-report-secondary-text">{{ $row['stall_count'] }} stall(s)</span></td>
                                <td>{{ $row['vendor'] }}</td>
                                <td>{{ implode(', ', $row['stalls']) ?: 'No stalls recorded' }}<span class="reservation-report-secondary-text">{{ implode(', ', $row['sections']) ?: 'Section not recorded' }}</span></td>
                                <td>{{ $row['reservation_date'] ?? 'Not recorded' }}</td>
                                <td>{{ $row['request_submitted_at'] ?? 'No linked request' }}</td>
                                <td>{{ $row['request_status'] }}</td>
                                <td><span class="reservation-report-badge {{ \Illuminate\Support\Str::lower($row['reservation_status']) }}">{{ $row['reservation_status'] }}</span></td>
                                <td>
                                    {{ $row['verification_progress'] }}
                                    @foreach ($row['verification_rows'] as $verification)
                                        <span class="reservation-report-secondary-text">{{ $verification['stall'] }} · {{ $verification['responsible_staff'] }} · {{ $verification['verification'] }}</span>
                                    @endforeach
                                </td>
                                <td><span class="reservation-report-badge {{ \Illuminate\Support\Str::contains(\Illuminate\Support\Str::lower($row['contract_status']), 'finalized') ? 'finalized' : (\Illuminate\Support\Str::contains(\Illuminate\Support\Str::lower($row['contract_status']), 'reject') ? 'incomplete' : 'awaiting') }}">{{ $row['contract_status'] }}</span></td>
                                <td>{{ $row['review_cycle_status'] }}</td>
                                <td>{{ $row['requirements_progress'] }}</td>
                                <td>{{ $row['signed_contract_status'] }}</td>
                                <td>{{ implode('; ', $row['saved_monthly_rates']) ?: 'No saved rates' }}</td>
                                <td>{{ number_format($row['total_amount'], 2) }}</td>
                                <td>{{ $row['contract_finalized_at'] ?? 'Not finalized' }}</td>
                            </tr>
                        @empty
                            <tr><td class="reservation-report-empty" colspan="15">No reservations match the selected date range and filters. Try broadening the reporting period or clearing filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="reservation-report-pagination">{{ $reservations->links('vendor.pagination.stallspace', ['recordLabel' => 'reservations', 'ariaLabel' => 'Reservation directory pages']) }}</div>
            <p class="reservation-report-caption">The saved rental total is the amount stored on the overall reservation. Per-stall rates are read from the saved reservation-stall records and are not recalculated from current stall rates.</p>
            <p class="reservation-report-caption">The directory is paginated; print includes the currently displayed page. Export CSV to include every matching reservation.</p>
        </section>

        <section class="panel" aria-labelledby="request-directory-heading">
            <div class="reservation-report-heading">
                <div>
                    <h2 id="request-directory-heading">Reservation request directory</h2>
                    <p>Submission and review timestamps are preserved independently of reservation scheduled dates.</p>
                </div>
                <span class="reservation-report-result-count">{{ number_format($requests->total()) }} matching requests</span>
            </div>
            <div class="reservation-report-table-wrap">
                <table class="table request-directory">
                    <thead>
                        <tr><th>Request</th><th>Vendor / business</th><th>Source</th><th>Coordinator</th><th>Stalls &amp; responsible staff</th><th>Reservation date</th><th>Submitted</th><th>Reviewed</th><th>Request status</th><th>Reviewed by</th><th>Created reservation</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($requests as $row)
                            <tr>
                                <td><span class="reservation-report-primary-text">{{ $row['reference'] }}</span><span class="reservation-report-secondary-text">{{ $row['stall_count'] }} stall(s)</span></td>
                                <td>{{ $row['vendor'] }}</td>
                                <td>{{ $row['source'] }}</td>
                                <td>{{ $row['coordinator'] }}</td>
                                <td>
                                    @forelse ($row['stall_rows'] as $stall)
                                        <span class="reservation-report-secondary-text">{{ $stall['stall'] }} · {{ $stall['responsible_staff'] }} · {{ $stall['saved_rate'] }}</span>
                                    @empty
                                        Not recorded
                                    @endforelse
                                </td>
                                <td>{{ $row['reservation_date'] ?? 'Not recorded' }}</td>
                                <td>{{ $row['submitted_at'] ?? 'Not recorded' }}</td>
                                <td>{{ $row['reviewed_at'] ?? 'Not reviewed' }}</td>
                                <td><span class="reservation-report-badge {{ \Illuminate\Support\Str::lower($row['request_status']) }}">{{ $row['request_status'] }}</span></td>
                                <td>{{ $row['reviewer'] }}</td>
                                <td>{{ $row['reservation_reference'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="reservation-report-empty" colspan="11">No reservation requests match the selected submission period and filters. Try broadening the period or clearing filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="reservation-report-pagination">{{ $requests->links('vendor.pagination.stallspace', ['recordLabel' => 'requests', 'ariaLabel' => 'Reservation request pages']) }}</div>
            <p class="reservation-report-caption">The request directory is paginated; print includes the currently displayed page. Export CSV to include every matching request.</p>
        </section>
    </main>

    <script>
        (() => {
            const period = document.getElementById('reservation-report-period');
            const anchor = document.getElementById('reservation-report-anchor');
            const custom = document.getElementById('reservation-report-custom');
            const date = document.querySelector('#reservation-report-anchor input[name="date"]');
            const customInputs = custom.querySelectorAll('input');

            const updateDateInputs = () => {
                const isCustom = period.value === 'custom';
                anchor.hidden = isCustom;
                custom.hidden = !isCustom;
                date.disabled = isCustom;
                customInputs.forEach((input) => { input.disabled = !isCustom; });
            };

            period.addEventListener('change', updateDateInputs);
        })();
    </script>
@endsection
