@extends('layouts.admin')
@section('title', 'Vendors & Documents Report')
@section('section', 'Reports')
@section('heading', 'Vendors & Documents')
@section('subheading', 'Registration records, current account and document snapshots, and recorded verification activity.')

@section('actions')
    <a class="btn btn-outline btn-sm vendor-report-print-action" href="{{ $exportUrl }}">Export CSV</a>
    <button class="btn btn-outline btn-sm vendor-report-print-action" type="button" onclick="window.print()">Print report</button>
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
        $documentStatusLabels = [
            'Pending' => 'Pending',
            'Verified' => 'Verified',
            'Rejected' => 'Rejected',
            'none' => 'No documents submitted',
        ];
    @endphp

    <style>
        .vendor-report { display: grid; gap: 18px; }
        .vendor-report .panel { margin: 0; padding: 20px; }
        .vendor-report-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 14px; }
        .vendor-report-heading h2 { margin: 0; color: var(--forest); font-size: 16px; font-weight: 900; }
        .vendor-report-heading p { margin: 4px 0 0; color: var(--muted); font-size: 11px; line-height: 1.5; }
        .vendor-report-form { display: grid; gap: 13px; }
        .vendor-report-primary, .vendor-report-secondary, .vendor-report-custom { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); align-items: end; gap: 11px; }
        .vendor-report-custom { grid-column: span 2; }
        .vendor-report-form label { min-width: 0; margin: 0; }
        .vendor-report-form label > span { display: block; margin-bottom: 5px; color: var(--muted); font-size: 10px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
        .vendor-report-form input, .vendor-report-form select { width: 100%; min-height: 40px; }
        .vendor-report-more { border-top: 1px solid var(--line); padding-top: 11px; }
        .vendor-report-more summary { width: fit-content; color: var(--forest); cursor: pointer; font-size: 12px; font-weight: 800; }
        .vendor-report-more summary:focus-visible { outline: 3px solid var(--forest); outline-offset: 3px; border-radius: 4px; }
        .vendor-report-secondary { margin-top: 13px; }
        .vendor-report-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .vendor-report-error { display: block; margin-top: 4px; color: var(--danger, #a13d35); font-size: 11px; }
        .vendor-report-period { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px 16px; padding: 13px 15px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--paper); }
        .vendor-report-period strong { color: var(--forest); font-size: 12px; }
        .vendor-report-period span { color: var(--muted); font-size: 10px; }
        .vendor-report-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 9px; }
        .vendor-report-chip { padding: 4px 8px; border: 1px solid var(--line); border-radius: 999px; background: #fbfaf3; color: var(--forest); font-size: 10px; font-weight: 700; }
        .vendor-report-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 11px; }
        .vendor-report-stat { min-width: 0; padding: 14px; border: 1px solid var(--line); border-radius: var(--radius); background: var(--paper); }
        .vendor-report-stat span { display: block; color: var(--muted); font-size: 10px; font-weight: 800; }
        .vendor-report-stat strong { display: block; margin: 7px 0 4px; color: var(--forest); font-size: 23px; line-height: 1.15; overflow-wrap: anywhere; }
        .vendor-report-stat small { display: block; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .vendor-report-note { padding: 12px 14px; border-left: 3px solid var(--forest-2); border-radius: 7px; background: #f4f6f1; color: var(--muted); font-size: 10px; line-height: 1.55; }
        .vendor-report-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .vendor-report-grid .panel { min-width: 0; }
        .vendor-report-table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; }
        .vendor-report table.table { min-width: 760px; margin: 0; }
        .vendor-report table.vendor-directory { min-width: 1160px; }
        .vendor-report .table th { padding: 10px 11px; background: #f4f2e7; color: #64746a; font-size: 10px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        .vendor-report .table td { padding: 10px 11px; font-size: 11px; vertical-align: top; }
        .vendor-report-primary-text { color: var(--forest); font-weight: 800; }
        .vendor-report-secondary-text { display: block; margin-top: 3px; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .vendor-report-empty { padding: 22px !important; color: var(--muted); text-align: center; }
        .vendor-report-result-count { color: var(--muted); font-size: 11px; font-weight: 700; }
        .vendor-report-pagination { margin-top: 12px; }
        .vendor-report-progress { min-width: 145px; }
        .vendor-report-progress-track { height: 7px; margin-top: 5px; overflow: hidden; border-radius: 999px; background: #e7e9e3; }
        .vendor-report-progress-fill { height: 100%; border-radius: inherit; background: var(--forest-2); }
        .vendor-report-badge { display: inline-flex; padding: 3px 7px; border-radius: 999px; background: #eef0ec; color: var(--forest); font-size: 9px; font-weight: 800; white-space: nowrap; }
        .vendor-report-badge.pending { background: #fff3d8; color: #745a22; }
        .vendor-report-badge.verified, .vendor-report-badge.active { background: #e4f2e6; color: #315d3a; }
        .vendor-report-badge.rejected, .vendor-report-badge.inactive { background: #f9e7e5; color: #8a3833; }
        .vendor-report-caption { margin: 9px 0 0; color: var(--muted); font-size: 10px; line-height: 1.5; }
        @media (max-width: 1000px) { .vendor-report-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 850px) {
            .vendor-report-primary, .vendor-report-secondary, .vendor-report-custom { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .vendor-report-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) {
            .vendor-report .panel { padding: 15px; }
            .vendor-report-custom { grid-column: auto; }
        }
        @media print {
            .sidebar, .topbar, .page-head > div:last-child, .vendor-report-categories-panel,
            .vendor-report-filter-panel, .vendor-report-actions, .vendor-report-pagination { display: none !important; }
            .vendor-report { gap: 9px; }
            .vendor-report .panel, .vendor-report-stat { break-inside: avoid; box-shadow: none; }
            .vendor-report-table-wrap { overflow: visible; }
            .vendor-report table.table { min-width: 0; font-size: 8px; }
        }
    </style>

    <main class="vendor-report">
        <section class="panel vendor-report-categories-panel" aria-labelledby="vendor-report-categories-heading">
            <div class="vendor-report-heading">
                <div>
                    <h2 id="vendor-report-categories-heading">Report categories</h2>
                    <p>Open a focused workspace using the same reporting patterns across categories.</p>
                </div>
            </div>
            @include('admin.reports.partials.category-navigation', ['currentCategory' => 'vendors-documents'])
        </section>

        <section class="panel vendor-report-filter-panel" aria-labelledby="vendor-report-filter-heading">
            <div class="vendor-report-heading">
                <div>
                    <h2 id="vendor-report-filter-heading">Reporting workspace</h2>
                    <p>Trends use submissions in the selected date range. Vendor, request, and document statuses are current snapshots; the directory includes vendors created during that period.</p>
                </div>
            </div>
            <form id="vendor-report-form" class="vendor-report-form" method="GET" action="{{ route('admin.reports.index') }}">
                <input type="hidden" name="category" value="vendors-documents">
                <div class="vendor-report-primary">
                    <label>
                        <span>Date range</span>
                        <select id="vendor-report-period" name="period">
                            @foreach ($periodLabels as $value => $label)
                                <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label id="vendor-report-anchor" @if ($period === 'custom') hidden @endif>
                        <span>Reference date</span>
                        <input type="date" name="date" value="{{ $date }}" @disabled($period === 'custom')>
                    </label>
                    <div class="vendor-report-custom" id="vendor-report-custom" @if ($period !== 'custom') hidden @endif>
                        <label>
                            <span>Start date</span>
                            <input type="date" name="date_from" value="{{ $period === 'custom' ? $dateFrom : '' }}" @disabled($period !== 'custom')>
                            @error('date_from') <small class="vendor-report-error">{{ $message }}</small> @enderror
                        </label>
                        <label>
                            <span>End date</span>
                            <input type="date" name="date_to" value="{{ $period === 'custom' ? $dateTo : '' }}" @disabled($period !== 'custom')>
                            @error('date_to') <small class="vendor-report-error">{{ $message }}</small> @enderror
                        </label>
                    </div>
                    <label>
                        <span>Search vendors</span>
                        <input type="search" name="search" maxlength="100" value="{{ $filters['search'] ?? '' }}" placeholder="Vendor or business name">
                    </label>
                </div>

                <details class="vendor-report-more" @if ($hasSecondaryFilters) open @endif>
                    <summary>More filters @if ($hasSecondaryFilters)<span class="vendor-report-chip">Active</span>@endif</summary>
                    <div class="vendor-report-secondary">
                        <label>
                            <span>Current account status</span>
                            <select name="vendor_status">
                                <option value="">All account statuses</option>
                                @foreach (\App\Models\Vendor::STATUSES as $status)
                                    <option value="{{ $status }}" @selected(($filters['vendor_status'] ?? '') === $status)>{{ $status }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Has document in status</span>
                            <select name="document_status">
                                <option value="">All document states</option>
                                @foreach ($documentStatusLabels as $value => $label)
                                    <option value="{{ $value }}" @selected(($filters['document_status'] ?? '') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Assigned Market Staff</span>
                            <select name="staff_id">
                                <option value="">All staff assignments</option>
                                @foreach ($staffOptions as $staff)
                                    <option value="{{ $staff->staff_id }}" @selected((string) ($filters['staff_id'] ?? '') === (string) $staff->staff_id)>{{ $staff->full_name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            <span>Sort by</span>
                            <select name="sort">
                                <option value="registered_at" @selected(($filters['sort'] ?? 'registered_at') === 'registered_at')>Registration date</option>
                                <option value="vendor_name" @selected(($filters['sort'] ?? '') === 'vendor_name')>Vendor name</option>
                                <option value="business_name" @selected(($filters['sort'] ?? '') === 'business_name')>Business name</option>
                                <option value="vendor_status" @selected(($filters['sort'] ?? '') === 'vendor_status')>Account status</option>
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

                <div class="vendor-report-actions">
                    <button class="btn btn-primary btn-sm" type="submit">Apply filters</button>
                    @if ($hasFilters)
                        <a class="btn btn-soft btn-sm" href="{{ route('admin.reports.index', ['category' => 'vendors-documents']) }}">Clear filters</a>
                    @endif
                </div>
            </form>
        </section>

        <section class="vendor-report-period" aria-live="polite">
            <strong>{{ $periodLabels[$period] }}: {{ $rangeLabel }}</strong>
            <span>Dates interpreted in {{ $timezone }}. Generated {{ now($timezone)->format('M j, Y g:i A') }}.</span>
        </section>
        <div class="vendor-report-chips" aria-label="Active report filters">
            <span class="vendor-report-chip">{{ $periodLabels[$period] }} · {{ $rangeLabel }}</span>
            @if (filled($filters['search'] ?? null))<span class="vendor-report-chip">Search: {{ $filters['search'] }}</span>@endif
            @if (filled($filters['vendor_status'] ?? null))<span class="vendor-report-chip">Account status: {{ $filters['vendor_status'] }}</span>@endif
            @if (filled($filters['document_status'] ?? null))<span class="vendor-report-chip">Document: {{ $documentStatusLabels[$filters['document_status']] }}</span>@endif
            @if (filled($filters['staff_id'] ?? null))<span class="vendor-report-chip">Staff: {{ $staffNames[(string) $filters['staff_id']] ?? 'Selected staff' }}</span>@endif
            @if (($filters['sort'] ?? 'registered_at') !== 'registered_at' || ($filters['direction'] ?? 'desc') !== 'desc')
                <span class="vendor-report-chip">Sort: {{ \Illuminate\Support\Str::headline($filters['sort']) }} ({{ $filters['direction'] }})</span>
            @endif
        </div>

        <section class="vendor-report-summary" aria-label="Vendor registration summary">
            <article class="vendor-report-stat">
                <span>Total registered vendors</span>
                <strong>{{ number_format($summary['metrics']['total_vendors']) }}</strong>
                <small>Distinct vendor records currently stored.</small>
            </article>
            <article class="vendor-report-stat">
                <span>Vendor records created in period</span>
                <strong>{{ number_format($summary['metrics']['new_vendors']) }}</strong>
                <small>Based on vendor.created_at, not application submission time.</small>
            </article>
            <article class="vendor-report-stat">
                <span>Active vendors</span>
                <strong>{{ number_format($summary['metrics']['active_vendors']) }}</strong>
                <small>Current account status snapshot.</small>
            </article>
            <article class="vendor-report-stat">
                <span>Pending vendors</span>
                <strong>{{ number_format($summary['metrics']['pending_vendors']) }}</strong>
                <small>Current account status snapshot.</small>
            </article>
            <article class="vendor-report-stat">
                <span>Inactive vendors</span>
                <strong>{{ number_format($summary['metrics']['inactive_vendors']) }}</strong>
                <small>Current account status snapshot.</small>
            </article>
            <article class="vendor-report-stat">
                <span>Rejected vendors</span>
                <strong>Not supported</strong>
                <small>Vendor account statuses are Pending, Active, and Inactive. Registration requests may be rejected before vendor creation.</small>
            </article>
        </section>

        <section class="vendor-report-note">
            Vendor status, activation, registration-request status, and document verification are separate snapshots. Vendor records are created through Admin-assisted registration, approved self-registration requests, or approved Market Staff registration requests. Request submissions and created vendor records are therefore reported as separate stages and are not added together as a single registration total.
        </section>

        <section class="vendor-report-grid" aria-label="Vendor status analysis">
            <section class="panel" aria-labelledby="vendor-status-heading">
                <div class="vendor-report-heading">
                    <div><h2 id="vendor-status-heading">Current account status</h2><p>Each vendor record appears once; percentages use all current vendor records.</p></div>
                </div>
                <div class="vendor-report-table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Account status</th><th scope="col">Vendors</th><th scope="col">Share</th></tr></thead>
                        <tbody>
                            @forelse ($summary['vendor_statuses'] as $row)
                                <tr><td>{{ $row['label'] }}</td><td>{{ number_format($row['total']) }}</td><td>{{ number_format($row['percentage'], 1) }}%</td></tr>
                            @empty
                                <tr><td class="vendor-report-empty" colspan="3">No vendor records are available.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel" aria-labelledby="vendor-activation-heading">
                <div class="vendor-report-heading">
                    <div><h2 id="vendor-activation-heading">Account activation</h2><p>Email verification is separate from the vendor's Pending/Active/Inactive status.</p></div>
                </div>
                <div class="vendor-report-table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Activation state</th><th scope="col">Vendors</th><th scope="col">Share</th></tr></thead>
                        <tbody>
                            @forelse ($summary['activation_statuses'] as $row)
                                <tr><td>{{ $row['label'] }}</td><td>{{ number_format($row['total']) }}</td><td>{{ number_format($row['percentage'], 1) }}%</td></tr>
                            @empty
                                <tr><td class="vendor-report-empty" colspan="3">No vendor records are available.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="vendor-report-caption">Business type is a classification in the current schema; there is no separate business-status field.</p>
            </section>
        </section>

        <section class="panel" aria-labelledby="registration-requests-heading">
            <div class="vendor-report-heading">
                <div><h2 id="registration-requests-heading">Registration application status</h2><p>Current request-state snapshots, separate from registered vendor accounts.</p></div>
            </div>
            <div class="vendor-report-grid">
                @foreach ([
                    'self_registration' => 'Vendor self-registration requests',
                    'staff_submitted_registration' => 'Market Staff-submitted registration requests',
                ] as $key => $title)
                    <div class="vendor-report-table-wrap">
                        <table class="table">
                            <caption class="vendor-report-caption" style="padding: 9px 11px; text-align: left; caption-side: top">{{ $title }}</caption>
                            <thead><tr><th scope="col">Request status</th><th scope="col">Requests</th><th scope="col">Share</th></tr></thead>
                            <tbody>
                                @forelse ($summary['registration_requests'][$key] as $row)
                                    <tr><td>{{ $row['label'] }}</td><td>{{ number_format($row['total']) }}</td><td>{{ number_format($row['percentage'], 1) }}%</td></tr>
                                @empty
                                    <tr><td class="vendor-report-empty" colspan="3">No requests are recorded.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="panel" aria-labelledby="vendor-registration-trends-heading">
            <div class="vendor-report-heading">
                <div>
                    <h2 id="vendor-registration-trends-heading">Registration and document submission trends</h2>
                    <p>Vendor-record creation, application submission, and document submission dates remain separate series.</p>
                </div>
            </div>
            <div class="vendor-report-table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col">{{ $summary['trends']['unit'] === 'month' ? 'Month' : 'Date' }}</th>
                            <th scope="col">Vendor records created</th>
                            <th scope="col">Self-registration requests</th>
                            <th scope="col">Staff-submitted registration requests</th>
                            <th scope="col">Document submissions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($summary['trends']['rows'] as $row)
                            <tr>
                                <td>{{ $row['period'] }}</td>
                                <td>{{ number_format($row['vendor_records_created']) }}</td>
                                <td>{{ number_format($row['self_registration_requests']) }}</td>
                                <td>{{ number_format($row['staff_registration_requests']) }}</td>
                                <td>{{ number_format($row['document_submissions']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="vendor-report-caption">Document submission_date is stored as a date, not a submission timestamp. Admin-assisted document dates may be entered separately from the upload time.</p>
        </section>

        <section class="vendor-report-summary" aria-label="Document submission summary">
            <article class="vendor-report-stat"><span>Total document submissions</span><strong>{{ number_format($summary['metrics']['documents_total']) }}</strong><small>Document records, including resubmissions; not distinct vendors.</small></article>
            <article class="vendor-report-stat"><span>Pending verification</span><strong>{{ number_format($summary['metrics']['documents_pending']) }}</strong><small>Current document rows with Pending verification status.</small></article>
            <article class="vendor-report-stat"><span>Verified / approved</span><strong>{{ number_format($summary['metrics']['documents_verified']) }}</strong><small>Current document rows with Verified status.</small></article>
            <article class="vendor-report-stat"><span>Rejected</span><strong>{{ number_format($summary['metrics']['documents_rejected']) }}</strong><small>Current document rows with Rejected status.</small></article>
            <article class="vendor-report-stat"><span>Current unreviewed backlog</span><strong>{{ number_format($summary['metrics']['pending_document_backlog']) }}</strong><small>Current Pending document rows; not limited to the selected review period.</small></article>
            <article class="vendor-report-stat"><span>Vendors missing required documents</span><strong>{{ number_format($summary['metrics']['vendors_missing_required_documents']) }}</strong><small>Uses the latest required document per type and the application's valid-file check.</small></article>
        </section>

        <section class="vendor-report-note">
            Required document types are {{ implode(', ', config('vendor_documents.required', [])) }}. Missing-document status follows Vendor::missingRequiredDocuments(): a latest submission must be Verified and its stored file must exist. File contents, names, storage paths, and verification remarks are not included in this report.
        </section>

        <section class="vendor-report-grid" aria-label="Document verification analysis">
            <section class="panel" aria-labelledby="document-status-heading">
                <div class="vendor-report-heading">
                    <div><h2 id="document-status-heading">Current document verification status</h2><p>Counts use all document submission rows; repeated uploads remain separate records.</p></div>
                </div>
                <div class="vendor-report-table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Verification status</th><th scope="col">Documents</th><th scope="col">Share</th></tr></thead>
                        <tbody>
                            @forelse ($summary['document_statuses'] as $row)
                                <tr><td>{{ $row['label'] }}</td><td>{{ number_format($row['total']) }}</td><td>{{ number_format($row['percentage'], 1) }}%</td></tr>
                            @empty
                                <tr><td class="vendor-report-empty" colspan="3">No document submissions are recorded.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="vendor-report-caption">Document completeness (Complete/Incomplete) tracks submitted quantity and is distinct from verification status.</p>
            </section>

            <section class="panel" aria-labelledby="document-type-heading">
                <div class="vendor-report-heading">
                    <div><h2 id="document-type-heading">Verification by document type</h2><p>Current status breakdown for real configured and submitted document types.</p></div>
                </div>
                <div class="vendor-report-table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Document type</th><th scope="col">Verification status</th><th scope="col">Submissions</th><th scope="col">Share by type</th></tr></thead>
                        <tbody>
                            @forelse ($summary['document_types'] as $type)
                                @forelse ($summary['documents_by_type'][$type] ?? [] as $row)
                                    <tr><td>{{ $loop->first ? $type : '' }}</td><td>{{ $row['label'] }}</td><td>{{ number_format($row['total']) }}</td><td>{{ number_format($row['percentage'], 1) }}%</td></tr>
                                @empty
                                    <tr><td>{{ $type }}</td><td colspan="3">No submissions</td></tr>
                                @endforelse
                            @empty
                                <tr><td class="vendor-report-empty" colspan="4">No required or submitted document types are configured.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </section>

        <section class="panel" aria-labelledby="verification-performance-heading">
            <div class="vendor-report-heading">
                <div><h2 id="verification-performance-heading">Document verification performance</h2><p>Audit events in the reporting period; current Pending backlog is shown separately above.</p></div>
            </div>
            <div class="vendor-report-summary">
                <article class="vendor-report-stat"><span>Documents with review activity</span><strong>{{ number_format($summary['metrics']['documents_reviewed']) }}</strong><small>Distinct document IDs with verification decisions recorded in-period.</small></article>
                <article class="vendor-report-stat"><span>Approved decision events</span><strong>{{ number_format($summary['metrics']['approved_review_events']) }}</strong><small>Recorded updates to Verified during the period.</small></article>
                <article class="vendor-report-stat"><span>Rejected decision events</span><strong>{{ number_format($summary['metrics']['rejected_review_events']) }}</strong><small>Recorded updates to Rejected during the period.</small></article>
                <article class="vendor-report-stat"><span>Average review time</span><strong>Unavailable</strong><small>Submission date has day-level precision; rejected decisions clear verified_at, and document rows have no reviewer field.</small></article>
            </div>
            <p class="vendor-report-caption">Audit logging is best effort. A repeated verification update may create another decision event; event totals are not distinct-document totals.</p>
        </section>

        <section class="vendor-report-grid" aria-label="Reviewer and document-type activity">
            <section class="panel" aria-labelledby="reviewer-activity-heading">
                <div class="vendor-report-heading">
                    <div><h2 id="reviewer-activity-heading">Reviewer activity</h2><p>Reviewer attribution is read from the actor snapshot in document-verification audit logs.</p></div>
                </div>
                <div class="vendor-report-table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Reviewer</th><th scope="col">Role</th><th scope="col">Decision events</th><th scope="col">Verified</th><th scope="col">Rejected</th></tr></thead>
                        <tbody>
                            @forelse ($summary['reviewers'] as $reviewer)
                                <tr><td>{{ $reviewer['name'] }}</td><td>{{ \Illuminate\Support\Str::headline($reviewer['type']) }}</td><td>{{ number_format($reviewer['events']) }}</td><td>{{ number_format($reviewer['approved']) }}</td><td>{{ number_format($reviewer['rejected']) }}</td></tr>
                            @empty
                                <tr><td class="vendor-report-empty" colspan="5">No document review activity is recorded for this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel" aria-labelledby="review-outcomes-type-heading">
                <div class="vendor-report-heading">
                    <div><h2 id="review-outcomes-type-heading">Review outcomes by document type</h2><p>Decision events joined to document type using the affected document ID.</p></div>
                </div>
                <div class="vendor-report-table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Document type</th><th scope="col">Verified events</th><th scope="col">Rejected events</th></tr></thead>
                        <tbody>
                            @forelse ($summary['document_types'] as $type)
                                <tr>
                                    <td>{{ $type }}</td>
                                    <td>{{ number_format($summary['review_outcomes_by_type'][$type]['approved'] ?? 0) }}</td>
                                    <td>{{ number_format($summary['review_outcomes_by_type'][$type]['rejected'] ?? 0) }}</td>
                                </tr>
                            @empty
                                <tr><td class="vendor-report-empty" colspan="3">No document types are available.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="vendor-report-caption">Outcomes by type exclude audit entries whose affected document record no longer exists.</p>
            </section>
        </section>

        <section class="panel" aria-labelledby="vendor-directory-heading">
            <div class="vendor-report-heading">
                <div><h2 id="vendor-directory-heading">Vendor directory</h2><p>Vendor records created during the selected period. Contact details and document contents are excluded.</p></div>
                <span class="vendor-report-result-count">{{ number_format($vendors->total()) }} results</span>
            </div>
            <div class="vendor-report-table-wrap">
                <table class="table vendor-directory">
                    <thead>
                        <tr>
                            <th scope="col">Vendor</th>
                            <th scope="col">Business</th>
                            <th scope="col">Registered</th>
                            <th scope="col">Account status</th>
                            <th scope="col">Activation</th>
                            <th scope="col">Required documents</th>
                            <th scope="col">Assigned Market Staff</th>
                            <th scope="col">Current / pending reservation</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($vendors as $vendor)
                            @php
                                $requiredCount = $summary['required_document_count'];
                                $verifiedCount = $requiredCount > 0
                                    ? (int) explode(' ', $vendor['document_progress'])[0]
                                    : 0;
                                $progressWidth = $requiredCount > 0
                                    ? min(100, $verifiedCount / $requiredCount * 100)
                                    : 0;
                            @endphp
                            <tr>
                                <td><span class="vendor-report-primary-text">{{ $vendor['code'] }}</span><span class="vendor-report-secondary-text">{{ $vendor['name'] }}</span></td>
                                <td>{{ $vendor['business_name'] }}<span class="vendor-report-secondary-text">{{ $vendor['business_type'] }}</span></td>
                                <td>{{ $vendor['registered_at'] ?: 'Not recorded' }}</td>
                                <td><span class="vendor-report-badge {{ strtolower($vendor['status']) }}">{{ $vendor['status'] }}</span></td>
                                <td>{{ $vendor['activation_status'] }}</td>
                                <td class="vendor-report-progress">
                                    {{ $vendor['document_progress'] }}
                                    @if ($requiredCount > 0)
                                        <div class="vendor-report-progress-track" role="img" aria-label="{{ $vendor['document_progress'] }}">
                                            <div class="vendor-report-progress-fill" style="width: {{ $progressWidth }}%"></div>
                                        </div>
                                    @endif
                                </td>
                                <td>{{ $vendor['assigned_staff'] }}</td>
                                <td>{{ $vendor['reservation_summary'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="vendor-report-empty" colspan="8">No vendor records match this reporting period and filters. Try a wider date range or clear one or more filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="vendor-report-pagination">
                {{ $vendors->links('vendor.pagination.stallspace', ['recordLabel' => 'vendors', 'ariaLabel' => 'Vendor report pages']) }}
            </div>
        </section>
    </main>

    <script>
        (() => {
            const period = document.getElementById('vendor-report-period');
            const anchor = document.getElementById('vendor-report-anchor');
            const custom = document.getElementById('vendor-report-custom');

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
