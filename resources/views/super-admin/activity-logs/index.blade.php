@extends('super-admin.layouts.app')

@section('title', 'Activity Logs')
@section('section', 'System oversight')
@section('heading', 'Activity Logs')
@section('subheading', 'Search and review activity recorded across the application.')

@section('content')
    <style>
        .activity-filter-form { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); align-items: end; gap: 10px; }
        .activity-filter-form .filter-field { max-width: none; min-width: 0; }
        @media (max-width: 900px) { .activity-filter-form { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 620px) { .activity-filter-form { grid-template-columns: 1fr; } }
    </style>

    @if (! $usernameAvailable || ! $userAgentAvailable)
        <div class="flash error" role="status">
            Some authentication metadata is unavailable because the audit detail migration has not been applied.
            Existing audit records remain readable.
        </div>
    @endif

    <div class="overview-grid">
        <article class="overview-card">
            <span class="overview-label">Total recorded activities</span>
            <strong>{{ number_format($summaries['total']) }}</strong>
            <span class="overview-detail">All records in the audit log</span>
        </article>
        <article class="overview-card">
            <span class="overview-label">Activities today</span>
            <strong>{{ number_format($summaries['today']) }}</strong>
            <span class="overview-detail">{{ now()->format('M j, Y') }}</span>
        </article>
        <article class="overview-card">
            <span class="overview-label">Recent activities</span>
            <strong>{{ number_format($summaries['recent']) }}</strong>
            <span class="overview-detail">Recorded during the last 7 days</span>
        </article>
        <article class="overview-card">
            <span class="overview-label">Recorded modules</span>
            <strong>{{ $moduleCount }}</strong>
            <span class="overview-detail">Modules with recorded activity</span>
        </article>
    </div>

    <section class="section-block" aria-labelledby="active-modules-heading">
        <div class="section-heading">
            <div>
                <h2 id="active-modules-heading">Most Active Modules</h2>
                <p>Ranked by the number of records currently in the audit log.</p>
            </div>
        </div>
        <div class="overview-grid">
            @forelse ($mostActiveModules as $module)
                <article class="overview-card">
                    <span class="overview-label">{{ $module->module }}</span>
                    <strong>{{ number_format($module->activity_count) }}</strong>
                    <span class="overview-detail">Recorded activities</span>
                </article>
            @empty
                <div class="empty-panel">No audit activity has been recorded yet.</div>
            @endforelse
        </div>
    </section>

    <section class="section-block" aria-labelledby="activity-filter-heading">
        <div class="section-heading">
            <div>
                <h2 id="activity-filter-heading">Search and filter</h2>
                <p>Combine filters to narrow the activity list. Values are retained while paging.</p>
            </div>
        </div>
        <form class="filter-form activity-filter-form" method="GET" action="{{ route('super-admin.activity-logs.index') }}">
            <div class="filter-field">
                <label for="activity-search">{{ $usernameAvailable ? 'Actor name or username' : 'Actor name' }}</label>
                <input id="activity-search" name="search" type="search" maxlength="100" value="{{ $filters['search'] ?? '' }}" placeholder="Search actor...">
                @error('search') <span class="field-error">{{ $message }}</span> @enderror
            </div>
            <div class="filter-field">
                <label for="activity-record-id">Affected record ID</label>
                <input id="activity-record-id" name="record_id" type="search" maxlength="100" value="{{ $filters['record_id'] ?? '' }}" placeholder="Search record ID...">
                @error('record_id') <span class="field-error">{{ $message }}</span> @enderror
            </div>
            <div class="filter-field">
                <label for="activity-actor-type">Actor type</label>
                <select id="activity-actor-type" name="actor_type">
                    <option value="">All actor types</option>
                    @foreach ($actorTypes as $type)
                        <option value="{{ $type['value'] }}" @selected(($filters['actor_type'] ?? '') === $type['value'])>{{ $type['label'] }}</option>
                    @endforeach
                </select>
                @error('actor_type') <span class="field-error">{{ $message }}</span> @enderror
            </div>
            <div class="filter-field">
                <label for="activity-module">Module</label>
                <select id="activity-module" name="module">
                    <option value="">All recorded modules</option>
                    @foreach ($modules as $module)
                        <option value="{{ $module }}" @selected(($filters['module'] ?? '') === $module)>{{ $module }}</option>
                    @endforeach
                </select>
                @error('module') <span class="field-error">{{ $message }}</span> @enderror
            </div>
            <div class="filter-field">
                <label for="activity-action">Action</label>
                <select id="activity-action" name="action">
                    <option value="">All recorded actions</option>
                    @foreach ($actions as $action)
                        <option value="{{ $action['value'] }}" @selected(($filters['action'] ?? '') === $action['value'])>{{ $action['label'] }}</option>
                    @endforeach
                </select>
                @error('action') <span class="field-error">{{ $message }}</span> @enderror
            </div>
            <div class="filter-field">
                <label for="activity-date-from">From</label>
                <input id="activity-date-from" name="date_from" type="date" value="{{ $filters['date_from'] ?? '' }}">
                @error('date_from') <span class="field-error">{{ $message }}</span> @enderror
            </div>
            <div class="filter-field">
                <label for="activity-date-to">To</label>
                <input id="activity-date-to" name="date_to" type="date" value="{{ $filters['date_to'] ?? '' }}">
                @error('date_to') <span class="field-error">{{ $message }}</span> @enderror
            </div>
            <button class="button" type="submit">Apply filters</button>
            @if ($hasFilters)
                <a class="button secondary" href="{{ route('super-admin.activity-logs.index') }}">Clear filters</a>
            @endif
        </form>
    </section>

    <section class="section-block" aria-labelledby="recent-activities-heading">
        <div class="section-heading">
            <div>
                <h2 id="recent-activities-heading">Recent Activities</h2>
                <p>Newest records appear first. Select a timestamp to view the complete recorded details.</p>
            </div>
        </div>
        <div class="activity-table-wrap">
            <table class="activity-table">
                <thead>
                    <tr>
                        <th scope="col">Date and time</th>
                        <th scope="col">Actor name</th>
                        <th scope="col">Actor type</th>
                        <th scope="col">Module</th>
                        <th scope="col">Action</th>
                        <th scope="col">Description</th>
                        <th scope="col">Affected record ID</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($activities as $activity)
                        <tr>
                            <td class="date-cell">
                                <a href="{{ route('super-admin.activity-logs.show', array_merge(request()->query(), ['auditId' => $activity['audit_id']])) }}">
                                    {{ $activity['created_at']?->format('M j, Y g:i:s A') ?? 'Not recorded' }}
                                </a>
                                <span class="table-subtext">Log #{{ $activity['audit_id'] }}</span>
                            </td>
                            <td>
                                <strong>{{ $activity['actor_name'] }}</strong>
                                @if ($activity['username'])
                                    <span class="table-subtext">{{ $activity['username'] }}</span>
                                @endif
                            </td>
                            <td>{{ $activity['actor_type'] }}</td>
                            <td>{{ $activity['module'] }}</td>
                            <td>{{ $activity['action'] }}</td>
                            <td class="description-cell">{{ $activity['description'] }}</td>
                            <td>{{ $activity['affected_record_id'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td class="empty-state" colspan="7">
                                {{ $hasFilters ? 'No activity records match these filters.' : 'No activity has been recorded yet.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $activities->links('vendor.pagination.stallspace', [
            'recordLabel' => 'records',
            'ariaLabel' => 'Activity log pages',
        ]) }}
    </section>
@endsection
