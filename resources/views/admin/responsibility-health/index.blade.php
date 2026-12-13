@extends('layouts.admin')

@section('title', 'Responsibility Health')
@section('section', 'Reports & Monitoring')
@section('heading', 'Responsibility health')
@section('subheading', 'Read-only review of operational Stall assignments, verification workflow, and finalized history.')

@section('content')
    <section class="panel">
        <h2>Actionable responsibility issues</h2>
        <p class="muted">
            Assignment totals count distinct source, parent, and Stall keys. Category counts can overlap.
            Counts honor Staff, Stall, status, and date filters, but are independent of the selected scope/category.
            Historical coordinators are not treated as operational assignees. No records are changed here.
        </p>
        <div class="stat-grid">
            <div class="stat">
                <div class="stat-top"><span>Actionable assignment keys</span></div>
                <strong>{{ $counts['actionable_assignment_keys'] }}</strong>
                <small>Unfinalized assignments requiring review</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Parent/workflow issues</span></div>
                <strong>{{ $counts['actionable_parent_issues'] }}</strong>
                <small>Request or reservation-level records</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Request integrity</span></div>
                <strong>{{ $counts['request_integrity'] }}</strong>
                <small>Distinct request-level anomalies</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Unassigned</span></div>
                <strong>{{ $counts['unassigned'] }}</strong>
                <small>Distinct assignment keys</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Inactive Staff</span></div>
                <strong>{{ $counts['inactive_staff'] }}</strong>
                <small>Distinct assignment keys</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Activation pending</span></div>
                <strong>{{ $counts['activation_pending'] }}</strong>
                <small>Distinct assignment keys</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Unrecognized Staff status</span></div>
                <strong>{{ $counts['other_staff_status'] }}</strong>
                <small>Distinct assignment keys</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Current owner mismatch</span></div>
                <strong>{{ $counts['owner_mismatch'] }}</strong>
                <small>Distinct assignment keys</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Staff record unavailable</span></div>
                <strong>{{ $counts['orphan_staff'] }}</strong>
                <small>Distinct assignment keys</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Stall record unavailable</span></div>
                <strong>{{ $counts['orphan_stall'] }}</strong>
                <small>Distinct assignment keys</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Invalid verification attribution</span></div>
                <strong>{{ $counts['invalid_verification'] }}</strong>
                <small>Distinct assignment keys</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Missing expected pivots</span></div>
                <strong>{{ $counts['missing_pivot'] }}</strong>
                <small>Only where an approved request or charge identifies the Stall</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Stale pending request dates</span></div>
                <strong>{{ $counts['stale_date_requests'] }}</strong>
                <small>Needs Admin review; not automatically expired</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Closed reservation exceptions</span></div>
                <strong>{{ $counts['closed_reservation_keys'] }}</strong>
                <small>Separate from active repair workload</small>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Finalized historical assignments</span></div>
                <strong>{{ $counts['historical_assignment_keys'] }}</strong>
                <small>Informational; historical attribution is preserved</small>
            </div>
        </div>
    </section>

    <section class="panel" style="margin-top:20px">
        <h2>Rental Summary and verification workflow</h2>
        <p class="muted">
            These indicators are separate from assignment-integrity counts. Open the existing reservation pages for detailed review.
        </p>
        <div class="stat-grid">
            @foreach ([
                'pending_verification' => 'Stall Assignments — Verification Pending',
                'rejected_verification' => 'Stall Assignments — Verification Rejected',
                'missing_endorsements' => 'Reservations — Awaiting Staff Endorsements',
                'awaiting_admin_review' => 'Reservations — Awaiting Admin Review',
                'returned_for_correction' => 'Reservations — Returned for Correction',
                'approved_but_stale' => 'Reservations — Stale Rental Summary Approval',
                'uninitialized_finalization_status' => 'Reservations — Uninitialized Finalization Status',
            ] as $key => $label)
                <div class="stat">
                    <div class="stat-top"><span>{{ $label }}</span></div>
                    <strong>{{ $summaryIndicators[$key] }}</strong>
                    <small><a href="{{ route('admin.reservations.index', ['status' => 'Confirmed']) }}">Open confirmed reservations</a></small>
                </div>
            @endforeach
        </div>
    </section>

    <section class="panel" style="margin-top:20px">
        <h2>Staff account overview</h2>
        <p class="muted">
            Account status is informational unless tied to an unfinalized operational assignment.
            Finalized historical responsibilities are not counted as current workload.
        </p>
        <div class="stat-grid">
            <div class="stat">
                <div class="stat-top"><span>Active and activated</span></div>
                <strong>{{ $staffOverview['active_activated'] }}</strong>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Active, activation pending</span></div>
                <strong>{{ $staffOverview['active_activation_pending'] }}</strong>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Inactive</span></div>
                <strong>{{ $staffOverview['inactive'] }}</strong>
            </div>
            <div class="stat">
                <div class="stat-top"><span>Other account status</span></div>
                <strong>{{ $staffOverview['other_status'] }}</strong>
            </div>
            <div class="stat">
                <div class="stat-top"><span>No current responsibilities</span></div>
                <strong>{{ $staffOverview['without_current_responsibilities'] }}</strong>
                <small><a href="{{ route('admin.market-staff.index') }}">Review Staff accounts</a></small>
            </div>
        </div>
    </section>

    <section class="panel" style="margin-top:20px">
        <h2>Assignment issue records</h2>
        <form method="GET" action="{{ route('admin.responsibility-health.index') }}" class="filters">
            <select name="scope" aria-label="Issue scope">
                @foreach ($scopes as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['scope'] ?? 'actionable') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="issue_category" aria-label="Issue category">
                <option value="">All issue categories</option>
                @foreach ($categories as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['issue_category'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="staff_id" aria-label="Staff member">
                <option value="">All Staff</option>
                @foreach ($staffOptions as $staff)
                    <option value="{{ $staff->staff_id }}" @selected((string) ($filters['staff_id'] ?? '') === (string) $staff->staff_id)>
                        {{ $staff->first_name }} {{ $staff->last_name }} · {{ $staff->status }}{{ $staff->activation_required ? ' · Activation pending' : '' }}
                    </option>
                @endforeach
            </select>
            <input
                type="number"
                name="stall_id"
                min="1"
                value="{{ $filters['stall_id'] ?? '' }}"
                placeholder="Stall ID"
                aria-label="Stall ID"
            >
            <select name="request_source" aria-label="Request source">
                <option value="">All request sources</option>
                @foreach ($requestSources as $source)
                    <option value="{{ $source }}" @selected(($filters['request_source'] ?? '') === $source)>{{ ucfirst($source) }}</option>
                @endforeach
            </select>
            <select name="request_status" aria-label="Request status">
                <option value="">All request statuses</option>
                @foreach ($requestStatuses as $status)
                    <option value="{{ $status }}" @selected(($filters['request_status'] ?? '') === $status)>{{ $status }}</option>
                @endforeach
                <option value="Unknown" @selected(($filters['request_status'] ?? '') === 'Unknown')>Unknown</option>
            </select>
            <select name="reservation_status" aria-label="Reservation status">
                <option value="">All reservation statuses</option>
                @foreach ($reservationStatuses as $status)
                    <option value="{{ $status }}" @selected(($filters['reservation_status'] ?? '') === $status)>{{ $status }}</option>
                @endforeach
                <option value="Unknown" @selected(($filters['reservation_status'] ?? '') === 'Unknown')>Unknown</option>
            </select>
            <select name="finalization_status" aria-label="Finalization status">
                <option value="">All finalization states</option>
                <option value="unfinalized" @selected(($filters['finalization_status'] ?? '') === 'unfinalized')>Unfinalized</option>
                <option value="finalized" @selected(($filters['finalization_status'] ?? '') === 'finalized')>Finalized history</option>
            </select>
            <label>Submitted from <input type="date" name="submitted_from" value="{{ $filters['submitted_from'] ?? '' }}"></label>
            <label>Submitted to <input type="date" name="submitted_to" value="{{ $filters['submitted_to'] ?? '' }}"></label>
            <label>Rental overlaps from <input type="date" name="rental_from" value="{{ $filters['rental_from'] ?? '' }}"></label>
            <label>Rental overlaps to <input type="date" name="rental_to" value="{{ $filters['rental_to'] ?? '' }}"></label>
            <div class="staff-vendor-actions">
                <button class="btn btn-primary" type="submit">Apply filters</button>
                <a class="btn btn-soft" href="{{ route('admin.responsibility-health.index') }}">Clear</a>
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Priority / issue</th>
                        <th>Record</th>
                        <th>Stall</th>
                        <th>Responsible Staff</th>
                        <th>Current Stall owner</th>
                        <th>Status / verification</th>
                        <th>Relevant dates</th>
                        <th>Review</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($issues as $issue)
                        <tr>
                            <td>
                                @if ($issue->row_scope === 'actionable' && (int) $issue->is_integrity === 1)
                                    <span class="pill pill-red">Actionable</span>
                                @elseif ($issue->row_scope === 'closed')
                                    <span class="pill pill-yellow">Closed exception</span>
                                @elseif ($issue->row_scope === 'history')
                                    <span class="pill pill-gray">Historical</span>
                                @else
                                    <span class="pill pill-yellow">Workflow</span>
                                @endif
                                @foreach ($issue->issue_labels as $label)
                                    <small style="display:block">{{ $label }}</small>
                                @endforeach
                                @if ($issue->manual_investigation)
                                    <small class="muted">Manual Admin investigation required</small>
                                @endif
                            </td>
                            <td>
                                @if ($issue->source_type === 'request')
                                    Request #{{ $issue->parent_id }}
                                    <small>{{ ucfirst($issue->request_source ?? 'Unknown source') }} · {{ $issue->request_status ?? 'Unknown status' }}</small>
                                @else
                                    Reservation #{{ $issue->parent_id }}
                                    <small>{{ $issue->reservation_status ?? 'Unknown status' }} · {{ $issue->finalization_status ?? 'Not finalized' }}</small>
                                @endif
                            </td>
                            <td>
                                {{ $issue->stall_number ?? ($issue->stall_id ? 'Stall #'.$issue->stall_id : 'No specific Stall') }}
                                @if ($issue->stall_owner_id)
                                    <small>Owner ID #{{ $issue->stall_owner_id }}</small>
                                @endif
                            </td>
                            <td>
                                {{ $issue->responsible_staff_id
                                    ? trim(($issue->responsible_first_name ?? '').' '.($issue->responsible_last_name ?? ''))
                                    : 'Unassigned' }}
                                @if ($issue->responsible_staff_id)
                                    <small>ID #{{ $issue->responsible_staff_id }} · {{ $issue->responsible_staff_status ?? 'Record unavailable' }}{{ $issue->responsible_activation_required ? ' · Activation pending' : '' }}</small>
                                @endif
                            </td>
                            <td>
                                {{ $issue->stall_owner_id
                                    ? trim(($issue->owner_first_name ?? '').' '.($issue->owner_last_name ?? ''))
                                    : 'Unavailable' }}
                                @if ($issue->stall_owner_id)
                                    <small>ID #{{ $issue->stall_owner_id }} · {{ $issue->stall_owner_status ?? 'Record unavailable' }}{{ $issue->stall_owner_activation_required ? ' · Activation pending' : '' }}</small>
                                @endif
                            </td>
                            <td>
                                {{ $issue->reservation_status ?? $issue->request_status ?? '—' }}
                                @if ($issue->verification_status)
                                    <small>{{ $issue->verification_status }}</small>
                                @endif
                                @if ($issue->verified_by_id)
                                    <small>Verified by Staff #{{ $issue->verified_by_id }}</small>
                                @endif
                            </td>
                            <td>
                                @if ($issue->submitted_at)
                                    <small>Submitted {{ $issue->submitted_at }}</small>
                                @endif
                                @if (! $issue->rental_start_date && ! $issue->rental_end_date)
                                    <small>Rental dates unavailable</small>
                                @elseif (! $issue->rental_start_date)
                                    <small>Rental start unavailable · ends {{ $issue->rental_end_date }}</small>
                                @else
                                    <small>Rental {{ $issue->rental_start_date }} to {{ $issue->rental_end_date ?? 'open-ended' }}</small>
                                @endif
                            </td>
                            <td>
                                @if ($issue->source_type === 'request')
                                    <a class="btn btn-outline btn-sm" href="{{ route('admin.reservation-requests.show', $issue->parent_id) }}">
                                        {{ $issue->repair_source_reliable ? 'Review repair' : 'Review request' }}
                                    </a>
                                @else
                                    <a class="btn btn-outline btn-sm" href="{{ route('admin.reservations.show', $issue->parent_id) }}">
                                        {{ $issue->row_scope === 'history'
                                            ? 'View history'
                                            : ($issue->row_scope === 'closed'
                                                ? 'Review details'
                                                : ($issue->manual_investigation ? 'Investigate' : 'Review assignment')) }}
                                    </a>
                                    @if ($issue->reservation_status === 'Confirmed' && $issue->row_scope !== 'history')
                                        <a class="btn btn-soft btn-sm" href="{{ route('admin.reservations.rental-summary', $issue->parent_id) }}">Rental Summary</a>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">
                                @if (($filters['scope'] ?? 'actionable') === 'actionable')
                                    No actionable responsibility issues match these filters.
                                @else
                                    No records match the selected scope and filters.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $issues->links('vendor.pagination.stallspace', ['recordLabel' => 'issue records']) }}
    </section>
@endsection
