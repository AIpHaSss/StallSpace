@extends('super-admin.layouts.app')

@section('title', 'Dashboard')
@section('section', 'System overview')
@section('heading', 'Super Admin dashboard')
@section('subheading', 'A central workspace for StallSpace system administration.')

@section('content')
    <x-portal-welcome-banner
        workspace="SUPER ADMIN WORKSPACE"
        :name="trim($superAdmin->first_name.' '.$superAdmin->last_name)"
        description="Manage administrator accounts, system availability, and platform activity."
        mark="SA"
    >
        <x-slot:aside>
            <span class="status {{ $superAdmin->is_active ? 'good' : 'bad' }}">
                Account {{ $superAdmin->is_active ? 'active' : 'inactive' }}
            </span>
        </x-slot:aside>
    </x-portal-welcome-banner>

    <section class="stat-grid" aria-label="Administrator account statistics">
        <article class="stat-card">
            <span class="stat-label">Market Administrators</span>
            <strong class="stat-value">{{ $totalAdministrators ?? 'Unavailable' }}</strong>
            <span class="stat-note">Total accounts</span>
        </article>
        <article class="stat-card">
            <span class="stat-label">Active Administrators</span>
            <strong class="stat-value unavailable">
                {{ $administratorStatusAvailable ? ($activeAdministrators ?? 'Unavailable') : 'Not tracked' }}
            </strong>
            <span class="stat-note">
                {{ $administratorStatusAvailable ? 'Accounts with active status' : 'Apply the administrator status migration to track this' }}
            </span>
        </article>
        <article class="stat-card">
            <span class="stat-label">Inactive Administrators</span>
            <strong class="stat-value unavailable">
                {{ $administratorStatusAvailable ? ($inactiveAdministrators ?? 'Unavailable') : 'Not tracked' }}
            </strong>
            <span class="stat-note">
                {{ $administratorStatusAvailable ? 'Accounts with inactive status' : 'Apply the administrator status migration to track this' }}
            </span>
        </article>
        <article class="stat-card">
            <span class="stat-label">Your Super Admin account</span>
            <strong class="stat-value">{{ $superAdmin->is_active ? 'Active' : 'Inactive' }}</strong>
            <span class="stat-note">Login ID: {{ $superAdmin->loginId() }}</span>
        </article>
    </section>

    <section class="section-block" aria-labelledby="system-overview-heading">
        <div class="section-heading">
            <div>
                <h2 id="system-overview-heading">System overview</h2>
                <p>Live checks from this application instance.</p>
            </div>
        </div>
        <div class="overview-grid">
            <article class="overview-card">
                <span class="overview-label">Application environment</span>
                <strong>{{ app()->environment() }}</strong>
                <span class="overview-detail">Laravel runtime environment</span>
            </article>
            <article class="overview-card">
                <span class="overview-label">Database connection</span>
                <strong class="{{ $databaseAvailable ? 'text-good' : 'text-bad' }}">
                    {{ $databaseAvailable ? 'Connected' : 'Unavailable' }}
                </strong>
                <span class="overview-detail">Connection probe</span>
            </article>
            <article class="overview-card">
                <span class="overview-label">Configured storage</span>
                <strong class="{{ $storageAvailable ? 'text-good' : 'text-bad' }}">
                    {{ $storageAvailable ? 'Available' : 'Unavailable' }}
                </strong>
                <span class="overview-detail">Storage root accessibility check</span>
            </article>
            <article class="overview-card">
                <span class="overview-label">Application status</span>
                <strong class="{{ $applicationStatus === 'Operational' ? 'text-good' : 'text-bad' }}">
                    {{ $applicationStatus }}
                </strong>
                <span class="overview-detail">Based on maintenance, database, and storage checks</span>
            </article>
        </div>
    </section>

    <section class="section-block" aria-labelledby="activity-heading">
        <div class="section-heading">
            <div>
                <h2 id="activity-heading">Recent system activities</h2>
                <p>Latest recorded events across Super Admins, Market Administrators, and Vendors.</p>
            </div>
            <span class="section-meta">Latest 10</span>
        </div>

        <div class="activity-table-wrap">
            <table class="activity-table">
                <thead>
                    <tr>
                        <th scope="col">Actor</th>
                        <th scope="col">Action</th>
                        <th scope="col">Module</th>
                        <th scope="col">Description</th>
                        <th scope="col">Date and time</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentActivities as $activity)
                        <tr>
                            <td>
                                <strong>{{ $activity['actorName'] }}</strong>
                                <span class="table-subtext">{{ $activity['actorType'] }}</span>
                            </td>
                            <td>{{ $activity['action'] }}</td>
                            <td>{{ $activity['module'] }}</td>
                            <td class="description-cell">{{ $activity['description'] }}</td>
                            <td class="date-cell">
                                {{ $activity['createdAt']?->format('M j, Y') ?? 'Unknown date' }}
                                <span class="table-subtext">
                                    {{ $activity['createdAt']?->format('g:i A') ?? '' }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td class="empty-state" colspan="5">
                                {{ $auditActivitiesAvailable ? 'No activities have been recorded yet.' : 'Activity data is unavailable.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="section-block" aria-labelledby="security-heading">
        <div class="section-heading">
            <div>
                <h2 id="security-heading">Security center</h2>
                <p>Security information supported by the current application data.</p>
            </div>
        </div>
        <div class="security-grid">
            <article class="security-card">
                <span class="security-indicator good" aria-hidden="true"></span>
                <div>
                    <strong>Super Admin sign-in protection</strong>
                    <p>Failed sign-in attempts are rate-limited to five per minute.</p>
                </div>
            </article>
            <article class="security-card">
                <span class="security-indicator neutral" aria-hidden="true"></span>
                <div>
                    <strong>Failed sign-in history</strong>
                    <p>Not stored. The current system has no persistent failed-login log.</p>
                </div>
            </article>
            <article class="security-card">
                <span class="security-indicator neutral" aria-hidden="true"></span>
                <div>
                    <strong>Last successful sign-in</strong>
                    <p>
                        {{ $lastSuccessfulLogin?->format('M j, Y g:i A') ?? 'No successful sign-in recorded' }}
                    </p>
                </div>
            </article>
        </div>
    </section>

    <section class="section-block" aria-labelledby="upcoming-heading">
        <div class="section-heading">
            <div>
                <h2 id="upcoming-heading">Administration modules</h2>
                <p>These modules are planned and are not available yet.</p>
            </div>
        </div>
        <div class="placeholder-grid">
            <article class="placeholder-card">
                <strong>Security Center</strong>
                <span>Additional security management tools are coming soon.</span>
            </article>
            <article class="placeholder-card">
                <strong>Activity Logs</strong>
                <span>Search and export tools for system activity are coming soon.</span>
            </article>
            <article class="placeholder-card">
                <strong>Backup Management</strong>
                <span>Backup management is coming soon.</span>
            </article>
            <article class="placeholder-card">
                <strong>System Settings</strong>
                <span>System settings management is coming soon.</span>
            </article>
        </div>
    </section>
@endsection
