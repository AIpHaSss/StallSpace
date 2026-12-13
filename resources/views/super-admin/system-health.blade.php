@extends('super-admin.layouts.app')

@section('title', 'System Health')
@section('section', 'System monitoring')
@section('heading', 'System Health')
@section('subheading', 'Read-only checks for the current StallSpace application instance.')

@section('content')
    @php
        $statusClasses = [
            'Operational' => 'operational',
            'Warning' => 'warning',
            'Critical' => 'critical',
            'Unavailable' => 'unavailable',
            'Unknown' => 'unknown',
            'Available' => 'operational',
            'Complete' => 'operational',
            'Established' => 'operational',
            'Insufficient' => 'unknown',
            'Not applicable' => 'unknown',
            'Unsupported driver' => 'unknown',
        ];
        $queue = $health['queue'];
        $databaseQueue = $queue['database_queue'];
        $workers = $queue['workers'];
        $failedJobs = $queue['failed_jobs'];
        $scheduler = $health['scheduler'];
        $baseline = $scheduler['monitoring_baseline'];
        $queueMetricFallback = match ($databaseQueue['status']) {
            'Unknown' => 'Unknown',
            'Not applicable' => 'Not applicable',
            default => 'Unavailable',
        };
        $workerMetricFallback = str_starts_with($workers['worker_status'] ?? '', 'Not applicable')
            ? 'Not applicable'
            : match ($workers['status']) {
                'Unknown' => 'Unknown',
                'Not applicable' => 'Not applicable',
                default => 'Unavailable',
            };
        $failedJobMetricFallback = match ($failedJobs['state']) {
            'Unsupported driver' => 'Unsupported driver',
            'Unavailable' => 'Unavailable',
            default => $failedJobs['status'] === 'Unknown' ? 'Unknown' : 'Unavailable',
        };
        $schedulerMetricFallback = match ($baseline['status']) {
            'Insufficient' => 'Insufficient history',
            'Unavailable' => 'Unavailable',
            default => 'Unknown',
        };
        $formatCount = static fn ($value, string $fallback): string => is_numeric($value)
            ? number_format((int) $value)
            : $fallback;
        $formatTimestamp = static fn ($value, string $fallback = 'Unavailable'): string => $value instanceof \DateTimeInterface
            ? $value->format('M j, Y g:i:s A')
            : $fallback;
        $formatSlotOutcome = static fn ($value): string => $value === 'insufficient_history'
            ? 'Insufficient history'
            : ucfirst(str_replace('_', ' ', (string) ($value ?? 'Unknown')));
        $backendStatus = match ($databaseQueue['status']) {
            'Operational', 'Warning' => 'Available',
            'Unavailable' => 'Unavailable',
            'Unknown' => 'Unknown',
            default => 'Not applicable',
        };
        $tickEvidenceFallback = $scheduler['latest_tick']['status'] === 'Unknown' ? 'Unknown' : 'Unavailable';
        $tickStoppedFallback = $scheduler['latest_tick']['status'] === 'Unknown' ? 'Unknown' : 'Not recorded';
        $exactQueueList = is_bool($databaseQueue['configured_queue_list_complete'] ?? null)
            ? ($databaseQueue['configured_queue_list_complete'] ? 'Yes' : 'No')
            : 'Unknown';
        $oldestReadyAge = is_numeric($databaseQueue['oldest_ready_job_age_seconds'] ?? null)
            ? number_format((int) $databaseQueue['oldest_ready_job_age_seconds']).' seconds'
            : (($databaseQueue['ready_jobs'] ?? null) === 0 ? 'No ready jobs' : $queueMetricFallback);
    @endphp

    <div class="health-toolbar">
        <p>Last checked: <strong>{{ $health['checked_at']->format('M j, Y g:i:s A') }}</strong></p>
        <form method="GET" action="{{ route('super-admin.system-health') }}" data-loading>
            <button class="button" type="submit" data-loading-label="Refreshing...">Refresh checks</button>
        </form>
    </div>

    <section class="health-summary panel" aria-labelledby="overall-status-heading">
        <div>
            <span class="health-eyebrow">Overall System Status</span>
            <h2 id="overall-status-heading">
                <span class="health-status {{ $statusClasses[$health['overall_status']] ?? 'unknown' }}">
                    {{ $health['overall_status'] }}
                </span>
            </h2>
            <p>
                @if ($health['overall_status'] === 'Operational')
                    Database, storage, cache, queue, and scheduler checks are operational.
                @elseif ($health['overall_status'] === 'Critical')
                    A critical database, storage, queue backend or backlog, or scheduler check needs attention.
                @else
                    One or more checks are Warning, Unknown, or Unavailable, or maintenance mode is enabled.
                @endif
            </p>
        </div>
        <span class="health-check-time">
            Last successful database check:
            <strong>{{ $health['database']['last_successful_check']?->format('M j, Y g:i:s A') ?? 'None in this check' }}</strong>
        </span>
    </section>

    <section class="health-section" aria-labelledby="application-info-heading">
        <div class="section-heading">
            <div>
                <h2 id="application-info-heading">Application Information</h2>
                <p>Framework and runtime configuration; secrets are not displayed.</p>
            </div>
        </div>
        <div class="health-card-grid">
            <article class="health-card"><span>Application name</span><strong>{{ $health['application']['name'] }}</strong></article>
            <article class="health-card"><span>Laravel version</span><strong>{{ $health['application']['laravel_version'] }}</strong></article>
            <article class="health-card"><span>PHP version</span><strong>{{ $health['server']['php_version'] }}</strong></article>
            <article class="health-card"><span>Environment</span><strong>{{ $health['application']['environment'] }}</strong></article>
            <article class="health-card">
                <span>Maintenance mode</span>
                <strong>
                    <span class="health-status {{ $health['application']['maintenance_mode'] ? 'warning' : 'operational' }}">
                        {{ $health['application']['maintenance_mode'] ? 'Enabled' : 'Disabled' }}
                    </span>
                </strong>
            </article>
            <article class="health-card"><span>Application timezone</span><strong>{{ $health['application']['timezone'] }}</strong></article>
        </div>
    </section>

    <section class="health-section" aria-labelledby="database-health-heading">
        <div class="section-heading">
            <div>
                <h2 id="database-health-heading">Database</h2>
                <p>Connection checked with a lightweight read-only query.</p>
            </div>
            <span class="health-status {{ $statusClasses[$health['database']['status']] ?? 'unknown' }}">
                {{ $health['database']['status'] }}
            </span>
        </div>
        <div class="health-card-grid">
            <article class="health-card"><span>Connection status</span><strong>{{ $health['database']['status'] }}</strong></article>
            <article class="health-card"><span>Database driver</span><strong>{{ $health['database']['driver'] }}</strong></article>
            <article class="health-card"><span>Database name</span><strong>{{ $health['database']['database_name'] }}</strong></article>
            <article class="health-card">
                <span>Response time</span>
                <strong>{{ $health['database']['response_time_ms'] !== null ? number_format($health['database']['response_time_ms'], 2).' ms' : 'Unavailable' }}</strong>
            </article>
            <article class="health-card">
                <span>Last successful check</span>
                <strong>{{ $health['database']['last_successful_check']?->format('M j, Y g:i:s A') ?? 'None in this check' }}</strong>
            </article>
        </div>
        <p class="health-note">{{ $health['database']['message'] }}</p>
    </section>

    <section class="health-section" aria-labelledby="storage-health-heading">
        <div class="section-heading">
            <div>
                <h2 id="storage-health-heading">Storage</h2>
                <p>The configured default disk is actively checked; other disks are listed without network probes.</p>
            </div>
            <span class="health-status {{ $statusClasses[$health['storage']['status']] ?? 'unknown' }}">
                {{ $health['storage']['status'] }}
            </span>
        </div>
        <div class="health-card-grid">
            <article class="health-card"><span>Default disk</span><strong>{{ $health['storage']['default_disk'] }}</strong></article>
            <article class="health-card"><span>Storage driver</span><strong>{{ $health['storage']['driver'] }}</strong></article>
            <article class="health-card">
                <span>Accessibility</span>
                <strong>{{ $health['storage']['accessible'] ? 'Available' : 'Unavailable' }}</strong>
            </article>
            <article class="health-card">
                <span>Read/write availability</span>
                <strong>{{ $health['storage']['read_write_available'] ? 'Available' : 'Unavailable' }}</strong>
            </article>
            <article class="health-card">
                <span>Filesystem capacity</span>
                <strong>{{ $health['storage']['capacity_total'] ?? 'Unavailable' }}</strong>
            </article>
            <article class="health-card">
                <span>Filesystem free space</span>
                <strong>{{ $health['storage']['capacity_free'] ?? 'Unavailable' }}</strong>
            </article>
        </div>
        <p class="health-note">{{ $health['storage']['message'] }}</p>
        <div class="health-subsection">
            <h3>Configured disks</h3>
            <div class="disk-list">
                @forelse ($health['storage']['configured_disks'] as $disk)
                    <div class="disk-item">
                        <strong>{{ $disk['name'] }}</strong>
                        <span>{{ $disk['driver'] }}</span>
                        <span>{{ $disk['default'] ? 'Default disk · probed' : 'Configured · not probed' }}</span>
                    </div>
                @empty
                    <div class="empty-panel">No filesystem disks are configured.</div>
                @endforelse
            </div>
        </div>
    </section>

    <section class="health-section" aria-labelledby="cache-queue-heading">
        <div class="section-heading">
            <div>
                <h2 id="cache-queue-heading">Cache and Queue</h2>
                <p>Cache is checked with a read-only lookup. Queue workers are not inferred from configuration.</p>
            </div>
        </div>
        <div class="health-card-grid two-columns">
            <article class="health-card health-detail-card">
                <div class="health-detail-heading">
                    <h3>Cache</h3>
                    <span class="health-status {{ $statusClasses[$health['cache']['status']] ?? 'unknown' }}">
                        {{ $health['cache']['status'] }}
                    </span>
                </div>
                <dl>
                    <div><dt>Configured driver</dt><dd>{{ $health['cache']['driver'] }}</dd></div>
                    <div><dt>Accessibility</dt><dd>{{ $health['cache']['accessible'] ? 'Available' : 'Unavailable' }}</dd></div>
                </dl>
                <p class="health-note">{{ $health['cache']['message'] }}</p>
            </article>
            <article class="health-card health-detail-card">
                <div class="health-detail-heading">
                    <h3>Queue</h3>
                    <span class="health-status {{ $statusClasses[$queue['status']] ?? 'unknown' }}">
                        {{ $queue['status'] }}
                    </span>
                </div>
                <dl>
                    <div><dt>Connection</dt><dd>{{ $queue['connection'] !== '' ? $queue['connection'] : 'Unavailable' }}</dd></div>
                    <div><dt>Backend driver</dt><dd>{{ $queue['driver'] }}</dd></div>
                    <div>
                        <dt>Database queue backend</dt>
                        <dd><span class="health-status {{ $statusClasses[$backendStatus] ?? 'unknown' }}">{{ $backendStatus }}</span></dd>
                    </div>
                    <div>
                        <dt>Database queue metric status</dt>
                        <dd><span class="health-status {{ $statusClasses[$databaseQueue['status']] ?? 'unknown' }}">{{ $databaseQueue['status'] }}</span></dd>
                    </div>
                    <div>
                        <dt>Queue scope completeness</dt>
                        <dd><span class="health-status {{ $statusClasses[$databaseQueue['queue_scope_completeness']] ?? 'unknown' }}">{{ $databaseQueue['queue_scope_completeness'] }}</span></dd>
                    </div>
                    <div><dt>Measured scope size</dt><dd>{{ $formatCount($databaseQueue['queue_scope_count'], $queueMetricFallback) }}</dd></div>
                    <div><dt>Configured queue count</dt><dd>{{ $formatCount($databaseQueue['configured_queue_count'], $queueMetricFallback) }}</dd></div>
                    <div><dt>Fresh supplemental queues</dt><dd>{{ $formatCount($databaseQueue['fresh_supplemental_queue_count'], $queueMetricFallback) }}</dd></div>
                    <div><dt>Scope source</dt><dd>{{ ucfirst(str_replace('_', ' ', (string) $databaseQueue['queue_scope_source'])) }}</dd></div>
                    <div><dt>Configured queue list can be measured exactly</dt><dd>{{ $exactQueueList }}</dd></div>
                </dl>
                <p class="health-note">{{ $queue['message'] }}</p>
                @if ($databaseQueue['status'] === 'Unknown')
                    <p class="health-note">Queue measurement or scope is Unknown; this does not by itself mean the database queue backend has failed.</p>
                @elseif ($databaseQueue['status'] === 'Warning')
                    <p class="health-note">The database queue backend was readable, but queue-scope completeness needs attention.</p>
                @elseif ($databaseQueue['status'] === 'Unavailable')
                    <p class="health-note">Database queue metrics are unavailable; no backlog counts are reported.</p>
                @endif
                @if ($databaseQueue['message'])
                    <p class="health-note">{{ $databaseQueue['message'] }}</p>
                @endif
            </article>
        </div>
        <div class="health-card-grid">
            <article class="health-card"><span>Ready jobs</span><strong>{{ $formatCount($databaseQueue['ready_jobs'], $queueMetricFallback) }}</strong></article>
            <article class="health-card"><span>Delayed jobs</span><strong>{{ $formatCount($databaseQueue['delayed_jobs'], $queueMetricFallback) }}</strong></article>
            <article class="health-card"><span>Reserved jobs</span><strong>{{ $formatCount($databaseQueue['reserved_jobs'], $queueMetricFallback) }}</strong></article>
            <article class="health-card"><span>Stale reservations</span><strong>{{ $formatCount($databaseQueue['stale_reservations'], $queueMetricFallback) }}</strong></article>
            <article class="health-card"><span>Oldest ready-job age</span><strong>{{ $oldestReadyAge }}</strong></article>
            <article class="health-card"><span>Retry after</span><strong>{{ is_numeric($databaseQueue['retry_after_seconds']) ? number_format((int) $databaseQueue['retry_after_seconds']).' seconds' : $queueMetricFallback }}</strong></article>
        </div>
        <div class="health-card-grid two-columns">
            <article class="health-card health-detail-card">
                <div class="health-detail-heading">
                    <h3>Worker heartbeats</h3>
                    <span class="health-status {{ $statusClasses[$workers['status']] ?? 'unknown' }}">{{ $workers['status'] }}</span>
                </div>
                <p>{{ $workers['worker_status'] }}</p>
                <dl>
                    <div><dt>Fresh workers</dt><dd>{{ $formatCount($workers['fresh_count'] ?? null, $workerMetricFallback) }}</dd></div>
                    <div><dt>Stale, unconfirmed workers</dt><dd>{{ $formatCount($workers['stale_unconfirmed_count'] ?? null, $workerMetricFallback) }}</dd></div>
                    <div><dt>Unbounded workers</dt><dd>{{ $formatCount($workers['unbounded_count'] ?? null, $workerMetricFallback) }}</dd></div>
                    <div><dt>Ambiguous metadata</dt><dd>{{ $formatCount($workers['ambiguous_queue_metadata_count'] ?? null, $workerMetricFallback) }}</dd></div>
                    <div><dt>Incomplete scope evidence</dt><dd>{{ $formatCount($workers['incomplete_scope_worker_count'] ?? null, $workerMetricFallback) }}</dd></div>
                    <div><dt>Stale scope evidence</dt><dd>{{ $formatCount($workers['stale_unconfirmed_scope_worker_count'] ?? null, $workerMetricFallback) }}</dd></div>
                    <div><dt>Gracefully stopped workers</dt><dd>{{ $formatCount($workers['stopped_worker_count'] ?? null, $workerMetricFallback) }}</dd></div>
                    <div><dt>Latest matching heartbeat</dt><dd>{{ $formatTimestamp($workers['latest_heartbeat_at'] ?? null, $workers['status'] === 'Unknown' ? 'Unknown' : 'None recorded') }}</dd></div>
                </dl>
                @if ($workers['message'])
                    <p class="health-note">{{ $workers['message'] }}</p>
                @endif
            </article>
            <article class="health-card health-detail-card">
                <div class="health-detail-heading">
                    <h3>Failed jobs</h3>
                    <span class="health-status {{ $statusClasses[$failedJobs['status']] ?? 'unknown' }}">{{ $failedJobs['status'] }}</span>
                </div>
                <dl>
                    <div><dt>Visibility state</dt><dd><span class="health-status {{ $statusClasses[$failedJobs['state']] ?? 'unknown' }}">{{ $failedJobs['state'] }}</span></dd></div>
                    <div><dt>Failed in the last 24 hours</dt><dd>{{ $formatCount($failedJobs['last_24_hours'], $failedJobMetricFallback) }}</dd></div>
                    <div><dt>Failed in the last 7 days</dt><dd>{{ $formatCount($failedJobs['last_7_days'], $failedJobMetricFallback) }}</dd></div>
                </dl>
                @if ($failedJobs['message'])
                    <p class="health-note">{{ $failedJobs['message'] }}</p>
                @endif
            </article>
        </div>
        @if ($databaseQueue['backlog_status'] !== 'Not applicable')
            <p class="health-note">
                Backlog status:
                <span class="health-status {{ $statusClasses[$databaseQueue['backlog_status']] ?? 'unknown' }}">{{ $databaseQueue['backlog_status'] }}</span>
            </p>
        @endif
    </section>

    <section class="health-section" aria-labelledby="scheduler-health-heading">
        <div class="section-heading">
            <div>
                <h2 id="scheduler-health-heading">Scheduler</h2>
                <p>Scheduled task evidence and expected-slot monitoring.</p>
            </div>
            <span class="health-status {{ $statusClasses[$scheduler['status']] ?? 'unknown' }}">{{ $scheduler['status'] }}</span>
        </div>
        <div class="health-card-grid two-columns">
            <article class="health-card health-detail-card">
                <div class="health-detail-heading">
                    <h3>Latest schedule:run tick</h3>
                    <span class="health-status {{ $statusClasses[$scheduler['latest_tick']['status']] ?? 'unknown' }}">{{ $scheduler['latest_tick']['status'] }}</span>
                </div>
                <dl>
                    <div><dt>Tick freshness</dt><dd>{{ $scheduler['latest_tick']['freshness'] }}</dd></div>
                    <div><dt>Tick age</dt><dd>{{ $formatCount($scheduler['latest_tick']['age_seconds'], $scheduler['latest_tick']['status'] === 'Unknown' ? 'Unknown' : 'Unavailable') }}{{ is_numeric($scheduler['latest_tick']['age_seconds']) ? ' seconds' : '' }}</dd></div>
                    <div><dt>Freshness threshold</dt><dd>120 seconds</dd></div>
                    <div><dt>Tick state</dt><dd>{{ $scheduler['latest_tick']['state'] }}</dd></div>
                    <div><dt>Started at</dt><dd>{{ $formatTimestamp($scheduler['latest_tick']['started_at'], $tickEvidenceFallback) }}</dd></div>
                    <div><dt>Heartbeat at</dt><dd>{{ $formatTimestamp($scheduler['latest_tick']['heartbeat_at'], $tickEvidenceFallback) }}</dd></div>
                    <div><dt>Stopped at</dt><dd>{{ $formatTimestamp($scheduler['latest_tick']['stopped_at'], $tickStoppedFallback) }}</dd></div>
                </dl>
                @if ($scheduler['latest_tick']['message'])
                    <p class="health-note">{{ $scheduler['latest_tick']['message'] }}</p>
                @endif
                <p class="health-note"><strong>A recent <code>schedule:run</code> tick confirms scheduler execution evidence only. It does not establish that the parent <code>schedule:work</code> process is continuously running.</strong></p>
            </article>
            <article class="health-card health-detail-card">
                <div class="health-detail-heading">
                    <h3>Monitoring baseline</h3>
                    <span class="health-status {{ $statusClasses[$baseline['status']] ?? 'unknown' }}">{{ $baseline['status'] }}</span>
                </div>
                <dl>
                    <div><dt>Baseline observed at</dt><dd>{{ $formatTimestamp($baseline['observed_at'], $baseline['status'] === 'Insufficient' ? 'Insufficient history' : 'Unavailable') }}</dd></div>
                    <div><dt>Warning missed slots</dt><dd>{{ $formatCount($scheduler['missed_slots_warning_count'], $schedulerMetricFallback) }}</dd></div>
                    <div><dt>Critical missed slots</dt><dd>{{ $formatCount($scheduler['missed_slots_critical_count'], $schedulerMetricFallback) }}</dd></div>
                    <div><dt>Unresolved running executions</dt><dd>{{ $formatCount($scheduler['unresolved_running_count'], $schedulerMetricFallback) }}</dd></div>
                    <div><dt>Overdue unresolved executions</dt><dd>{{ $formatCount($scheduler['overdue_unresolved_count'], $schedulerMetricFallback) }}</dd></div>
                </dl>
                @if ($baseline['message'])
                    <p class="health-note">{{ $baseline['message'] }}</p>
                @endif
            </article>
        </div>

        <div class="health-card-grid">
            @foreach (['success' => 'Successful', 'failure' => 'Failed', 'skipped' => 'Skipped', 'abandoned' => 'Abandoned'] as $outcome => $label)
                <article class="health-card">
                    <span>{{ $label }} in the last 24 hours</span>
                    <strong>{{ $formatCount($scheduler['recent_run_counts'][$outcome], $schedulerMetricFallback) }}</strong>
                </article>
            @endforeach
        </div>

        <div class="health-subsection">
            <h3>Expected schedule slots</h3>
            @if ($scheduler['expected_slots'] === [])
                <div class="empty-panel health-empty">
                    @if ($baseline['status'] === 'Insufficient')
                        Expected-slot comparisons are unavailable until a monitoring baseline exists.
                    @elseif ($baseline['status'] === 'Unavailable')
                        Expected-slot evidence is unavailable.
                    @else
                        No expected schedule slots are available.
                    @endif
                </div>
            @else
                <div class="health-table-wrap">
                    <table class="health-table">
                        <thead>
                            <tr>
                                <th scope="col">Task</th>
                                <th scope="col">Warning slot evidence</th>
                                <th scope="col">Critical slot evidence</th>
                                <th scope="col">Task status</th>
                                <th scope="col">One-server coordination</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($scheduler['expected_slots'] as $taskKey => $slot)
                                <tr>
                                    <td>
                                        <strong>{{ $taskKey }}</strong>
                                        <span class="table-subtext">{{ $formatTimestamp($slot['expected_slot_at']) }}</span>
                                    </td>
                                    <td>
                                        {{ $formatSlotOutcome($slot['warning_slot_status']) }}
                                        <span class="table-subtext">Grace: {{ number_format($slot['warning_grace_seconds']) }} seconds</span>
                                    </td>
                                    <td>
                                        {{ $formatSlotOutcome($slot['critical_slot_status'] ?? 'Not applicable') }}
                                        @if ($slot['critical_slot_at'])
                                            <span class="table-subtext">{{ $formatTimestamp($slot['critical_slot_at']) }} · Grace: {{ number_format($slot['critical_grace_seconds']) }} seconds</span>
                                        @endif
                                    </td>
                                    <td><span class="health-status {{ $statusClasses[$slot['status']] ?? 'unknown' }}">{{ $slot['status'] }}</span></td>
                                    <td>{{ is_bool($slot['on_one_server']) ? ($slot['on_one_server'] ? 'Yes' : 'No') : 'Unknown' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="health-subsection">
            <h3>Latest recorded executions</h3>
            <p>Up to the latest 20 records; outcome counts above cover the last 24 hours.</p>
            @if ($scheduler['recent_executions'] === [])
                <div class="empty-panel health-empty">
                    {{ $baseline['status'] === 'Unavailable' ? 'Execution evidence is unavailable.' : 'No execution records are available.' }}
                </div>
            @else
                <div class="health-table-wrap">
                    <table class="health-table">
                        <thead>
                            <tr>
                                <th scope="col">Task</th>
                                <th scope="col">Scheduled for</th>
                                <th scope="col">Outcome</th>
                                <th scope="col">Started</th>
                                <th scope="col">Completed</th>
                                <th scope="col">Duration</th>
                                <th scope="col">Exit code</th>
                                <th scope="col">Skip reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($scheduler['recent_executions'] as $execution)
                                <tr>
                                    <td>{{ $execution['task_key'] }}</td>
                                    <td>{{ $formatTimestamp($execution['scheduled_for']) }}</td>
                                    <td>{{ ucfirst($execution['outcome']) }}</td>
                                    <td>{{ $formatTimestamp($execution['started_at'], 'Not recorded') }}</td>
                                    <td>{{ $formatTimestamp($execution['completed_at'], 'Not recorded') }}</td>
                                    <td>{{ $formatCount($execution['duration_ms'], 'Not recorded') }}{{ is_numeric($execution['duration_ms']) ? ' ms' : '' }}</td>
                                    <td>{{ $execution['exit_code'] === null ? 'Not recorded' : $execution['exit_code'] }}</td>
                                    <td>{{ $execution['skip_reason'] ?? 'Not recorded' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
        @if ($scheduler['message'])
            <p class="health-note">{{ $scheduler['message'] }}</p>
        @endif
    </section>

    <section class="health-section" aria-labelledby="server-heading">
        <div class="section-heading">
            <div>
                <h2 id="server-heading">Server Information</h2>
                <p>Non-secret runtime details only.</p>
            </div>
        </div>
        <div class="health-card-grid">
            <article class="health-card"><span>PHP version</span><strong>{{ $health['server']['php_version'] }}</strong></article>
            <article class="health-card"><span>Server software</span><strong>{{ $health['server']['software'] }}</strong></article>
            <article class="health-card"><span>PHP memory limit</span><strong>{{ $health['server']['memory_limit'] }}</strong></article>
            <article class="health-card"><span>Maximum execution time</span><strong>{{ $health['server']['max_execution_time'] }} seconds</strong></article>
        </div>
    </section>

    <section class="health-section" aria-labelledby="errors-heading">
        <div class="section-heading">
            <div>
                <h2 id="errors-heading">Error Monitoring</h2>
                <p>Only recent error headers are parsed; full messages, paths, and stack traces are not shown.</p>
            </div>
            <span class="health-status {{ $statusClasses[$health['errors']['status']] ?? 'unknown' }}">
                {{ $health['errors']['status'] }}
            </span>
        </div>
        <div class="health-card-grid">
            <article class="health-card"><span>Configured log channel</span><strong>{{ $health['errors']['channel'] }}</strong></article>
            <article class="health-card"><span>Recent errors in scanned log tail</span><strong>{{ $health['errors']['error_count'] ?? 'Unavailable' }}</strong></article>
            <article class="health-card"><span>Bytes scanned</span><strong>{{ $health['errors']['supported'] && $health['errors']['scanned_bytes'] !== null ? number_format($health['errors']['scanned_bytes']) : 'Unavailable' }}</strong></article>
        </div>
        <p class="health-note">{{ $health['errors']['message'] }}</p>
        @if ($health['errors']['entries'] !== [])
            <div class="health-table-wrap">
                <table class="health-table">
                    <thead>
                        <tr><th scope="col">Occurred</th><th scope="col">Level</th><th scope="col">Sanitized summary</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($health['errors']['entries'] as $entry)
                            <tr>
                                <td>{{ $entry['occurred_at']->format('M j, Y g:i:s A') }}</td>
                                <td><span class="health-status {{ $statusClasses[$entry['level'] === 'ERROR' ? 'Critical' : 'Warning'] }}">{{ $entry['level'] }}</span></td>
                                <td>{{ $entry['summary'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @elseif ($health['errors']['supported'])
            <div class="empty-panel health-empty">No application errors were found in the scanned log tail.</div>
        @else
            <div class="empty-panel health-empty">Recent error details are unavailable for the configured log channel.</div>
        @endif
    </section>

    <section class="health-section" aria-labelledby="backup-heading">
        <div class="section-heading">
            <div>
                <h2 id="backup-heading">Backup Status</h2>
                <p>Backup detection is separate from backup validation.</p>
            </div>
            <span class="health-status {{ $statusClasses[$health['backups']['status']] ?? 'unknown' }}">
                {{ $health['backups']['configured'] ? $health['backups']['status'] : 'Unavailable' }}
            </span>
        </div>
        <div class="health-card-grid">
            <article class="health-card"><span>Backup monitoring</span><strong>{{ $health['backups']['configured'] ? 'Configured' : 'Not configured' }}</strong></article>
            <article class="health-card"><span>Backup directory</span><strong>{{ $health['backups']['directory_accessible'] === null ? 'Not configured' : ($health['backups']['directory_accessible'] ? 'Accessible' : 'Unavailable') }}</strong></article>
            <article class="health-card"><span>Recognized backup files</span><strong>{{ ! $health['backups']['configured'] ? 'Not configured' : ($health['backups']['directory_accessible'] === true && $health['backups']['recognized_files'] !== null ? number_format($health['backups']['recognized_files']) : 'Unavailable') }}</strong></article>
            <article class="health-card"><span>Integrity verification</span><strong>{{ $health['backups']['integrity'] }}</strong></article>
        </div>
        <p class="health-note">{{ $health['backups']['message'] }}</p>
    </section>
@endsection
