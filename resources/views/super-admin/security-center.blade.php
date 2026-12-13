@extends('super-admin.layouts.app')

@section('title', 'Security Center')
@section('section', 'Security monitoring')
@section('heading', 'Security Center')
@section('subheading', 'Review authentication activity and account security events.')

@section('content')
    <style>
        .security-center { display: grid; gap: 22px; }
        .security-center .security-overview { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
        .security-center .security-stat { padding: 16px; border: 1px solid #e4eae6; border-radius: 12px; background: #fff; }
        .security-center .security-stat span { display: block; color: #788780; font-size: 11px; font-weight: 600; }
        .security-center .security-stat strong { display: block; margin-top: 8px; color: #1b302a; font-size: 23px; }
        .security-center .security-stat small { color: #788780; font-size: 10px; }
        .security-center .security-panel { padding: 18px; border: 1px solid #e4eae6; border-radius: 12px; background: #fff; }
        .security-center .security-panel h2 { margin: 0; font-size: 15px; }
        .security-center .security-panel > p { margin: 4px 0 14px; color: #788780; font-size: 11px; }
        .security-center .security-filters { display: grid; grid-template-columns: repeat(5, minmax(125px, 1fr)) auto auto; align-items: end; gap: 9px; }
        .security-center .filter-field { display: grid; gap: 5px; min-width: 0; }
        .security-center .filter-field label { color: #42564d; font-size: 10px; font-weight: 700; }
        .security-center .filter-field input, .security-center .filter-field select { width: 100%; min-height: 39px; padding: 8px 10px; border: 1px solid #d5dfd9; border-radius: 8px; color: #1b302a; background: #fff; font: inherit; font-size: 11px; }
        .security-center .filter-error { color: #a33b3b; font-size: 10px; }
        .security-center .security-toolbar { display: flex; justify-content: flex-end; gap: 8px; }
        .security-center .security-table-wrap { overflow-x: auto; border: 1px solid #e4eae6; border-radius: 10px; }
        .security-center .security-table { width: 100%; border-collapse: collapse; text-align: left; }
        .security-center .security-table th, .security-center .security-table td { padding: 11px 12px; border-bottom: 1px solid #edf1ee; font-size: 10px; vertical-align: top; }
        .security-center .security-table th { color: #788780; background: #fafcfb; font-weight: 700; white-space: nowrap; }
        .security-center .security-table tbody tr:last-child td { border-bottom: 0; }
        .security-center .security-table td { overflow-wrap: anywhere; }
        .security-center .security-empty { padding: 22px; color: #788780; text-align: center; }
        .security-center .security-table time { white-space: nowrap; }
        .security-center .security-type { display: inline-flex; padding: 4px 7px; border-radius: 999px; color: #315d49; background: #e7f1ea; font-size: 9px; font-weight: 700; white-space: nowrap; }
        .security-center .security-repeat-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 13px; margin-bottom: 15px; }
        .security-center .security-repeat h3 { margin: 0 0 9px; font-size: 12px; }
        .security-center .security-repeat-list { display: grid; gap: 7px; }
        .security-center .security-repeat-item { display: flex; justify-content: space-between; gap: 10px; padding: 9px 10px; border: 1px solid #edf1ee; border-radius: 8px; font-size: 10px; }
        .security-center .security-repeat-item strong { overflow-wrap: anywhere; }
        .security-center .security-repeat-item span { flex: none; color: #788780; }
        .security-center .security-notice { padding: 12px 14px; border: 1px solid #eadcae; border-radius: 9px; color: #6a5421; background: #fff9e8; font-size: 11px; }
        @media (max-width: 950px) { .security-center .security-filters { grid-template-columns: repeat(3, minmax(130px, 1fr)); } }
        @media (max-width: 720px) { .security-center .security-overview { grid-template-columns: repeat(2, minmax(0, 1fr)); } .security-center .security-repeat-grid { grid-template-columns: 1fr; } }
        @media (max-width: 520px) { .security-center .security-filters { grid-template-columns: 1fr; } .security-center .security-toolbar { justify-content: flex-start; } }
    </style>

    <div class="security-center">
        @if ($migrationNotice)
            <div class="security-notice" role="status">{{ $migrationNotice }}</div>
        @endif

        <section class="security-overview" aria-label="Security overview">
            <article class="security-stat">
                <span>Total successful logins</span>
                <strong>{{ $overview['successful_logins'] ?? 'Unavailable' }}</strong>
                <small>Recorded authentication events</small>
            </article>
            <article class="security-stat">
                <span>Total failed login attempts</span>
                <strong>{{ $overview['failed_logins'] ?? 'Unavailable' }}</strong>
                <small>Includes rate-limited login submissions</small>
            </article>
            <article class="security-stat">
                <span>Recent logout events</span>
                <strong>{{ $overview['recent_logouts'] ?? 'Unavailable' }}</strong>
                <small>Last 30 days</small>
            </article>
            <article class="security-stat">
                <span>Recent security events</span>
                <strong>{{ $overview['recent_security_events'] ?? 'Unavailable' }}</strong>
                <small>Authentication and administrator account events, last 30 days</small>
            </article>
        </section>

        <section class="security-panel" aria-labelledby="security-filter-heading">
            <h2 id="security-filter-heading">Filter security activity</h2>
            <p>Filters apply to all activity tables and are retained while paging.</p>
            <form class="security-filters" method="GET" action="{{ route('super-admin.security-center') }}">
                <div class="filter-field">
                    <label for="security-username">Username</label>
                    <input id="security-username" type="search" name="username" maxlength="50" value="{{ $filters['username'] ?? '' }}" autocomplete="off">
                    @error('username') <span class="filter-error">{{ $message }}</span> @enderror
                </div>
                <div class="filter-field">
                    <label for="security-account-type">Account type</label>
                    <select id="security-account-type" name="account_type">
                        <option value="">All account types</option>
                        <option value="super_admin" @selected(($filters['account_type'] ?? '') === 'super_admin')>Super Admin</option>
                        <option value="market_administrator" @selected(($filters['account_type'] ?? '') === 'market_administrator')>Market Administrator</option>
                    </select>
                    @error('account_type') <span class="filter-error">{{ $message }}</span> @enderror
                </div>
                <div class="filter-field">
                    <label for="security-event-type">Event type</label>
                    <select id="security-event-type" name="event_type">
                        <option value="">All security events</option>
                        <option value="login" @selected(($filters['event_type'] ?? '') === 'login')>Successful Login</option>
                        <option value="failed_login" @selected(($filters['event_type'] ?? '') === 'failed_login')>Failed Login</option>
                        <option value="logout" @selected(($filters['event_type'] ?? '') === 'logout')>Logout</option>
                        <option value="created" @selected(($filters['event_type'] ?? '') === 'created')>Administrator Created</option>
                        <option value="updated" @selected(($filters['event_type'] ?? '') === 'updated')>Administrator Profile Updated</option>
                        <option value="activated" @selected(($filters['event_type'] ?? '') === 'activated')>Administrator Activated</option>
                        <option value="deactivated" @selected(($filters['event_type'] ?? '') === 'deactivated')>Administrator Deactivated</option>
                        <option value="password_reset" @selected(($filters['event_type'] ?? '') === 'password_reset')>Administrator Password Reset</option>
                    </select>
                    @error('event_type') <span class="filter-error">{{ $message }}</span> @enderror
                </div>
                <div class="filter-field">
                    <label for="security-date-from">From</label>
                    <input id="security-date-from" type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}">
                    @error('date_from') <span class="filter-error">{{ $message }}</span> @enderror
                </div>
                <div class="filter-field">
                    <label for="security-date-to">To</label>
                    <input id="security-date-to" type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}">
                    @error('date_to') <span class="filter-error">{{ $message }}</span> @enderror
                </div>
                <div class="security-toolbar">
                    <button class="button" type="submit">Apply filters</button>
                    <a class="button secondary" href="{{ route('super-admin.security-center') }}">Clear</a>
                </div>
            </form>
        </section>

        <section class="security-panel" aria-labelledby="login-activity-heading">
            <h2 id="login-activity-heading">Login Activity</h2>
            <p>Successful sign-ins and sign-outs by Super Admins and Market Administrators.</p>
            <div class="security-table-wrap">
                <table class="security-table">
                    <thead>
                        <tr>
                            <th scope="col">Account type</th>
                            <th scope="col">Username</th>
                            <th scope="col">Event</th>
                            <th scope="col">IP address</th>
                            <th scope="col">Browser / user agent</th>
                            <th scope="col">Date and time</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($loginActivity as $event)
                            <tr>
                                <td><span class="security-type">{{ $event['account_type'] }}</span></td>
                                <td>{{ $event['username'] }}</td>
                                <td>{{ $event['event_type'] }}</td>
                                <td>{{ $event['ip_address'] }}</td>
                                <td>{{ $event['user_agent'] }}</td>
                                <td><time>{{ $event['occurred_at']?->format('M j, Y g:i:s A') ?? 'Unavailable' }}</time></td>
                            </tr>
                        @empty
                            <tr><td class="security-empty" colspan="6">{{ $trackingAvailable ? 'No matching login activity.' : 'Login activity is unavailable until the migration is applied.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $loginActivity->links('vendor.pagination.stallspace', [
                'recordLabel' => 'login activity records',
                'ariaLabel' => 'Login activity pages',
            ]) }}
        </section>

        <section class="security-panel" aria-labelledby="failed-logins-heading">
            <h2 id="failed-logins-heading">Failed Login Attempts</h2>
            <p>Repeated IP addresses and usernames are listed for review. No automatic account lockout or IP blocking is performed here.</p>

            @if ($trackingAvailable)
                <div class="security-repeat-grid">
                    <div class="security-repeat">
                        <h3>Repeated IP addresses</h3>
                        <div class="security-repeat-list">
                            @forelse ($repeatedIps as $repeat)
                                <div class="security-repeat-item"><strong>{{ $repeat->ip_address }}</strong><span>{{ $repeat->attempts }} attempts</span></div>
                            @empty
                                <div class="security-empty">No repeated IP addresses in the matching results.</div>
                            @endforelse
                        </div>
                    </div>
                    <div class="security-repeat">
                        <h3>Repeated usernames</h3>
                        <div class="security-repeat-list">
                            @forelse ($repeatedUsernames as $repeat)
                                <div class="security-repeat-item"><strong>{{ $repeat->username }}</strong><span>{{ $repeat->attempts }} attempts</span></div>
                            @empty
                                <div class="security-empty">No repeated usernames in the matching results.</div>
                            @endforelse
                        </div>
                    </div>
                </div>
            @endif

            <div class="security-table-wrap">
                <table class="security-table">
                    <thead>
                        <tr>
                            <th scope="col">Username attempted</th>
                            <th scope="col">Account type</th>
                            <th scope="col">IP address</th>
                            <th scope="col">Browser / user agent</th>
                            <th scope="col">Date and time</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($failedAttempts as $event)
                            <tr>
                                <td>{{ $event['username'] }}</td>
                                <td><span class="security-type">{{ $event['account_type'] }}</span></td>
                                <td>{{ $event['ip_address'] }}</td>
                                <td>{{ $event['user_agent'] }}</td>
                                <td><time>{{ $event['occurred_at']?->format('M j, Y g:i:s A') ?? 'Unavailable' }}</time></td>
                            </tr>
                        @empty
                            <tr><td class="security-empty" colspan="5">{{ $trackingAvailable ? 'No matching failed login attempts.' : 'Failed login monitoring is unavailable until the migration is applied.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $failedAttempts->links('vendor.pagination.stallspace', [
                'recordLabel' => 'failed login attempts',
                'ariaLabel' => 'Failed login pages',
            ]) }}
        </section>

        <section class="security-panel" aria-labelledby="security-events-heading">
            <h2 id="security-events-heading">Security Events</h2>
            <p>Authentication events and recorded administrator account creation, profile changes, activation, deactivation, and password resets.</p>
            <div class="security-table-wrap">
                <table class="security-table">
                    <thead>
                        <tr>
                            <th scope="col">Date and time</th>
                            <th scope="col">Event</th>
                            <th scope="col">Actor type</th>
                            <th scope="col">Account username</th>
                            <th scope="col">Actor</th>
                            <th scope="col">IP address</th>
                            <th scope="col">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($securityEvents as $event)
                            <tr>
                                <td><time>{{ $event['occurred_at']?->format('M j, Y g:i:s A') ?? 'Unavailable' }}</time></td>
                                <td>{{ $event['event_type'] }}</td>
                                <td><span class="security-type">{{ $event['account_type'] }}</span></td>
                                <td>{{ $event['username'] }}</td>
                                <td>{{ $event['actor'] }}</td>
                                <td>{{ $event['ip_address'] }}</td>
                                <td>{{ $event['description'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="security-empty" colspan="7">{{ $trackingAvailable ? 'No matching security events.' : 'Security events are unavailable until the migration is applied.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $securityEvents->links('vendor.pagination.stallspace', [
                'recordLabel' => 'security events',
                'ariaLabel' => 'Security event pages',
            ]) }}
        </section>
    </div>
@endsection
