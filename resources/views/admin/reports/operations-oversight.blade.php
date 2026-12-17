@extends('layouts.admin')
@section('title', 'Operations & Oversight')
@section('section', 'Reports')
@section('heading', 'Operations & Oversight')
@section('subheading', 'Recorded operational activity, staff actions, administrative decisions, notifications, and scheduled tasks.')

@section('actions')
    <a class="btn btn-outline btn-sm" href="{{ $exportUrl }}">Export CSV</a>
    <button class="btn btn-outline btn-sm" type="button" onclick="window.print()">Print report</button>
@endsection

@section('content')
<style>
.operations-report{display:grid;gap:18px}.operations-report .panel{margin:0;padding:20px}.operations-report h2{margin:0 0 12px;color:var(--forest);font-size:16px}.operations-categories,.operations-summary,.operations-grid{display:grid;gap:10px}.operations-categories{grid-template-columns:repeat(3,minmax(0,1fr))}.operations-category{padding:13px;border:1px solid var(--line);border-radius:11px;text-decoration:none;color:var(--forest)}.operations-category.current{border-color:var(--forest);box-shadow:inset 0 0 0 1px var(--forest)}.operations-category strong{display:flex;justify-content:space-between;font-size:12px}.operations-category span{color:var(--muted);font-size:9px}.operations-category p{margin:6px 0 0;color:var(--muted);font-size:10px}.operations-form{display:grid;gap:12px}.operations-primary,.operations-secondary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));align-items:end;gap:10px}.operations-custom{grid-column:span 2;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.operations-form label>span{display:block;margin-bottom:5px;color:var(--muted);font-size:10px;font-weight:800;text-transform:uppercase}.operations-form input,.operations-form select{width:100%;min-height:40px}.operations-actions{display:flex;gap:8px}.operations-period{padding:13px;border:1px solid var(--line);border-radius:10px;background:var(--paper)}.operations-period strong{color:var(--forest)}.operations-period span{color:var(--muted);font-size:11px}.operations-summary{grid-template-columns:repeat(4,minmax(0,1fr))}.operations-stat{padding:14px;border:1px solid var(--line);border-radius:10px;background:var(--paper)}.operations-stat span{color:var(--muted);font-size:10px;font-weight:800}.operations-stat strong{display:block;margin:7px 0 4px;color:var(--forest);font-size:22px}.operations-stat small{color:var(--muted);font-size:10px}.operations-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.operations-table-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:10px}.operations-report table.table{min-width:900px;margin:0}.operations-report .table th{padding:9px;background:#f4f2e7;color:#64746a;font-size:9px;text-transform:uppercase}.operations-report .table td{padding:9px;font-size:11px}.operations-empty{text-align:center;color:var(--muted)}.operations-note{padding:11px;border-left:3px solid var(--forest-2);background:#f4f6f1;color:var(--muted);font-size:10px}.operations-chip{display:inline-block;margin:2px;padding:4px 7px;border:1px solid var(--line);border-radius:999px;font-size:10px}.operations-badge{display:inline-flex;padding:3px 7px;border-radius:999px;background:#eef0ec;font-size:9px;font-weight:800}.operations-pagination{margin-top:10px}@media(max-width:900px){.operations-categories,.operations-summary{grid-template-columns:repeat(2,minmax(0,1fr))}.operations-primary,.operations-secondary{grid-template-columns:repeat(2,minmax(0,1fr))}.operations-grid{grid-template-columns:1fr}}@media(max-width:560px){.operations-categories,.operations-summary,.operations-primary,.operations-secondary{grid-template-columns:1fr}.operations-custom{grid-column:auto;grid-template-columns:1fr}.operations-report .panel{padding:15px}}@media print{.sidebar,.topbar,.page-head>div:last-child,.operations-categories-panel,.operations-filter-panel,.operations-actions,.operations-pagination{display:none!important}.operations-report{gap:9px}.operations-table-wrap{overflow:visible}.operations-report table.table{min-width:0;font-size:8px}}
</style>

<main class="operations-report">
    <section class="panel operations-categories-panel">
        @include('admin.reports.partials.category-navigation', ['currentCategory' => 'operations-oversight'])
    </section>

    <section class="panel operations-filter-panel">
        <h2>Reporting workspace</h2>
        <form class="operations-form" method="GET" action="{{ route('admin.reports.index') }}">
            <input type="hidden" name="category" value="operations-oversight">
            <div class="operations-primary">
                <label><span>Date range</span><select name="period">
                    @foreach(['daily'=>'Daily','weekly'=>'Weekly','monthly'=>'Monthly','quarterly'=>'Quarterly','yearly'=>'Yearly','custom'=>'Custom range'] as $value=>$label)
                        <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                    @endforeach
                </select></label>
                <label><span>Reference date</span><input type="date" name="date" value="{{ $date }}" @disabled($period === 'custom')></label>
                <div class="operations-custom" @if($period !== 'custom') hidden @endif>
                    <label><span>Start date</span><input type="date" name="date_from" value="{{ $period === 'custom' ? $dateFrom : '' }}" @disabled($period !== 'custom')></label>
                    <label><span>End date</span><input type="date" name="date_to" value="{{ $period === 'custom' ? $dateTo : '' }}" @disabled($period !== 'custom')></label>
                </div>
                <label><span>Search activity</span><input type="search" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100"></label>
            </div>
            <details @if($hasSecondaryFilters) open @endif>
                <summary>More filters</summary>
                <div class="operations-secondary">
                    <label><span>Actor role</span><select name="actor_type"><option value="">All roles</option>@foreach($filterOptions['actor_types'] as $actor)<option value="{{ $actor }}" @selected(($filters['actor_type'] ?? '') === $actor)>{{ \Illuminate\Support\Str::headline($actor) }}</option>@endforeach</select></label>
                    <label><span>Module</span><select name="module"><option value="">All modules</option>@foreach($filterOptions['modules'] as $module)<option value="{{ $module }}" @selected(($filters['module'] ?? '') === $module)>{{ $module }}</option>@endforeach</select></label>
                    <label><span>Action</span><select name="action"><option value="">All actions</option>@foreach($filterOptions['actions'] as $action)<option value="{{ $action }}" @selected(($filters['action'] ?? '') === $action)>{{ \Illuminate\Support\Str::headline($action) }}</option>@endforeach</select></label>
                    <label><span>Record reference</span><input name="record_reference" value="{{ $filters['record_reference'] ?? '' }}" maxlength="100"></label>
                    <label><span>Sort activity</span><select name="sort">@foreach(['created_at'=>'Event time','audit_id'=>'Log reference','actor_type'=>'Actor role','action'=>'Action','module'=>'Module'] as $value=>$label)<option value="{{ $value }}" @selected(($filters['sort'] ?? 'created_at') === $value)>{{ $label }}</option>@endforeach</select></label>
                    <label><span>Sort order</span><select name="direction"><option value="desc" @selected(($filters['direction'] ?? 'desc') === 'desc')>Descending</option><option value="asc" @selected(($filters['direction'] ?? '') === 'asc')>Ascending</option></select></label>
                </div>
            </details>
            <div class="operations-actions"><button class="btn btn-primary btn-sm" type="submit">Apply filters</button>@if($hasFilters)<a class="btn btn-soft btn-sm" href="{{ route('admin.reports.index', ['category'=>'operations-oversight']) }}">Clear filters</a>@endif</div>
        </form>
    </section>

    <section class="operations-period">
        <strong>{{ $rangeLabel }}</strong>
        <span>Event date basis: audit_logs.created_at. Dates interpreted in {{ $timezone }}.</span>
        <div>
            @foreach(array_filter($filters) as $key=>$value)
                @if(!in_array($key,['category','period','date','date_from','date_to','sort','direction']))
                    <span class="operations-chip">{{ \Illuminate\Support\Str::headline($key) }}: {{ $value }}</span>
                @endif
            @endforeach
        </div>
    </section>

    @if(!$summary['audit_available'])
        <p class="operations-note">Historical audit events are unavailable because the audit ledger is not present in this environment.</p>
    @else
        <p class="operations-note">Counts are recorded audit events only. Not every user action or historical period is guaranteed to be represented.</p>
    @endif
    @if(!$summary['notification_ledger_available'])
        <p class="operations-note">Notification delivery ledgers are unavailable in this environment, so delivery outcomes cannot be verified.</p>
    @endif
    @if(!$summary['scheduled_runs_available'])
        <p class="operations-note">Scheduled-task execution ledgers are unavailable, so maintenance command outcomes cannot be verified.</p>
    @endif

    <section class="operations-summary">
        @foreach([
            'recorded_events'=>['Recorded operational events','Audit ledger'],
            'market_staff_events'=>['Market Staff events','Historical actor attribution'],
            'market_admin_events'=>['Market Admin events','Recorded admin actions'],
            'reservation_events'=>['Reservation events','Recorded module activity'],
            'vendor_events'=>['Vendor events','Recorded module activity'],
            'payment_events'=>['Payment events','Recorded module activity'],
            'notifications_attempted'=>['Notification attempts','Email attempts only'],
            'notifications_failed'=>['Failed deliveries','Email status = failed'],
        ] as $key=>$meta)
        <article class="operations-stat"><span>{{ $meta[0] }}</span><strong>{{ number_format($summary['metrics'][$key]) }}</strong><small>{{ $meta[1] }}</small></article>
        @endforeach
    </section>

    <section class="panel">
        <h2>Audit activity directory</h2>
        <div class="operations-table-wrap"><table class="table"><thead><tr><th>Event time</th><th>Actor</th><th>Role</th><th>Action</th><th>Module</th><th>Target</th><th>Description</th></tr></thead><tbody>
        @forelse($events as $event)
            <tr><td>{{ $event['created_at']?->toDateTimeString() ?: 'Not recorded' }}</td><td>{{ $event['actor_name'] }}</td><td>{{ $event['actor_type'] }}</td><td>{{ $event['action'] }}</td><td>{{ $event['module'] }}</td><td>{{ $event['affected_record_id'] ?: '—' }}</td><td>{{ $event['description'] }}</td></tr>
        @empty<tr><td class="operations-empty" colspan="7">No recorded operational events match the filters.</td></tr>@endforelse
        </tbody></table></div>
        <div class="operations-pagination">{{ $events->links('vendor.pagination.stallspace', ['recordLabel' => 'events', 'ariaLabel' => 'Operations audit activity pages']) }}</div>
    </section>

    <section class="operations-grid">
        <article class="panel">
            <h2>Market Staff activity</h2>
            <p class="operations-note">Counts reflect recorded audit actions associated with the original actor ID and name. They are not performance ratings.</p>
            <div class="operations-table-wrap" style="margin-top:10px"><table class="table"><thead><tr><th>Staff</th><th>Actions</th><th>Reservations</th><th>Vendor</th><th>Payments</th><th>Stalls</th></tr></thead><tbody>
            @forelse($staffActivity as $row)<tr><td>{{ $row['name'] }}</td><td>{{ $row['actions'] }}</td><td>{{ $row['reservation_actions'] }}</td><td>{{ $row['vendor_actions'] }}</td><td>{{ $row['payment_actions'] }}</td><td>{{ $row['stall_actions'] }}</td></tr>@empty<tr><td class="operations-empty" colspan="6">No Market Staff audit activity recorded.</td></tr>@endforelse
            </tbody></table></div>
        </article>
        <article class="panel">
            <h2>Administrative activity</h2>
            <p class="operations-note">Recent recorded decisions and maintenance actions. Missing event types indicate incomplete audit coverage, not zero activity.</p>
            <div class="operations-table-wrap" style="margin-top:10px"><table class="table"><thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Module</th><th>Target</th></tr></thead><tbody>
            @forelse($administrativeActivity as $row)<tr><td>{{ $row['created_at']?->toDateTimeString() ?: '—' }}</td><td>{{ $row['actor_name'] }}</td><td>{{ $row['action'] }}</td><td>{{ $row['module'] }}</td><td>{{ $row['affected_record_id'] ?: '—' }}</td></tr>@empty<tr><td class="operations-empty" colspan="5">No recorded administrative activity.</td></tr>@endforelse
            </tbody></table></div>
        </article>
    </section>

    <section class="operations-grid">
        <article class="panel">
            <h2>Notification and delivery operations</h2>
            <p class="operations-note">Created, attempted, and delivered states are distinct. Sent requires email_status = sent and email_sent_at.</p>
            <div class="operations-table-wrap" style="margin-top:10px"><table class="table"><thead><tr><th>Type</th><th>Category</th><th>Status</th><th>Attempts</th><th>Created</th><th>Sent at</th></tr></thead><tbody>
            @forelse($notificationActivity as $row)<tr><td>{{ $row['type'] }}</td><td>{{ $row['category'] }}</td><td>{{ $row['status'] }}</td><td>{{ $row['attempts'] }}</td><td>{{ $row['created_at'] ?: '—' }}</td><td>{{ $row['sent_at'] ?: '—' }}</td></tr>@empty<tr><td class="operations-empty" colspan="6">No notification delivery records in this period.</td></tr>@endforelse
            </tbody></table></div>
        </article>
        <article class="panel">
            <h2>System operations and maintenance</h2>
            <p class="operations-note">Reporting is limited to recorded scheduled-task runs and backup audit events. It does not verify infrastructure health.</p>
            <div class="operations-table-wrap" style="margin-top:10px"><table class="table"><thead><tr><th>Task</th><th>Scheduled</th><th>Started</th><th>Completed</th><th>Outcome</th><th>Exit</th></tr></thead><tbody>
            @forelse($systemActivity as $row)<tr><td>{{ $row['task_key'] }}</td><td>{{ $row['scheduled_for'] ?: '—' }}</td><td>{{ $row['started_at'] ?: '—' }}</td><td>{{ $row['completed_at'] ?: '—' }}</td><td>{{ $row['outcome'] }}</td><td>{{ $row['exit_code'] ?? '—' }}</td></tr>@empty<tr><td class="operations-empty" colspan="6">No scheduled-task run records in this period.</td></tr>@endforelse
            </tbody></table></div>
        </article>
    </section>
</main>
@endsection
