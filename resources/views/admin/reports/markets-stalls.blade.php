@extends('layouts.admin')
@section('title', 'Markets & Stalls Report')
@section('section', 'Reports')
@section('heading', 'Markets & Stalls')
@section('subheading', 'Current inventory and occupancy, with recorded stall and reservation activity for the selected period.')

@section('actions')
    <a class="btn btn-outline btn-sm report-print-action" href="{{ $exportUrl }}">Export CSV</a>
    <button class="btn btn-outline btn-sm report-print-action" type="button" onclick="window.print()">Print report</button>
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
        $occupancyLabels = [
            'occupied' => 'Occupied',
            'available' => 'Available',
            'other' => 'Other active states',
            'archived' => 'Archived',
        ];
        $staffNames = $summary['staff']->mapWithKeys(
            fn ($staff): array => [(string) $staff->staff_id => $staff->full_name]
        );
    @endphp

    <style>
        .market-report { display: grid; gap: 18px; }
        .market-report .panel { margin: 0; padding: 20px; }
        .market-report-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 14px; }
        .market-report-heading h2 { margin: 0; color: var(--forest); font-size: 16px; font-weight: 900; }
        .market-report-heading p { margin: 4px 0 0; color: var(--muted); font-size: 11px; line-height: 1.5; }
        .market-report-form { display: grid; gap: 13px; }
        .market-report-primary, .market-report-secondary, .market-report-custom { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); align-items: end; gap: 11px; }
        .market-report-custom { grid-column: span 2; }
        .market-report-form label { min-width: 0; margin: 0; }
        .market-report-form label > span { display: block; margin-bottom: 5px; color: var(--muted); font-size: 10px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
        .market-report-form input, .market-report-form select { width: 100%; min-height: 40px; }
        .market-report-more { border-top: 1px solid var(--line); padding-top: 11px; }
        .market-report-more summary { width: fit-content; color: var(--forest); cursor: pointer; font-size: 12px; font-weight: 800; }
        .market-report-more summary:focus-visible { outline: 3px solid var(--forest); outline-offset: 3px; border-radius: 4px; }
        .market-report-secondary { margin-top: 13px; }
        .market-report-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .market-report-errors { display: block; margin-top: 4px; color: var(--danger, #a13d35); font-size: 11px; }
        .market-report-period { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px 16px; padding: 13px 15px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--paper); }
        .market-report-period strong { color: var(--forest); font-size: 12px; }
        .market-report-period span { color: var(--muted); font-size: 10px; }
        .market-report-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 9px; }
        .market-report-chip { padding: 4px 8px; border: 1px solid var(--line); border-radius: 999px; background: #fbfaf3; color: var(--forest); font-size: 10px; font-weight: 700; }
        .market-report-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 11px; }
        .market-report-stat { min-width: 0; padding: 14px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--paper); }
        .market-report-stat span { display: block; color: var(--muted); font-size: 10px; font-weight: 800; }
        .market-report-stat strong { display: block; margin: 7px 0 4px; color: var(--forest); font-size: 23px; line-height: 1.15; overflow-wrap: anywhere; }
        .market-report-stat small { display: block; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .market-report-note { padding: 12px 14px; border-left: 3px solid var(--forest-2); border-radius: 7px; background: #f4f6f1; color: var(--muted); font-size: 10px; line-height: 1.55; }
        .market-report-section-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .market-report-section-grid .panel { min-width: 0; }
        .market-report-group-list { display: grid; gap: 11px; }
        .market-report-group { display: grid; gap: 5px; }
        .market-report-group-label { display: flex; justify-content: space-between; gap: 10px; color: var(--forest); font-size: 11px; font-weight: 800; }
        .market-report-group-label span:last-child { color: var(--muted); font-weight: 700; }
        .market-report-bar { display: flex; height: 8px; overflow: hidden; border-radius: 999px; background: #e7e9e3; }
        .market-report-bar-occupied { background: var(--forest-2); }
        .market-report-bar-available { background: #9dc9a4; }
        .market-report-table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; }
        .market-report table.table { min-width: 1050px; margin: 0; }
        .market-report .table th { padding: 10px 11px; background: #f4f2e7; color: #64746a; font-size: 10px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        .market-report .table td { padding: 10px 11px; font-size: 11px; vertical-align: top; }
        .market-report-primary { color: var(--forest); font-weight: 800; }
        .market-report-secondary-text { display: block; margin-top: 3px; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .market-report-empty { padding: 22px !important; color: var(--muted); text-align: center; }
        .market-report-pagination { margin-top: 12px; }
        .market-report-result-count { color: var(--muted); font-size: 11px; font-weight: 700; }
        @media (max-width: 1000px) { .market-report-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 850px) {
            .market-report-primary, .market-report-secondary, .market-report-custom { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .market-report-section-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) {
            .market-report .panel { padding: 15px; }
            .market-report-custom { grid-column: auto; }
        }
        @media print {
            .sidebar, .topbar, .page-head > div:last-child, .market-report-categories-panel,
            .market-report-filter-panel, .market-report-actions, .market-report-pagination { display: none !important; }
            .market-report { gap: 9px; }
            .market-report .panel, .market-report-stat { break-inside: avoid; box-shadow: none; }
            .market-report-table-wrap { overflow: visible; }
            .market-report table.table { min-width: 0; font-size: 8px; }
        }
    </style>

    <main class="market-report">
        <section class="panel market-report-categories-panel" aria-labelledby="market-report-categories-heading">
            <div class="market-report-heading">
                <div>
                    <h2 id="market-report-categories-heading">Report categories</h2>
                    <p>Choose a focused workspace. Additional categories will become available as they are implemented.</p>
                </div>
            </div>
            @include('admin.reports.partials.category-navigation', ['currentCategory' => 'markets-stalls'])
        </section>

        <section class="panel market-report-filter-panel" aria-labelledby="market-report-filter-heading">
            <div class="market-report-heading">
                <div>
                    <h2 id="market-report-filter-heading">Reporting workspace</h2>
                    <p>Inventory and occupancy are current snapshots. The selected period applies to recorded activity.</p>
                </div>
            </div>
            <form id="market-report-form" class="market-report-form" method="GET" action="{{ route('admin.reports.index') }}">
                <input type="hidden" name="category" value="markets-stalls">
                <div class="market-report-primary">
                    <label>
                        <span>Date range</span>
                        <select id="market-report-period" name="period">
                            @foreach ($periodLabels as $value => $label)
                                <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label id="market-report-anchor" @if ($period === 'custom') hidden @endif>
                        <span>Reference date</span>
                        <input type="date" name="date" value="{{ $date }}" @disabled($period === 'custom')>
                    </label>
                    <div class="market-report-custom" id="market-report-custom" @if ($period !== 'custom') hidden @endif>
                        <label>
                            <span>Start date</span>
                            <input type="date" name="date_from" value="{{ $period === 'custom' ? $dateFrom : '' }}" @disabled($period !== 'custom')>
                            @error('date_from') <small class="market-report-errors">{{ $message }}</small> @enderror
                        </label>
                        <label>
                            <span>End date</span>
                            <input type="date" name="date_to" value="{{ $period === 'custom' ? $dateTo : '' }}" @disabled($period !== 'custom')>
                            @error('date_to') <small class="market-report-errors">{{ $message }}</small> @enderror
                        </label>
                    </div>
                    <label>
                        <span>Search stalls or vendors</span>
                        <input type="search" name="search" maxlength="100" value="{{ $filters['search'] ?? '' }}" placeholder="Stall code or vendor">
                    </label>
                </div>

                <details class="market-report-more" @if ($hasSecondaryFilters) open @endif>
                    <summary>More filters @if ($hasSecondaryFilters)<span class="market-report-chip">Active</span>@endif</summary>
                    <div class="market-report-secondary">
                        <label>
                            <span>Market section</span>
                            <select name="section">
                                <option value="">All sections</option>
                                @foreach ($summary['sections'] as $section)
                                    <option value="{{ $section }}" @selected(($filters['section'] ?? '') === $section)>{{ $section }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Market block</span>
                            <select name="block">
                                <option value="">All blocks</option>
                                @foreach ($summary['blocks'] as $block)
                                    <option value="{{ $block }}" @selected((string) ($filters['block'] ?? '') === $block)>Block {{ $block }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Stall status</span>
                            <select name="stall_status">
                                <option value="">All statuses</option>
                                @foreach (array_merge(\App\Models\Stall::STATUSES, ['Archived']) as $status)
                                    <option value="{{ $status }}" @selected(($filters['stall_status'] ?? '') === $status)>{{ $status }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Occupancy</span>
                            <select name="occupancy_status">
                                <option value="">All occupancy states</option>
                                @foreach ($occupancyLabels as $value => $label)
                                    <option value="{{ $value }}" @selected(($filters['occupancy_status'] ?? '') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Responsible Market Staff</span>
                            <select name="staff_id">
                                <option value="">All assigned staff</option>
                                @foreach ($summary['staff'] as $staff)
                                    <option value="{{ $staff->staff_id }}" @selected((string) ($filters['staff_id'] ?? '') === (string) $staff->staff_id)>{{ $staff->full_name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Sort by</span>
                            <select name="sort">
                                <option value="stall_number" @selected(($filters['sort'] ?? 'stall_number') === 'stall_number')>Stall code</option>
                                <option value="section" @selected(($filters['sort'] ?? '') === 'section')>Section</option>
                                <option value="stall_status" @selected(($filters['sort'] ?? '') === 'stall_status')>Stall status</option>
                                <option value="occupancy_status" @selected(($filters['sort'] ?? '') === 'occupancy_status')>Occupancy status</option>
                                <option value="map_id" @selected(($filters['sort'] ?? '') === 'map_id')>Map ID</option>
                            </select>
                        </label>
                        <label>
                            <span>Sort order</span>
                            <select name="direction">
                                <option value="asc" @selected(($filters['direction'] ?? 'asc') === 'asc')>Ascending</option>
                                <option value="desc" @selected(($filters['direction'] ?? '') === 'desc')>Descending</option>
                            </select>
                        </label>
                    </div>
                </details>

                <div class="market-report-actions">
                    <button class="btn btn-primary btn-sm" type="submit">Apply filters</button>
                    @if ($hasFilters)
                        <a class="btn btn-soft btn-sm" href="{{ route('admin.reports.index', ['category' => 'markets-stalls']) }}">Clear filters</a>
                    @endif
                </div>
            </form>
        </section>

        <section class="market-report-period" aria-live="polite">
            <strong>{{ $periodLabels[$period] }}: {{ $rangeLabel }}</strong>
            <span>Dates interpreted in {{ $timezone }}. Generated {{ now($timezone)->format('M j, Y g:i A') }}.</span>
        </section>
        <div class="market-report-chips" aria-label="Active report filters">
            <span class="market-report-chip">{{ $periodLabels[$period] }} · {{ $rangeLabel }}</span>
            @if (filled($filters['search'] ?? null))<span class="market-report-chip">Search: {{ $filters['search'] }}</span>@endif
            @if (filled($filters['section'] ?? null))<span class="market-report-chip">Section: {{ $filters['section'] }}</span>@endif
            @if (filled($filters['block'] ?? null))<span class="market-report-chip">Block: {{ $filters['block'] }}</span>@endif
            @if (filled($filters['stall_status'] ?? null))<span class="market-report-chip">Status: {{ $filters['stall_status'] }}</span>@endif
            @if (filled($filters['occupancy_status'] ?? null))<span class="market-report-chip">Occupancy: {{ $occupancyLabels[$filters['occupancy_status']] }}</span>@endif
            @if (filled($filters['staff_id'] ?? null))<span class="market-report-chip">Staff: {{ $staffNames[(string) $filters['staff_id']] ?? 'Selected staff' }}</span>@endif
            @if (($filters['sort'] ?? 'stall_number') !== 'stall_number' || ($filters['direction'] ?? 'asc') !== 'asc')
                <span class="market-report-chip">Sort: {{ \Illuminate\Support\Str::headline($filters['sort']) }} ({{ $filters['direction'] }})</span>
            @endif
        </div>

        <section class="market-report-summary" aria-label="Current stall inventory summary">
            <article class="market-report-stat">
                <span>Total stalls</span>
                <strong>{{ number_format($summary['metrics']['total_stalls']) }}</strong>
                <small>All stall records, including archived stalls.</small>
            </article>
            <article class="market-report-stat">
                <span>Active inventory</span>
                <strong>{{ number_format($summary['metrics']['active_stalls']) }}</strong>
                <small>Non-archived stalls; denominator for active occupancy.</small>
            </article>
            <article class="market-report-stat">
                <span>Archived stalls</span>
                <strong>{{ number_format($summary['metrics']['archived_stalls']) }}</strong>
                <small>Excluded from active occupancy and availability.</small>
            </article>
            <article class="market-report-stat">
                <span>Occupied</span>
                <strong>{{ number_format($summary['metrics']['occupied_stalls']) }}</strong>
                <small>Active stalls with a confirmed reservation covering today.</small>
            </article>
            <article class="market-report-stat">
                <span>Available</span>
                <strong>{{ number_format($summary['metrics']['available_stalls']) }}</strong>
                <small>Active stalls marked Available without a current confirmed reservation.</small>
            </article>
            <article class="market-report-stat">
                <span>Occupancy rate</span>
                <strong>{{ number_format($summary['metrics']['occupancy_rate'], 1) }}%</strong>
                <small>Occupied active stalls ÷ {{ number_format($summary['metrics']['active_stalls']) }} active stalls.</small>
            </article>
            <article class="market-report-stat">
                <span>Other active states</span>
                <strong>{{ number_format($summary['metrics']['other_active_stalls']) }}</strong>
                <small>Reserved, maintenance, stale occupied status, or unrecorded; not confirmed currently occupied.</small>
            </article>
        </section>

        <section class="market-report-note">
            Occupancy is a current snapshot based on active stalls linked to a <strong>Confirmed</strong> reservation whose stall or parent reservation dates cover today. Pending requests are not occupied. “Available” follows the saved stall status after excluding currently confirmed reservations; status synchronization is not run by this report. Section and block totals exclude archived stalls. Period activity uses stored audit timestamps and does not reconstruct historical inventory.
            Stall records require a stall-level staff assignment in the current schema, so no unassigned-stall metric is shown.
        </section>

        <section class="market-report-section-grid" aria-label="Occupancy analysis">
            @foreach ([
                'by_section' => 'Occupancy by market section',
                'by_block' => 'Occupancy by market block',
            ] as $key => $title)
                <section class="panel" aria-labelledby="market-{{ $key }}-heading">
                    <div class="market-report-heading">
                        <div>
                            <h2 id="market-{{ $key }}-heading">{{ $title }}</h2>
                            <p>Occupied stalls and occupancy rate within each active group.</p>
                        </div>
                    </div>
                    <div class="market-report-group-list">
                        @forelse ($summary[$key] as $group)
                            @php
                                $occupiedWidth = $group['total'] > 0
                                    ? ($group['occupied'] / $group['total']) * 100
                                    : 0;
                                $availableWidth = $group['total'] > 0
                                    ? ($group['available'] / $group['total']) * 100
                                    : 0;
                            @endphp
                            <div class="market-report-group">
                                <div class="market-report-group-label">
                                    <span>{{ $group['label'] }}</span>
                                    <span>{{ $group['occupied'] }} occupied · {{ $group['available'] }} available · {{ $group['other'] }} other / {{ $group['total'] }} · {{ number_format($group['occupancy_rate'], 1) }}% occupied</span>
                                </div>
                                <div class="market-report-bar" role="img" aria-label="{{ $group['label'] }}: {{ $group['occupied'] }} occupied, {{ $group['available'] }} available, {{ $group['other'] }} other active states">
                                    <span class="market-report-bar-occupied" style="width: {{ $occupiedWidth }}%"></span>
                                    <span class="market-report-bar-available" style="width: {{ $availableWidth }}%"></span>
                                </div>
                            </div>
                        @empty
                            <p class="market-report-note">No active stalls are recorded in this grouping.</p>
                        @endforelse
                    </div>
                </section>
            @endforeach
        </section>

        <section class="panel" aria-labelledby="market-report-activity-heading">
            <div class="market-report-heading">
                <div>
                    <h2 id="market-report-activity-heading">Recorded activity</h2>
                    <p>{{ $rangeLabel }} · audit timestamps interpreted in {{ $timezone }}.</p>
                </div>
            </div>
            <div class="market-report-summary">
                <article class="market-report-stat"><span>Stalls newly archived</span><strong>{{ number_format($activity['archived']) }}</strong><small>Distinct stall IDs with archive audit entries in the period.</small></article>
                <article class="market-report-stat"><span>Stalls restored</span><strong>{{ number_format($activity['restored']) }}</strong><small>Distinct stall IDs with restore audit entries in the period.</small></article>
                <article class="market-report-stat"><span>Unique newly reserved stalls</span><strong>Unavailable</strong><small>{{ number_format($activity['confirmed_status_updates']) }} Confirmed-status events were logged; unique stalls cannot be reconstructed.</small></article>
                <article class="market-report-stat"><span>Unique released / cancelled stalls</span><strong>Unavailable</strong><small>{{ number_format($activity['cancelled_status_updates']) }} Cancelled and {{ number_format($activity['completed_status_updates']) }} Completed status events were logged; prior status and unique stall set are not recorded.</small></article>
            </div>
            <p class="market-report-secondary-text">Audit logging is best effort. Archive and restore counts are based on distinct affected stall IDs in audit entries, not a reconstruction of past inventory. Reservation audit entries store the new status but not the previous status, so they cannot prove unique newly reserved or released stalls. This report does not infer a past stall status from today's status.</p>
        </section>

        <section class="panel" aria-labelledby="market-report-directory-heading">
            <div class="market-report-heading">
                <div>
                    <h2 id="market-report-directory-heading">Stall directory</h2>
                    <p>Current stall status, current/upcoming reservation assignments, and linked vendor names. Contact details and documents are excluded.</p>
                </div>
                <span class="market-report-result-count">{{ number_format($stalls->total()) }} results</span>
            </div>
            <div class="market-report-table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col">Stall</th>
                            <th scope="col">Section / block</th>
                            <th scope="col">Stall status</th>
                            <th scope="col">Occupancy</th>
                            <th scope="col">Assigned vendor</th>
                            <th scope="col">Responsible Market Staff</th>
                            <th scope="col">Current reservation / contract</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($stalls as $stall)
                            <tr>
                                <td><span class="market-report-primary">{{ $stall['stall_number'] }}</span><span class="market-report-secondary-text">{{ $stall['map_id'] }}</span></td>
                                <td>{{ $stall['section'] }}<span class="market-report-secondary-text">{{ $stall['block'] }}</span></td>
                                <td>{{ $stall['stall_status'] }}</td>
                                <td>{{ $stall['occupancy_status'] }}</td>
                                <td>
                                    @forelse ($stall['vendors'] as $vendor)
                                        {{ $vendor }}@if (! $loop->last)<br>@endif
                                    @empty
                                        —
                                    @endforelse
                                </td>
                                <td>
                                    @forelse ($stall['responsible_staff'] as $staff)
                                        {{ $staff }}@if (! $loop->last)<br>@endif
                                    @empty
                                        —
                                    @endforelse
                                </td>
                                <td>
                                    @forelse ($stall['reservation_statuses'] as $status)
                                        {{ $status }}@if (! $loop->last)<br>@endif
                                    @empty
                                        —
                                    @endforelse
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td class="market-report-empty" colspan="7">No stalls match these filters. Try clearing one or more filters.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="market-report-pagination">
                {{ $stalls->links('vendor.pagination.stallspace', ['recordLabel' => 'stalls', 'ariaLabel' => 'Market stall report pages']) }}
            </div>
        </section>
    </main>

    <script>
        (() => {
            const period = document.getElementById('market-report-period');
            const anchor = document.getElementById('market-report-anchor');
            const custom = document.getElementById('market-report-custom');

            if (!period || !anchor || !custom) return;

            const updateDateFields = () => {
                const isCustom = period.value === 'custom';
                anchor.hidden = isCustom;
                anchor.querySelector('input').disabled = isCustom;
                custom.hidden = !isCustom;
                custom.querySelectorAll('input').forEach((input) => {
                    input.disabled = !isCustom;
                    input.required = isCustom;
                });
            };

            period.addEventListener('change', updateDateFields);
            updateDateFields();
        })();
    </script>
@endsection
