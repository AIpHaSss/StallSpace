<?php

namespace Tests\Feature;

use App\Support\SystemHealthMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SystemHealthTest extends TestCase
{
    private int $superAdminId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('super_admins', function (Blueprint $table): void {
            $table->increments('super_admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $this->superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'sam-owner',
            'password_hash' => Hash::make('SuperPassword123!'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('super_admins');

        parent::tearDown();
    }

    public function test_super_admin_can_access_system_health_and_view_actual_runtime_checks(): void
    {
        $diskName = config('filesystems.default');
        $diskConfig = config("filesystems.disks.{$diskName}", []);
        $temporaryFilesBefore = [];

        if (($diskConfig['driver'] ?? null) === 'local' && is_string($diskConfig['root'] ?? null)) {
            $temporaryFilesBefore = glob($diskConfig['root'].'\\.stallspace-system-health-*.tmp') ?: [];
        }

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.system-health'))
            ->assertOk()
            ->assertSeeText('Overall System Status')
            ->assertSeeText('Application Information')
            ->assertSeeText('Database')
            ->assertSeeText('Storage')
            ->assertSeeText('Cache and Queue')
            ->assertSeeText('Scheduler')
            ->assertSeeText('Server Information')
            ->assertSeeText('Error Monitoring')
            ->assertSeeText('Backup Status')
            ->assertSeeText('Refresh checks')
            ->assertSeeText(config('database.connections.'.config('database.default').'.driver'))
            ->assertSeeText(config('cache.stores.'.config('cache.default').'.driver'))
            ->assertSeeText(config('queue.connections.'.config('queue.default').'.driver'))
            ->assertSeeText('Operational')
            ->assertSeeText('Available')
            ->assertSeeText('Worker heartbeats')
            ->assertSeeText('Queue scope completeness')
            ->assertSeeText('Freshness threshold')
            ->assertSeeText('schedule:work');

        if (($diskConfig['driver'] ?? null) === 'local' && is_string($diskConfig['root'] ?? null)) {
            $temporaryFilesAfter = glob($diskConfig['root'].'\\.stallspace-system-health-*.tmp') ?: [];
            $this->assertSame($temporaryFilesBefore, $temporaryFilesAfter);
        }
    }

    public function test_unauthenticated_administrators_and_vendors_cannot_access_system_health(): void
    {
        $this->get(route('super-admin.system-health'))
            ->assertRedirect(route('super-admin.login'));

        $this->withSession(['admin_id' => 123])
            ->get(route('super-admin.system-health'))
            ->assertRedirect(route('super-admin.login'));

        $this->withSession(['vendor_id' => 456])
            ->get(route('super-admin.system-health'))
            ->assertRedirect(route('super-admin.login'));
    }

    public function test_inactive_super_admin_cannot_access_system_health(): void
    {
        DB::table('super_admins')
            ->where('super_admin_id', $this->superAdminId)
            ->update(['is_active' => false]);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.system-health'))
            ->assertRedirect(route('super-admin.login'));
    }

    public function test_database_failures_are_reported_without_exposing_connection_details(): void
    {
        $databasePath = sys_get_temp_dir().'\\stallspace-health-'.Str::uuid().'\\database.sqlite';
        $originalConnection = config('database.default');
        config([
            'database.default' => 'health-invalid',
            'database.connections.health-invalid' => [
                'driver' => 'sqlite',
                'database' => $databasePath,
                'password' => 'health-secret-password',
            ],
            'cache.default' => 'array',
            'cache.stores.array.driver' => 'array',
        ]);

        try {
            $health = app(SystemHealthMonitor::class)->inspect();

            $this->assertSame('Critical', $health['database']['status']);
            $this->assertNull($health['database']['last_successful_check']);
            $this->assertStringNotContainsString('health-secret-password', json_encode($health));
            $this->assertStringNotContainsString($databasePath, json_encode($health));
            $this->assertStringNotContainsString('SQLite', $health['database']['message']);
        } finally {
            config(['database.default' => $originalConnection]);
        }
    }

    public function test_application_secrets_are_not_rendered(): void
    {
        $appKey = (string) config('app.key');
        config([
            'database.connections.sqlite.password' => 'health-secret-database-password',
            'filesystems.disks.s3.secret' => 'health-secret-storage-secret',
            'queue.connections.sqs.secret' => 'health-secret-queue-secret',
        ]);

        $response = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.system-health'))
            ->assertOk();

        $response->assertDontSee('health-secret-database-password')
            ->assertDontSee('health-secret-storage-secret')
            ->assertDontSee('health-secret-queue-secret')
            ->assertDontSee('APP_KEY');

        if ($appKey !== '') {
            $response->assertDontSee($appKey);
        }
    }

    public function test_missing_log_file_is_reported_as_unavailable(): void
    {
        $channel = 'system-health-missing-log';
        config([
            'logging.default' => $channel,
            "logging.channels.{$channel}" => [
                'driver' => 'single',
                'path' => storage_path('framework/testing/missing-system-health-'.Str::uuid().'.log'),
            ],
        ]);

        $health = app(SystemHealthMonitor::class)->inspect();

        $this->assertFalse($health['errors']['supported']);
        $this->assertSame('Unavailable', $health['errors']['status']);
        $this->assertNull($health['errors']['error_count']);
    }

    public function test_log_monitoring_shows_only_sanitized_error_summaries(): void
    {
        $channel = 'system-health-test-log';
        $path = tempnam(sys_get_temp_dir(), 'stallspace-health-');
        $this->assertNotFalse($path);
        file_put_contents(
            (string) $path,
            "[2026-12-08 10:00:00] testing.ERROR: SensitiveNameException: password=health-log-secret vendor=Private Vendor <private@example.test>\n".
                "#0 C:\\\\private\\\\source\\\\VendorController.php(10): trace details\n"
        );

        try {
            config([
                'logging.default' => $channel,
                "logging.channels.{$channel}" => [
                    'driver' => 'single',
                    'path' => (string) $path,
                ],
            ]);

            $this->withSession(['super_admin_id' => $this->superAdminId])
                ->get(route('super-admin.system-health'))
                ->assertOk()
                ->assertSeeText('Application error: SensitiveNameException')
                ->assertSeeText('ERROR')
                ->assertDontSee('health-log-secret')
                ->assertDontSee('Private Vendor')
                ->assertDontSee('private@example.test')
                ->assertDontSee('VendorController.php');
        } finally {
            if (is_file((string) $path)) {
                unlink((string) $path);
            }
        }
    }

    public function test_backup_monitoring_reports_private_storage_status(): void
    {
        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.system-health'))
            ->assertOk()
            ->assertSeeText('Private backup storage')
            ->assertSeeText('Backup Status');
    }

    public function test_refresh_reruns_checks_without_caching_health_output(): void
    {
        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.system-health', ['refresh' => 1]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSeeText('Last checked');
    }

    public function test_system_health_view_renders_queue_and_scheduler_metrics(): void
    {
        $response = $this->renderHealthPage($this->healthPayload());
        $content = $response->assertOk()->getContent();
        $normalizedContent = $this->normalizeMarkup($content);

        foreach ([
            'Queue connection' => '<dt>Connection</dt><dd>database</dd>',
            'Queue backend driver' => '<dt>Backend driver</dt><dd>database</dd>',
            'Database queue backend' => '<dt>Database queue backend</dt><dd><span class="health-status operational">Available</span></dd>',
            'Database queue metric status' => '<dt>Database queue metric status</dt><dd><span class="health-status warning">Warning</span></dd>',
            'Queue scope completeness' => '<dt>Queue scope completeness</dt><dd><span class="health-status unknown">Unknown</span></dd>',
            'Queue scope source' => '<dt>Scope source</dt><dd>Connection configuration and fresh worker heartbeats</dd>',
            'Measured scope size' => '<dt>Measured scope size</dt><dd>5</dd>',
            'Configured queue count' => '<dt>Configured queue count</dt><dd>2</dd>',
            'Fresh supplemental queues' => '<dt>Fresh supplemental queues</dt><dd>3</dd>',
            'Ready jobs' => '<span>Ready jobs</span><strong>17</strong>',
            'Delayed jobs' => '<span>Delayed jobs</span><strong>29</strong>',
            'Reserved jobs' => '<span>Reserved jobs</span><strong>43</strong>',
            'Stale reservations' => '<span>Stale reservations</span><strong>7</strong>',
            'Oldest ready-job age' => '<span>Oldest ready-job age</span><strong>137 seconds</strong>',
            'Retry after' => '<span>Retry after</span><strong>211 seconds</strong>',
            'Fresh workers' => '<dt>Fresh workers</dt><dd>13</dd>',
            'Stale workers' => '<dt>Stale, unconfirmed workers</dt><dd>2</dd>',
            'Ambiguous worker metadata' => '<dt>Ambiguous metadata</dt><dd>4</dd>',
            'Latest worker heartbeat' => '<dt>Latest matching heartbeat</dt><dd>Dec 13, 2026 11:59:45 AM</dd>',
            'Worker freshness explanation' => 'Fresh workers available; other worker heartbeats are unconfirmed',
            'Failed-job visibility' => '<dt>Visibility state</dt><dd><span class="health-status operational">Available</span></dd>',
            'Failed jobs, 24 hours' => '<dt>Failed in the last 24 hours</dt><dd>2</dd>',
            'Failed jobs, 7 days' => '<dt>Failed in the last 7 days</dt><dd>6</dd>',
            'Scheduler tick status' => '<h3>Latest schedule:run tick</h3><span class="health-status operational">Operational</span>',
            'Scheduler tick freshness' => '<dt>Tick freshness</dt><dd>Recent tick evidence</dd>',
            'Scheduler tick age' => '<dt>Tick age</dt><dd>35 seconds</dd>',
            'Scheduler freshness threshold' => '<dt>Freshness threshold</dt><dd>120 seconds</dd>',
            'Scheduler monitoring baseline' => '<h3>Monitoring baseline</h3><span class="health-status operational">Established</span>',
            'Expected slot status' => '<td><span class="health-status warning">Warning</span></td>',
            'Warning slot outcome' => 'Missed',
            'Critical slot outcome' => 'Success',
            'Warning missed slots' => '<dt>Warning missed slots</dt><dd>1</dd>',
            'Critical missed slots' => '<dt>Critical missed slots</dt><dd>0</dd>',
            'Warning slot timestamp' => '<span class="table-subtext">Dec 13, 2026 11:58:00 AM</span>',
            'Critical slot timestamp' => 'Dec 13, 2026 11:55:00 AM · Grace: 300 seconds',
            'Successful run count' => '<span>Successful in the last 24 hours</span><strong>19</strong>',
            'Failed run count' => '<span>Failed in the last 24 hours</span><strong>23</strong>',
            'Skipped run count' => '<span>Skipped in the last 24 hours</span><strong>29</strong>',
            'Abandoned run count' => '<span>Abandoned in the last 24 hours</span><strong>31</strong>',
            'Execution scheduled time' => '<td>Dec 13, 2026 11:59:00 AM</td>',
            'Execution start time' => '<td>Dec 13, 2026 11:59:05 AM</td>',
            'Execution completion time' => '<td>Dec 13, 2026 11:59:07 AM</td>',
            'Execution duration' => '<td>2,000 ms</td>',
            'Unresolved executions' => '<dt>Unresolved running executions</dt><dd>37</dd>',
            'Overdue executions' => '<dt>Overdue unresolved executions</dt><dd>31</dd>',
        ] as $label => $expected) {
            $this->assertStringContainsString(
                $this->normalizeMarkup($expected),
                $normalizedContent,
                $label.' should render its mapped value.'
            );
        }

        $this->assertStringContainsString(
            '<h3>Queue</h3><span class="health-status warning"> Warning </span>',
            $normalizedContent,
            'Overall queue status should remain distinct from nested database queue status.'
        );
        $response->assertSeeText('Overall System Status')
            ->assertSeeText('Expected schedule slots')
            ->assertSeeText('Latest recorded executions')
            ->assertSeeText('rental:process-notification-outbox')
            ->assertSeeText('A recent schedule:run tick confirms scheduler execution evidence only. It does not establish that the parent schedule:work process is continuously running.');
    }

    public function test_insufficient_baseline_preserves_measured_zero_outcomes_and_unknown_missed_counts(): void
    {
        $health = $this->healthPayload();
        $health['scheduler'] = array_replace($health['scheduler'], [
            'status' => 'Unknown',
            'recent_run_counts' => [
                'success' => 0,
                'failure' => 0,
                'skipped' => 0,
                'abandoned' => 0,
            ],
            'unresolved_running_count' => 0,
            'overdue_unresolved_count' => 0,
            'expected_slots' => [],
            'missed_slots_warning_count' => null,
            'missed_slots_critical_count' => null,
            'monitoring_baseline' => [
                'status' => 'Insufficient',
                'observed_at' => null,
                'message' => 'Insufficient monitoring history; missed slots are not evaluated.',
            ],
            'recent_executions' => [],
        ]);

        $response = $this->renderHealthPage($health);
        $content = $response->assertOk()->getContent();
        $normalizedContent = $this->normalizeMarkup($content);

        $this->assertStringContainsString(
            '<h3>Latest schedule:run tick</h3><span class="health-status operational">Operational</span>',
            $normalizedContent
        );
        foreach ([
            '<dt>Tick age</dt><dd>35 seconds</dd>',
            '<span>Successful in the last 24 hours</span><strong>0</strong>',
            '<span>Failed in the last 24 hours</span><strong>0</strong>',
            '<span>Skipped in the last 24 hours</span><strong>0</strong>',
            '<span>Abandoned in the last 24 hours</span><strong>0</strong>',
            '<dt>Unresolved running executions</dt><dd>0</dd>',
            '<dt>Overdue unresolved executions</dt><dd>0</dd>',
            '<dt>Warning missed slots</dt><dd>Insufficient history</dd>',
            '<dt>Critical missed slots</dt><dd>Insufficient history</dd>',
        ] as $expected) {
            $this->assertStringContainsString(
                $this->normalizeMarkup($expected),
                $normalizedContent
            );
        }
        $response->assertSeeText('Insufficient history')
            ->assertSeeText('Expected-slot comparisons are unavailable until a monitoring baseline exists.');
    }

    public function test_unavailable_queue_and_scheduler_measurements_render_as_unknown_or_unavailable(): void
    {
        $health = $this->healthPayload();
        $health['overall_status'] = 'Unknown';
        $health['queue']['status'] = 'Unknown';
        $health['queue']['worker_status'] = 'Unknown (heartbeat metrics unavailable)';
        $health['queue']['database_queue'] = array_replace($health['queue']['database_queue'], [
            'status' => 'Unknown',
            'unsupported_configured_queue_count' => null,
            'queue_scope_source' => 'unavailable',
            'queue_scope_completeness' => 'Unknown',
            'configured_queue_list_complete' => false,
            'queue_scope_count' => null,
            'configured_queue_count' => null,
            'fresh_supplemental_queue_count' => null,
            'stale_unconfirmed_scope_worker_count' => null,
            'incomplete_scope_worker_count' => null,
            'stopped_worker_count' => null,
            'ready_jobs' => null,
            'delayed_jobs' => null,
            'reserved_jobs' => null,
            'stale_reservations' => null,
            'oldest_ready_job_age_seconds' => null,
            'retry_after_seconds' => null,
            'backlog_status' => 'Unknown',
        ]);
        $health['queue']['workers'] = array_replace($health['queue']['workers'], [
            'status' => 'Unknown',
            'worker_status' => 'Unknown (heartbeat metrics unavailable)',
            'matching_worker_count' => null,
            'fresh_count' => null,
            'stale_unconfirmed_count' => null,
            'unbounded_count' => null,
            'ambiguous_queue_metadata_count' => null,
            'incomplete_scope_worker_count' => null,
            'stale_unconfirmed_scope_worker_count' => null,
            'stopped_worker_count' => null,
            'fresh_supplemental_queue_count' => null,
            'queue_scope_completeness' => 'Unknown',
            'configured_queue_list_complete' => null,
            'latest_heartbeat_at' => null,
        ]);
        $health['queue']['failed_jobs'] = [
            'status' => 'Unknown',
            'state' => 'Unsupported driver',
            'last_24_hours' => null,
            'last_7_days' => null,
            'message' => 'Failed-job metrics are not available for the configured failed-job driver.',
        ];
        $health['scheduler'] = array_replace($health['scheduler'], [
            'status' => 'Unknown',
            'recent_run_counts' => [
                'success' => null,
                'failure' => null,
                'skipped' => null,
                'abandoned' => null,
            ],
            'unresolved_running_count' => null,
            'overdue_unresolved_count' => null,
            'expected_slots' => [],
            'missed_slots_warning_count' => null,
            'missed_slots_critical_count' => null,
            'monitoring_baseline' => [
                'status' => 'Unavailable',
                'observed_at' => null,
                'message' => 'Scheduled-task run metrics are unavailable.',
            ],
            'recent_executions' => [],
        ]);
        $health['scheduler']['latest_tick'] = [
            'status' => 'Unknown',
            'started_at' => null,
            'heartbeat_at' => null,
            'stopped_at' => null,
            'age_seconds' => null,
            'state' => 'Unknown',
            'freshness' => 'Unknown',
            'message' => 'Scheduler tick metrics could not be read.',
        ];

        $response = $this->renderHealthPage($health);
        $content = $response->assertOk()->getContent();
        $normalizedContent = $this->normalizeMarkup($content);

        foreach ([
            '<dt>Database queue backend</dt><dd><span class="health-status unknown">Unknown</span></dd>',
            '<dt>Database queue metric status</dt><dd><span class="health-status unknown">Unknown</span></dd>',
            '<dt>Queue scope completeness</dt><dd><span class="health-status unknown">Unknown</span></dd>',
            '<span>Ready jobs</span><strong>Unknown</strong>',
            '<span>Delayed jobs</span><strong>Unknown</strong>',
            '<span>Reserved jobs</span><strong>Unknown</strong>',
            '<span>Stale reservations</span><strong>Unknown</strong>',
            '<span>Oldest ready-job age</span><strong>Unknown</strong>',
            '<span>Retry after</span><strong>Unknown</strong>',
            '<dt>Fresh workers</dt><dd>Unknown</dd>',
            '<dt>Ambiguous metadata</dt><dd>Unknown</dd>',
            '<dt>Failed in the last 24 hours</dt><dd>Unsupported driver</dd>',
            '<dt>Tick age</dt><dd>Unknown</dd>',
            '<dt>Warning missed slots</dt><dd>Unavailable</dd>',
            '<dt>Critical missed slots</dt><dd>Unavailable</dd>',
            '<dt>Unresolved running executions</dt><dd>Unavailable</dd>',
            '<dt>Overdue unresolved executions</dt><dd>Unavailable</dd>',
            '<span>Successful in the last 24 hours</span><strong>Unavailable</strong>',
            '<span>Failed in the last 24 hours</span><strong>Unavailable</strong>',
            '<span>Skipped in the last 24 hours</span><strong>Unavailable</strong>',
            '<span>Abandoned in the last 24 hours</span><strong>Unavailable</strong>',
        ] as $expected) {
            $this->assertStringContainsString(
                $this->normalizeMarkup($expected),
                $normalizedContent
            );
        }

        $response->assertSeeText('Unsupported driver')
            ->assertSeeText('Expected-slot evidence is unavailable.')
            ->assertSeeText('Queue measurement or scope is Unknown; this does not by itself mean the database queue backend has failed.');
    }

    public function test_unavailable_failed_job_metrics_are_not_presented_as_zero(): void
    {
        $health = $this->healthPayload();
        $health['queue']['failed_jobs'] = [
            'status' => 'Unavailable',
            'state' => 'Unavailable',
            'last_24_hours' => null,
            'last_7_days' => null,
            'message' => 'The configured failed-job table is unavailable.',
        ];

        $response = $this->renderHealthPage($health);
        $content = $response->assertOk()->getContent();

        $this->assertStringContainsString('<dt>Failed in the last 24 hours</dt><dd>Unavailable</dd>', $content);
        $this->assertStringContainsString('<dt>Failed in the last 7 days</dt><dd>Unavailable</dd>', $content);
        $response->assertSeeText('Visibility state')
            ->assertSeeText('Unavailable');
    }

    public function test_critical_overall_explanation_includes_scheduler_conditions(): void
    {
        $health = $this->healthPayload();
        $health['overall_status'] = 'Critical';
        $health['scheduler']['status'] = 'Critical';

        $this->renderHealthPage($health)
            ->assertOk()
            ->assertSeeText('A critical database, storage, queue backend or backlog, or scheduler check needs attention.');
    }

    public function test_unavailable_log_and_backup_counts_render_unavailable(): void
    {
        $health = $this->healthPayload();
        $health['errors'] = array_replace($health['errors'], [
            'status' => 'Unavailable',
            'supported' => false,
            'scanned_bytes' => 0,
        ]);
        $health['backups'] = array_replace($health['backups'], [
            'status' => 'Unavailable',
            'directory_accessible' => false,
            'recognized_files' => 0,
        ]);

        $content = $this->renderHealthPage($health)->assertOk()->getContent();

        $this->assertStringContainsString('<span>Bytes scanned</span><strong>Unavailable</strong>', $content);
        $this->assertStringContainsString('<span>Recognized backup files</span><strong>Unavailable</strong>', $content);
    }

    public function test_successfully_measured_zero_log_and_backup_counts_remain_zero(): void
    {
        $health = $this->healthPayload();
        $health['errors'] = array_replace($health['errors'], [
            'status' => 'Operational',
            'supported' => true,
            'scanned_bytes' => 0,
        ]);
        $health['backups'] = array_replace($health['backups'], [
            'status' => 'Warning',
            'directory_accessible' => true,
            'recognized_files' => 0,
        ]);

        $content = $this->renderHealthPage($health)->assertOk()->getContent();

        $this->assertStringContainsString('<span>Bytes scanned</span><strong>0</strong>', $content);
        $this->assertStringContainsString('<span>Recognized backup files</span><strong>0</strong>', $content);
    }

    private function renderHealthPage(array $health): \Illuminate\Testing\TestResponse
    {
        $monitor = \Mockery::mock(SystemHealthMonitor::class);
        $monitor->shouldReceive('inspect')->once()->andReturn($health);
        $this->app->instance(SystemHealthMonitor::class, $monitor);

        return $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.system-health'));
    }

    private function normalizeMarkup(string $markup): string
    {
        $markup = preg_replace('/>\s+</', '><', $markup) ?? $markup;

        return preg_replace('/\s+/', ' ', $markup) ?? $markup;
    }

    private function healthPayload(): array
    {
        $timestamp = CarbonImmutable::parse('2026-12-13 12:00:00', 'UTC');
        $queueHeartbeatAt = $timestamp->subSeconds(15);
        $tickStartedAt = $timestamp->subMinute();
        $tickHeartbeatAt = $timestamp->subSeconds(35);
        $tickStoppedAt = $timestamp->subSeconds(30);
        $warningSlotAt = $timestamp->subMinutes(2);
        $criticalSlotAt = $timestamp->subMinutes(5);
        $executionScheduledFor = $timestamp->subMinute();
        $executionStartedAt = $executionScheduledFor->addSeconds(5);
        $executionCompletedAt = $executionStartedAt->addSeconds(2);
        $criticalExecutionStartedAt = $criticalSlotAt->addSeconds(5);
        $criticalExecutionCompletedAt = $criticalExecutionStartedAt->addSeconds(1);

        return [
            'checked_at' => $timestamp,
            'overall_status' => 'Warning',
            'application' => [
                'name' => 'StallSpace',
                'laravel_version' => '12.0.0',
                'environment' => 'testing',
                'maintenance_mode' => false,
                'timezone' => 'UTC',
            ],
            'database' => [
                'status' => 'Operational',
                'driver' => 'sqlite',
                'database_name' => 'testing',
                'response_time_ms' => 1.25,
                'last_successful_check' => $timestamp,
                'message' => 'A lightweight read-only query succeeded.',
            ],
            'storage' => [
                'status' => 'Operational',
                'default_disk' => 'local',
                'driver' => 'local',
                'accessible' => true,
                'read_write_available' => true,
                'capacity_total' => '100 GB',
                'capacity_free' => '50 GB',
                'configured_disks' => [
                    ['name' => 'local', 'driver' => 'local', 'default' => true],
                ],
                'message' => 'Storage is available.',
            ],
            'cache' => [
                'status' => 'Operational',
                'driver' => 'array',
                'accessible' => true,
                'message' => 'Cache is available.',
            ],
            'queue' => [
                'status' => 'Warning',
                'connection' => 'database',
                'driver' => 'database',
                'worker_status' => 'Available (fresh heartbeat)',
                'workers' => [
                    'status' => 'Warning',
                    'worker_status' => 'Fresh workers available; other worker heartbeats are unconfirmed',
                    'matching_worker_count' => 16,
                    'fresh_count' => 13,
                    'stale_unconfirmed_count' => 2,
                    'unbounded_count' => 1,
                    'ambiguous_queue_metadata_count' => 4,
                    'stale_unconfirmed_scope_worker_count' => 3,
                    'incomplete_scope_worker_count' => 4,
                    'stopped_worker_count' => 9,
                    'fresh_supplemental_queue_count' => 3,
                    'queue_scope_completeness' => 'Unknown',
                    'configured_queue_list_complete' => true,
                    'latest_heartbeat_at' => $queueHeartbeatAt,
                    'message' => 'At least one matching worker has a fresh heartbeat; stale or unbounded heartbeats do not prove termination.',
                ],
                'database_queue' => [
                    'status' => 'Warning',
                    'queue_scope_count' => 5,
                    'configured_queue_count' => 2,
                    'unsupported_configured_queue_count' => 0,
                    'fresh_supplemental_queue_count' => 3,
                    'queue_scope_source' => 'connection_configuration_and_fresh_worker_heartbeats',
                    'queue_scope_completeness' => 'Unknown',
                    'configured_queue_list_complete' => true,
                    'stale_unconfirmed_scope_worker_count' => 3,
                    'incomplete_scope_worker_count' => 4,
                    'stopped_worker_count' => 9,
                    'ready_jobs' => 17,
                    'delayed_jobs' => 29,
                    'reserved_jobs' => 43,
                    'stale_reservations' => 7,
                    'oldest_ready_job_age_seconds' => 137,
                    'retry_after_seconds' => 211,
                    'backlog_status' => 'Warning',
                    'backlog_thresholds' => null,
                    'message' => 'Queue-scope completeness is unknown.',
                ],
                'failed_jobs' => [
                    'status' => 'Operational',
                    'state' => 'Available',
                    'last_24_hours' => 2,
                    'last_7_days' => 6,
                    'message' => null,
                ],
                'message' => 'Queue backlog needs attention.',
            ],
            'scheduler' => [
                'status' => 'Warning',
                'latest_tick' => [
                    'status' => 'Operational',
                    'started_at' => $tickStartedAt,
                    'heartbeat_at' => $tickHeartbeatAt,
                    'stopped_at' => $tickStoppedAt,
                    'age_seconds' => 35,
                    'state' => 'Completed',
                    'freshness' => 'Recent tick evidence',
                    'message' => null,
                ],
                'recent_run_counts' => [
                    'success' => 19,
                    'failure' => 23,
                    'skipped' => 29,
                    'abandoned' => 31,
                ],
                'unresolved_running_count' => 37,
                'overdue_unresolved_count' => 31,
                'expected_slots' => [
                    'rental:process-notification-outbox' => [
                        'expected_slot_at' => $warningSlotAt,
                        'warning_grace_seconds' => 120,
                        'critical_grace_seconds' => 300,
                        'warning_slot_status' => 'missed',
                        'critical_slot_at' => $criticalSlotAt,
                        'critical_slot_status' => 'success',
                        'on_one_server' => true,
                        'status' => 'Warning',
                    ],
                ],
                'missed_slots_warning_count' => 1,
                'missed_slots_critical_count' => 0,
                'monitoring_baseline' => [
                    'status' => 'Established',
                    'observed_at' => $timestamp->subDay(),
                    'message' => null,
                ],
                'recent_executions' => [
                    [
                        'task_key' => 'rental:process-notification-outbox',
                        'scheduled_for' => $executionScheduledFor,
                        'started_at' => $executionStartedAt,
                        'completed_at' => $executionCompletedAt,
                        'duration_ms' => 2000,
                        'outcome' => 'failure',
                        'exit_code' => 1,
                        'skip_reason' => null,
                    ],
                    [
                        'task_key' => 'rental:process-notification-outbox',
                        'scheduled_for' => $criticalSlotAt,
                        'started_at' => $criticalExecutionStartedAt,
                        'completed_at' => $criticalExecutionCompletedAt,
                        'duration_ms' => 1000,
                        'outcome' => 'success',
                        'exit_code' => 0,
                        'skip_reason' => null,
                    ],
                ],
                'message' => 'Scheduler activity needs attention.',
            ],
            'server' => [
                'php_version' => '8.3.0',
                'software' => 'Testing',
                'memory_limit' => '256M',
                'max_execution_time' => '30',
            ],
            'errors' => [
                'status' => 'Operational',
                'channel' => 'testing',
                'supported' => true,
                'error_count' => 0,
                'scanned_bytes' => 0,
                'entries' => [],
                'message' => 'No errors found.',
            ],
            'backups' => [
                'status' => 'Operational',
                'configured' => true,
                'directory_accessible' => true,
                'recognized_files' => 1,
                'most_recent_at' => $timestamp,
                'most_recent_size' => 1024,
                'integrity' => 'Not checked',
                'message' => 'Private backup storage is available.',
            ],
        ];
    }
}
