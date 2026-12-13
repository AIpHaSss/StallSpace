@extends('layouts.admin')

@section('title', 'Audit Reports')
@section('section', 'Audit Reports')
@section('heading', 'Audit reports')
@section('subheading', 'Review administrator and vendor activity recorded in StallSpace.')

@section('actions')
    <a class="btn btn-outline" href="{{ route('admin.audit-reports.export', request()->query()) }}">
        Export CSV
    </a>
@endsection

@section('content')
<section class="panel" style="margin-bottom:20px;">
    <div class="panel-head">
        <h3>Search and filter activity</h3>
    </div>

    <form method="GET" action="{{ route('admin.audit-reports.index') }}">
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <input
                type="search"
                name="q"
                value="{{ $filters['q'] ?? '' }}"
                placeholder="Search actor, activity, or description..."
                aria-label="Search audit activity"
                style="min-width:240px;flex:1;"
            >

            <select name="actor" aria-label="Filter by actor">
                <option value="">All actors</option>
                <option value="admin" @selected(($filters['actor'] ?? '') === 'admin')>Administrator</option>
                <option value="vendor" @selected(($filters['actor'] ?? '') === 'vendor')>Vendor</option>
            </select>

            <select name="module" aria-label="Filter by module">
                <option value="">All modules</option>
                @foreach ($modules as $module)
                    <option value="{{ $module }}" @selected(($filters['module'] ?? '') === $module)>
                        {{ $module }}
                    </option>
                @endforeach
            </select>

            <select name="action" aria-label="Filter by action">
                <option value="">All activities</option>
                @foreach ($actions as $action)
                    <option value="{{ $action }}" @selected(($filters['action'] ?? '') === $action)>
                        {{ \Illuminate\Support\Str::headline($action) }}
                    </option>
                @endforeach
            </select>

            <label>
                <span class="muted tiny">From</span>
                <input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}">
            </label>

            <label>
                <span class="muted tiny">To</span>
                <input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}">
            </label>
        </div>

        <div style="display:flex;gap:8px;margin-top:12px;">
            <button type="submit" class="btn btn-primary">Apply filters</button>
            <a href="{{ route('admin.audit-reports.index') }}" class="btn btn-outline">Clear</a>
        </div>
    </form>
</section>

<section class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Date and time</th>
                    <th>Actor</th>
                    <th>Activity</th>
                    <th>Module</th>
                    <th>Description</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($auditLogs as $log)
                    <tr>
                        <td style="white-space:nowrap;">
                            {{ $log->created_at?->format('M d, Y h:i:s A') ?? '—' }}
                        </td>
                        <td>
                            <strong>{{ $log->actor_name ?? 'Unknown' }}</strong>
                            <div class="muted tiny">
                                {{ \Illuminate\Support\Str::headline($log->actor_type) }}
                                @if ($log->actor_id)
                                    · #{{ $log->actor_id }}
                                @endif
                            </div>
                        </td>
                        <td>{{ \Illuminate\Support\Str::headline($log->action) }}</td>
                        <td>{{ $log->module }}</td>
                        <td>{{ $log->description }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="empty">No audit activity matches these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $auditLogs->links('vendor.pagination.stallspace', ['recordLabel' => 'audit records']) }}
</section>
@endsection
