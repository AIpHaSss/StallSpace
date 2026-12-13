<?php

namespace Tests\Feature;

use App\Support\QueueHealthMetrics;
use App\Support\ProcessHeartbeatRecorder;
use App\Support\ScheduledTaskRunRecorder;
use App\Support\SchedulerHealthMetrics;
use App\Support\SystemHealthMonitor;
use Carbon\CarbonImmutable;
use Carbon\Carbon;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class QueueAndSchedulerHealthMetricsTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('scheduled_task_runs');
        Schema::dropIfExists('process_heartbeats');
        Schema::dropIfExists('health_failed_jobs');
        Schema::dropIfExists('health_jobs');

        parent::tearDown();
    }

    public function test_database_queue_metrics_are_scoped_and_do_not_read_payloads(): void
    {
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        $epoch = $now->getTimestamp();
        $databaseConnection = (string) config('database.default');
        config([
            'queue.default' => 'health-database',
            'queue.connections.health-database' => [
                'driver' => 'database',
                'connection' => $databaseConnection,
                'table' => 'health_jobs',
                'queue' => 'default',
                'retry_after' => 60,
            ],
            'queue.failed.driver' => 'database',
            'queue.failed.database' => $databaseConnection,
            'queue.failed.table' => 'health_failed_jobs',
        ]);
        $this->createProcessHeartbeatTable();
        Schema::create('health_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
        });
        Schema::create('health_failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('failed_at');
        });

        DB::table('process_heartbeats')->insert([
            [
                'id' => '00000000-0000-4000-8000-000000000001',
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['default'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => '00000000-0000-4000-8000-000000000002',
                'role' => 'worker',
                'heartbeat_at' => $now->subMinutes(20)->format('Y-m-d H:i:s'),
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['default'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 60,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => '00000000-0000-4000-8000-000000000003',
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'metadata' => json_encode([
                    'connection' => 'another-connection',
                    'queue_names' => ['default'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'metadata' => json_encode([
                    'connection' => '',
                    'queue_names' => ['empty-connection-runtime'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
        ]);
        DB::table('health_jobs')->insert([
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $epoch - 120],
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $epoch + 120],
            ['queue' => 'default', 'reserved_at' => $epoch - 20, 'available_at' => $epoch - 40],
            ['queue' => 'default', 'reserved_at' => $epoch - 61, 'available_at' => $epoch - 80],
            ['queue' => 'other', 'reserved_at' => null, 'available_at' => $epoch - 120],
        ]);
        DB::table('health_failed_jobs')->insert([
            ['failed_at' => $now->subHour()->format('Y-m-d H:i:s')],
            ['failed_at' => $now->subDays(3)->format('Y-m-d H:i:s')],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(2, $metrics['workers']['matching_worker_count']);
        $this->assertSame(1, $metrics['workers']['fresh_count']);
        $this->assertSame(1, $metrics['workers']['stale_unconfirmed_count']);
        $this->assertSame(1, $metrics['database_queue']['ready_jobs']);
        $this->assertSame(1, $metrics['database_queue']['delayed_jobs']);
        $this->assertSame(2, $metrics['database_queue']['reserved_jobs']);
        $this->assertSame(1, $metrics['database_queue']['stale_reservations']);
        $this->assertSame(1, $metrics['failed_jobs']['last_24_hours']);
        $this->assertSame(2, $metrics['failed_jobs']['last_7_days']);
        $this->assertArrayNotHasKey('queue', $metrics);
        $this->assertArrayNotHasKey('payload', $metrics);
        $this->assertArrayNotHasKey('hostname', $metrics['workers']);
        $this->assertArrayNotHasKey('process_id', $metrics['workers']);

        config(['queue.failed.driver' => 'database-uuids']);
        $uuidMetrics = app(QueueHealthMetrics::class)->inspect();
        $this->assertSame('Available', $uuidMetrics['failed_jobs']['state']);
        $this->assertSame(1, $uuidMetrics['failed_jobs']['last_24_hours']);
        $this->assertSame(2, $uuidMetrics['failed_jobs']['last_7_days']);
    }

    public function test_database_queue_metrics_aggregate_canonical_config_and_worker_queues(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::now('Asia/Manila');
        Carbon::setTestNow($now);
        $epoch = $now->getTimestamp();
        $this->configureDatabaseQueue('high,default');
        config(['queue.failed.driver' => 'null']);
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();

        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'worker',
            'heartbeat_at' => $now->format('Y-m-d H:i:s'),
            'metadata' => json_encode([
                'connection' => 'health-database',
                'queue_names' => ['default', 'high', 'runtime'],
                'queue_names_complete' => true,
                'heartbeat_stale_after_seconds' => 180,
            ], JSON_THROW_ON_ERROR),
        ]);
        DB::table('health_jobs')->insert([
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $epoch - 120],
            ['queue' => 'high', 'reserved_at' => null, 'available_at' => $epoch - 480],
            ['queue' => 'runtime', 'reserved_at' => null, 'available_at' => $epoch - 900],
            ['queue' => 'high-priority', 'reserved_at' => null, 'available_at' => $epoch - 5000],
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $epoch + 120],
            ['queue' => 'high', 'reserved_at' => null, 'available_at' => $epoch + 240],
            ['queue' => 'runtime', 'reserved_at' => null, 'available_at' => $epoch + 360],
            ['queue' => 'default', 'reserved_at' => $epoch - 120, 'available_at' => $epoch - 130],
            ['queue' => 'high', 'reserved_at' => $epoch - 61, 'available_at' => $epoch - 70],
            ['queue' => 'runtime', 'reserved_at' => $epoch - 20, 'available_at' => $epoch - 30],
            ['queue' => 'high-priority', 'reserved_at' => $epoch - 500, 'available_at' => $epoch - 510],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(3, $metrics['database_queue']['queue_scope_count']);
        $this->assertSame(
            'connection_configuration_and_fresh_worker_heartbeats',
            $metrics['database_queue']['queue_scope_source']
        );
        $this->assertSame('Operational', $metrics['database_queue']['status']);
        $this->assertSame('Complete', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertTrue($metrics['database_queue']['configured_queue_list_complete']);
        $this->assertSame(3, $metrics['database_queue']['ready_jobs']);
        $this->assertSame(3, $metrics['database_queue']['delayed_jobs']);
        $this->assertSame(3, $metrics['database_queue']['reserved_jobs']);
        $this->assertSame(2, $metrics['database_queue']['stale_reservations']);
        $this->assertSame(900, $metrics['database_queue']['oldest_ready_job_age_seconds']);
    }

    public function test_noncanonical_configured_queue_list_does_not_report_normalized_metrics(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue(' observed-a,observed-b');
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();
        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'worker',
            'heartbeat_at' => $now->format('Y-m-d H:i:s'),
            'stopped_at' => null,
            'metadata' => json_encode([
                'connection' => 'health-database',
                'queue_names' => ['supplemental-only'],
                'queue_names_complete' => true,
                'heartbeat_stale_after_seconds' => 180,
            ], JSON_THROW_ON_ERROR),
        ]);
        DB::table('health_jobs')->insert([
            ['queue' => 'observed-a', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 10],
            ['queue' => 'observed-b', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 20],
            ['queue' => 'supplemental-only', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 30],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();
        $databaseQueue = $metrics['database_queue'];

        $this->assertSame('Unknown', $databaseQueue['status']);
        $this->assertSame('Unknown', $databaseQueue['queue_scope_completeness']);
        $this->assertFalse($databaseQueue['configured_queue_list_complete']);
        $this->assertNull($databaseQueue['ready_jobs']);
        $this->assertNull($databaseQueue['delayed_jobs']);
        $this->assertNull($databaseQueue['reserved_jobs']);
        $this->assertNull($databaseQueue['stale_reservations']);
        $this->assertNull($databaseQueue['oldest_ready_job_age_seconds']);
        $this->assertSame('Unknown', $databaseQueue['backlog_status']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_configured_empty_queue_token_does_not_report_normalized_metrics(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue('alpha,,beta');
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();
        DB::table('health_jobs')->insert([
            ['queue' => 'alpha', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 10],
            ['queue' => 'beta', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 20],
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 30],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Unknown', $metrics['database_queue']['status']);
        $this->assertSame('Unknown', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertFalse($metrics['database_queue']['configured_queue_list_complete']);
        $this->assertNull($metrics['database_queue']['ready_jobs']);
        $this->assertNull($metrics['database_queue']['delayed_jobs']);
        $this->assertNull($metrics['database_queue']['reserved_jobs']);
        $this->assertNull($metrics['database_queue']['stale_reservations']);
        $this->assertNull($metrics['database_queue']['oldest_ready_job_age_seconds']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_stale_worker_scope_is_excluded_but_reported_as_incomplete(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $epoch = $now->getTimestamp();
        $this->configureDatabaseQueue();
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();

        $heartbeats = [
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['default'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['runtime'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->subMinutes(20)->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['stale-only'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 60,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => $now->format('Y-m-d H:i:s'),
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['stopped-only'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'another-connection',
                    'queue_names' => ['foreign-only'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
        ];
        DB::table('process_heartbeats')->insert($heartbeats);
        DB::table('health_jobs')->insert([
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $epoch - 10],
            ['queue' => 'runtime', 'reserved_at' => null, 'available_at' => $epoch - 20],
            ['queue' => 'stale-only', 'reserved_at' => null, 'available_at' => $epoch - 1200],
            ['queue' => 'stopped-only', 'reserved_at' => null, 'available_at' => $epoch - 1800],
            ['queue' => 'foreign-only', 'reserved_at' => null, 'available_at' => $epoch - 2400],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(2, $metrics['database_queue']['queue_scope_count']);
        $this->assertSame(1, $metrics['database_queue']['configured_queue_count']);
        $this->assertSame(1, $metrics['database_queue']['fresh_supplemental_queue_count']);
        $this->assertSame(1, $metrics['database_queue']['stale_unconfirmed_scope_worker_count']);
        $this->assertSame(1, $metrics['database_queue']['stopped_worker_count']);
        $this->assertSame('Unknown', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertSame('Warning', $metrics['database_queue']['status']);
        $this->assertSame(2, $metrics['database_queue']['ready_jobs']);
        $this->assertSame(20, $metrics['database_queue']['oldest_ready_job_age_seconds']);
        $this->assertSame('Operational', $metrics['database_queue']['backlog_status']);
        $this->assertSame('Warning', $metrics['status']);
        $this->assertArrayNotHasKey('queue_names', $metrics['database_queue']);
    }

    public function test_configured_queue_remains_measured_without_worker_heartbeats(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();

        $this->insertReadyJobs(1, $now->getTimestamp() - 10);
        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['database_queue']['queue_scope_count']);
        $this->assertSame(1, $metrics['database_queue']['configured_queue_count']);
        $this->assertSame('connection_configuration', $metrics['database_queue']['queue_scope_source']);
        $this->assertSame('Operational', $metrics['database_queue']['status']);
        $this->assertSame('Complete', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertSame(1, $metrics['database_queue']['ready_jobs']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_queue_name_recorder_preserves_exact_names_and_marks_unsupported_lengths(): void
    {
        $this->createProcessHeartbeatTable();
        config(['queue.connections.health-database.retry_after' => 90]);
        $validQueueList = 'Queue A,Queue@B,queue@b,Queue/A,queue-a,Queue A,Queue@B';
        app(ProcessHeartbeatRecorder::class)->workerStarted(new WorkerStarting(
            'health-database',
            $validQueueList,
            new WorkerOptions(timeout: 60, sleep: 3)
        ));
        $validRow = DB::table('process_heartbeats')->first();
        $validMetadata = json_decode(
            (string) $validRow->metadata,
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $paddedQueueList = ' Queue A , Queue@B';
        app(ProcessHeartbeatRecorder::class)->workerStarted(new WorkerStarting(
            'health-database',
            $paddedQueueList,
            new WorkerOptions(timeout: 60, sleep: 3)
        ));
        $paddedRow = DB::table('process_heartbeats')->where('id', '<>', $validRow->id)->first();
        $paddedMetadata = json_decode(
            (string) $paddedRow->metadata,
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $longName = str_repeat('Q', 300);
        $longQueueList = 'Queue A,'.$longName;
        app(ProcessHeartbeatRecorder::class)->workerStarted(new WorkerStarting(
            'health-database',
            $longQueueList,
            new WorkerOptions(timeout: 60, sleep: 3)
        ));
        $longRow = DB::table('process_heartbeats')
            ->whereNotIn('id', [$validRow->id, $paddedRow->id])
            ->first();
        $longMetadata = json_decode(
            (string) $longRow->metadata,
            true,
            flags: JSON_THROW_ON_ERROR
        );

        $this->assertSame($validQueueList, $validMetadata['queue']);
        $this->assertSame(['Queue A', 'Queue@B', 'queue@b', 'Queue/A', 'queue-a'], $validMetadata['queue_names']);
        $this->assertTrue($validMetadata['queue_names_complete']);
        $this->assertSame($paddedQueueList, $paddedMetadata['queue']);
        $this->assertSame(['Queue A', 'Queue@B'], $paddedMetadata['queue_names']);
        $this->assertFalse($paddedMetadata['queue_names_complete']);
        $this->assertSame($longQueueList, $longMetadata['queue']);
        $this->assertSame(['Queue A', $longName], $longMetadata['queue_names']);
        $this->assertFalse($longMetadata['queue_names_complete']);
    }

    public function test_legacy_worker_queue_metadata_without_completeness_flag_is_untrusted(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();
        DB::table('process_heartbeats')->insert([
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['default'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['legacy-runtime'],
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
        ]);
        DB::table('health_jobs')->insert([
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 10],
            ['queue' => 'legacy-runtime', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 1200],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['database_queue']['queue_scope_count']);
        $this->assertSame(1, $metrics['database_queue']['ready_jobs']);
        $this->assertSame(1, $metrics['database_queue']['incomplete_scope_worker_count']);
        $this->assertSame('Unknown', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertSame('Warning', $metrics['database_queue']['status']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_missing_or_malformed_worker_connection_metadata_marks_scope_unknown(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();
        DB::table('process_heartbeats')->insert([
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['default'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'queue_names' => ['unclassified-runtime'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => ['health-database'],
                    'queue_names' => ['malformed-runtime'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => '   ',
                    'queue_names' => ['whitespace-runtime'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => '',
                    'queue_names' => ['empty-connection-runtime'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
        ]);
        DB::table('health_jobs')->insert([
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 10],
            ['queue' => 'unclassified-runtime', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 1200],
            ['queue' => 'malformed-runtime', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 1800],
            ['queue' => 'whitespace-runtime', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 2400],
            ['queue' => 'empty-connection-runtime', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 3000],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['database_queue']['queue_scope_count']);
        $this->assertSame(1, $metrics['database_queue']['ready_jobs']);
        $this->assertSame(4, $metrics['database_queue']['incomplete_scope_worker_count']);
        $this->assertSame('Unknown', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertSame('Warning', $metrics['database_queue']['status']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_non_boolean_queue_completeness_flags_do_not_expand_scope(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();

        $heartbeats = [
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['default'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
        ];
        foreach ([null, 'true', 1, false] as $flag) {
            $heartbeats[] = [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'stopped_at' => null,
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['untrusted-'.$flag],
                    'queue_names_complete' => $flag,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ];
        }
        DB::table('process_heartbeats')->insert($heartbeats);
        DB::table('health_jobs')->insert([
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 10],
            ['queue' => 'untrusted-', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 1200],
            ['queue' => 'untrusted-true', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 1300],
            ['queue' => 'untrusted-1', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 1400],
            ['queue' => 'untrusted-', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 1500],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['database_queue']['queue_scope_count']);
        $this->assertSame(0, $metrics['database_queue']['fresh_supplemental_queue_count']);
        $this->assertSame(4, $metrics['database_queue']['incomplete_scope_worker_count']);
        $this->assertSame(1, $metrics['database_queue']['ready_jobs']);
        $this->assertSame('Unknown', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_spaced_runtime_queue_list_cannot_claim_exact_worker_scope(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();
        config(['queue.connections.health-database.retry_after' => 90]);
        app(ProcessHeartbeatRecorder::class)->workerStarted(new WorkerStarting(
            'health-database',
            'default, runtime',
            new WorkerOptions(timeout: 60, sleep: 3)
        ));
        DB::table('health_jobs')->insert([
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 10],
            ['queue' => 'runtime', 'reserved_at' => null, 'available_at' => $now->getTimestamp() - 1200],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['database_queue']['queue_scope_count']);
        $this->assertSame(1, $metrics['database_queue']['ready_jobs']);
        $this->assertSame('Unknown', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_overlong_configured_queue_name_is_unavailable_not_zero_backlog(): void
    {
        $this->configureDatabaseQueue(str_repeat('Q', 256));
        $this->createQueueJobsTable();

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Critical', $metrics['status']);
        $this->assertSame('Unavailable', $metrics['database_queue']['status']);
        $this->assertNull($metrics['database_queue']['ready_jobs']);
    }

    public function test_overlong_worker_queue_name_is_excluded_and_marks_scope_incomplete(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();
        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'worker',
            'heartbeat_at' => $now->format('Y-m-d H:i:s'),
            'stopped_at' => null,
            'metadata' => json_encode([
                'connection' => 'health-database',
                'queue_names' => ['default', str_repeat('Q', 300)],
                'queue_names_complete' => false,
                'heartbeat_stale_after_seconds' => 180,
            ], JSON_THROW_ON_ERROR),
        ]);
        $this->insertReadyJobs(1, $now->getTimestamp() - 10);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['database_queue']['ready_jobs']);
        $this->assertSame(1, $metrics['database_queue']['queue_scope_count']);
        $this->assertSame(1, $metrics['database_queue']['incomplete_scope_worker_count']);
        $this->assertSame('Unknown', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_empty_or_malformed_database_queue_scope_is_unavailable_not_zero(): void
    {
        $this->configureDatabaseQueue(' , , ');
        $this->createQueueJobsTable();
        config(['queue.failed.driver' => 'null']);

        $emptyScope = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Critical', $emptyScope['status']);
        $this->assertSame('Unavailable', $emptyScope['database_queue']['status']);
        $this->assertNull($emptyScope['database_queue']['ready_jobs']);

        config(['queue.connections.health-database.queue' => ['default']]);
        $malformedScope = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Critical', $malformedScope['status']);
        $this->assertSame('Unavailable', $malformedScope['database_queue']['status']);
        $this->assertNull($malformedScope['database_queue']['ready_jobs']);

        config(['queue.connections.health-database.queue' => null]);
        $missingScope = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Critical', $missingScope['status']);
        $this->assertSame('Unavailable', $missingScope['database_queue']['status']);
        $this->assertNull($missingScope['database_queue']['ready_jobs']);
    }

    public function test_scheduler_expected_slots_are_timezone_aware_and_shared_success_overrides_skip(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:10:30', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        Schema::create('scheduled_task_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('task_key', 100);
            $table->timestamp('scheduled_for');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->string('outcome', 20);
            $table->integer('exit_code')->nullable();
            $table->string('skip_reason', 100)->nullable();
            $table->timestamps();
        });
        DB::table('process_heartbeats')->insert([
            'id' => '00000000-0000-4000-8000-000000000010',
            'role' => 'scheduler',
            'started_at' => $now->subMinute()->format('Y-m-d H:i:s'),
            'heartbeat_at' => $now->subMinute()->format('Y-m-d H:i:s'),
            'stopped_at' => $now->format('Y-m-d H:i:s'),
        ]);

        $expectedSlots = [
            ['task_key' => 'vendors:deactivate-expired', 'slot' => '2026-03-15 00:00:00'],
            ['task_key' => 'rental:send-payment-notifications', 'slot' => '2026-03-15 08:00:00'],
            ['task_key' => 'rental-summary:retry-notifications', 'slot' => '2026-03-15 09:00:00'],
            ['task_key' => 'rental:process-notification-outbox', 'slot' => '2026-03-15 10:08:00'],
            ['task_key' => 'rental:process-notification-outbox', 'slot' => '2026-03-15 10:05:00'],
        ];

        foreach ($expectedSlots as $candidate) {
            DB::table('scheduled_task_runs')->insert([
                'task_key' => $candidate['task_key'],
                'scheduled_for' => $candidate['slot'],
                'started_at' => $candidate['slot'],
                'completed_at' => $now->format('Y-m-d H:i:s'),
                'outcome' => 'success',
                'created_at' => $now->format('Y-m-d H:i:s'),
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);
        }

        DB::table('scheduled_task_runs')->insert([
            'task_key' => 'vendors:deactivate-expired',
            'scheduled_for' => '2026-03-14 00:00:00',
            'started_at' => '2026-03-14 00:00:00',
            'completed_at' => '2026-03-14 00:00:01',
            'outcome' => 'success',
            'created_at' => '2026-03-14 00:00:00',
            'updated_at' => '2026-03-14 00:00:01',
        ]);

        DB::table('scheduled_task_runs')->insert([
            [
                'task_key' => 'rental:process-notification-outbox',
                'scheduled_for' => '2026-03-15 10:08:00',
                'completed_at' => $now->format('Y-m-d H:i:s'),
                'outcome' => 'skipped',
                'skip_reason' => 'on_one_server_lock',
                'created_at' => $now->format('Y-m-d H:i:s'),
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ],
            [
                'task_key' => 'rental:process-notification-outbox',
                'scheduled_for' => '2026-03-15 10:08:00',
                'started_at' => $now->subSeconds(20)->format('Y-m-d H:i:s'),
                'completed_at' => $now->format('Y-m-d H:i:s'),
                'outcome' => 'success',
                'created_at' => $now->format('Y-m-d H:i:s'),
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ],
        ]);

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame('Operational', $metrics['status']);
        $this->assertSame('Operational', $metrics['latest_tick']['status']);
        $this->assertSame('Recent tick evidence', $metrics['latest_tick']['freshness']);
        $this->assertSame(
            'success',
            $metrics['expected_slots']['rental:process-notification-outbox']['warning_slot_status']
        );
        $this->assertSame('Asia/Manila', $metrics['expected_slots']['rental:process-notification-outbox']['expected_slot_at']->timezoneName);
        $this->assertSame(1, $metrics['recent_run_counts']['skipped']);
        $this->assertSame(0, $metrics['unresolved_running_count']);
        $this->assertSame('Operational', $metrics['expected_slots']['rental:process-notification-outbox']['status']);
        $this->assertCount(8, $metrics['recent_executions']);
    }

    public function test_stale_readable_scheduler_tick_warns_when_expected_slots_are_healthy(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:10:30', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTable();
        $this->insertHealthyExpectedSchedulerRuns($now);
        DB::table('process_heartbeats')->insert([
            'id' => '00000000-0000-4000-8000-000000000011',
            'role' => 'scheduler',
            'started_at' => $now->subMinutes(5)->format('Y-m-d H:i:s'),
            'heartbeat_at' => $now->subMinutes(5)->format('Y-m-d H:i:s'),
            'stopped_at' => $now->subMinutes(5)->format('Y-m-d H:i:s'),
        ]);

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame('Warning', $metrics['latest_tick']['status']);
        $this->assertSame(
            'Stale tick evidence; does not establish parent scheduler process liveness',
            $metrics['latest_tick']['freshness']
        );
        $this->assertSame('Warning', $metrics['status']);
        $this->assertSame(
            'Operational',
            $metrics['expected_slots']['rental:process-notification-outbox']['status']
        );
    }

    public function test_scheduler_tick_at_freshness_threshold_remains_operational(): void
    {
        $metrics = $this->schedulerMetricsWithTickAge(120);

        $this->assertSame(120, $metrics['latest_tick']['age_seconds']);
        $this->assertSame('Operational', $metrics['latest_tick']['status']);
        $this->assertSame('Operational', $metrics['status']);
    }

    public function test_scheduler_tick_one_second_past_freshness_threshold_warns(): void
    {
        $metrics = $this->schedulerMetricsWithTickAge(121);

        $this->assertSame(121, $metrics['latest_tick']['age_seconds']);
        $this->assertSame('Warning', $metrics['latest_tick']['status']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_unreadable_scheduler_tick_evidence_is_unknown_without_database_access(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-03-15 10:10:30', 'Asia/Manila'));
        config(['app.timezone' => 'Asia/Manila']);
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('process_heartbeats')
            ->andReturn(true);
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('scheduled_task_runs')
            ->andReturn(false);
        Schema::shouldReceive('dropIfExists')
            ->times(4)
            ->andReturn(null);
        DB::shouldReceive('table')
            ->once()
            ->with('process_heartbeats')
            ->andThrow(new \RuntimeException('Scheduler tick query failed.'));

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame('Unknown', $metrics['latest_tick']['status']);
        $this->assertSame('Unknown', $metrics['latest_tick']['freshness']);
        $this->assertNull($metrics['latest_tick']['age_seconds']);
        $this->assertSame('Unknown', $metrics['status']);
    }

    public function test_abandoned_scheduled_execution_warns_even_when_other_slots_succeed(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:10:30', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTable();
        $this->insertHealthyExpectedSchedulerRuns($now);
        DB::table('scheduled_task_runs')
            ->where('task_key', 'rental:process-notification-outbox')
            ->where('scheduled_for', '2026-03-15 10:08:00')
            ->update([
                'outcome' => 'abandoned',
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['recent_run_counts']['abandoned']);
        $this->assertSame('abandoned', $metrics['expected_slots']['rental:process-notification-outbox']['warning_slot_status']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_overdue_unresolved_execution_warns_without_being_reported_as_failed(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:10:30', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTable();
        $this->insertHealthyExpectedSchedulerRuns($now);
        DB::table('scheduled_task_runs')
            ->where('task_key', 'rental:process-notification-outbox')
            ->where('scheduled_for', '2026-03-15 10:08:00')
            ->update([
                'outcome' => 'running',
                'completed_at' => null,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['unresolved_running_count']);
        $this->assertSame(1, $metrics['overdue_unresolved_count']);
        $this->assertSame(0, $metrics['recent_run_counts']['failure']);
        $this->assertSame('unresolved', $metrics['expected_slots']['rental:process-notification-outbox']['warning_slot_status']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_skip_only_expected_slot_warns_without_counting_as_failure(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:10:30', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTable();
        $this->insertHealthyExpectedSchedulerRuns($now);
        DB::table('scheduled_task_runs')
            ->where('task_key', 'rental:process-notification-outbox')
            ->where('scheduled_for', '2026-03-15 10:08:00')
            ->update([
                'outcome' => 'skipped',
                'skip_reason' => 'on_one_server_lock',
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['recent_run_counts']['skipped']);
        $this->assertSame(0, $metrics['recent_run_counts']['failure']);
        $this->assertSame('skipped', $metrics['expected_slots']['rental:process-notification-outbox']['warning_slot_status']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_failure_event_overrides_provisional_success_and_warns_scheduler_health(): void
    {
        $now = CarbonImmutable::parse('2026-03-15 10:10:30', 'Asia/Manila');
        config(['app.timezone' => 'Asia/Manila']);
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTableForRecorder();

        $task = app(Schedule::class)->command('vendors:deactivate-expired');
        $recorder = app(ScheduledTaskRunRecorder::class);
        $recorder->starting(new ScheduledTaskStarting($task));
        $task->exitCode = 0;
        $recorder->finished(new ScheduledTaskFinished($task, 0.2));
        $recorder->failed(new ScheduledTaskFailed(
            $task,
            new \RuntimeException('A private exception detail.'),
            0.2
        ));

        $run = DB::table('scheduled_task_runs')->first();
        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame('failure', $run->outcome);
        $this->assertSame('Scheduled task raised an exception.', $run->error_summary);
        $this->assertSame(1, $metrics['recent_run_counts']['failure']);
        $this->assertSame('Warning', $metrics['status']);
    }

    public function test_older_critical_hourly_slot_is_not_masked_by_a_newer_success(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:15:30', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTable();
        $this->insertRun(
            'vendors:deactivate-expired',
            '2026-03-14 00:00:00',
            '2026-03-14 00:00:00',
            '2026-03-14 00:00:01'
        );

        foreach ([
            'vendors:deactivate-expired' => ['2026-03-15 00:00:00'],
            'rental:send-payment-notifications' => ['2026-03-15 08:00:00'],
            'rental-summary:retry-notifications' => ['2026-03-15 10:00:00'],
            'rental:process-notification-outbox' => ['2026-03-15 10:13:00', '2026-03-15 10:10:00'],
        ] as $taskKey => $slots) {
            foreach ($slots as $slot) {
                $this->insertRun($taskKey, $slot, $now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'));
            }
        }

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame('missed', $metrics['expected_slots']['rental-summary:retry-notifications']['critical_slot_status']);
        $this->assertSame('Critical', $metrics['expected_slots']['rental-summary:retry-notifications']['status']);
        $this->assertGreaterThan(0, $metrics['missed_slots_critical_count']);
        $this->assertSame('Critical', $metrics['status']);
    }

    public function test_empty_run_table_reports_insufficient_history_without_missed_slots(): void
    {
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTable();

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame('Insufficient', $metrics['monitoring_baseline']['status']);
        $this->assertNull($metrics['monitoring_baseline']['observed_at']);
        $this->assertSame([], $metrics['expected_slots']);
        $this->assertNull($metrics['missed_slots_warning_count']);
        $this->assertNull($metrics['missed_slots_critical_count']);
        $this->assertSame('Unknown', $metrics['status']);
        $this->assertSame('Unknown', $metrics['latest_tick']['status']);
        $this->assertSame('Unknown', $metrics['latest_tick']['freshness']);
        $this->assertStringContainsString('Insufficient monitoring history', $metrics['message']);
    }

    public function test_missed_slot_evaluation_starts_at_the_first_persisted_run_record(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:17:30', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTable();
        $this->insertRun(
            'rental:process-notification-outbox',
            '2026-03-15 10:14:00',
            '2026-03-15 10:14:30',
            '2026-03-15 10:14:45'
        );

        $metrics = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertSame(
            '2026-03-15 10:14:30',
            $metrics['monitoring_baseline']['observed_at']->format('Y-m-d H:i:s')
        );
        $this->assertSame(
            'missed',
            $metrics['expected_slots']['rental:process-notification-outbox']['warning_slot_status']
        );
        $this->assertSame(
            'insufficient_history',
            $metrics['expected_slots']['rental:process-notification-outbox']['critical_slot_status']
        );
        $this->assertSame(
            'insufficient_history',
            $metrics['expected_slots']['rental-summary:retry-notifications']['warning_slot_status']
        );
        $this->assertSame(
            'Unknown',
            $metrics['expected_slots']['rental-summary:retry-notifications']['status']
        );
    }

    public function test_missing_required_database_queue_table_is_critical_and_has_no_zero_backlog(): void
    {
        $this->configureDatabaseQueue();
        $this->createProcessHeartbeatTable();
        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'worker',
            'heartbeat_at' => CarbonImmutable::now()->subHour()->format('Y-m-d H:i:s'),
            'stopped_at' => null,
            'metadata' => json_encode([
                'connection' => 'health-database',
                'queue_names' => ['stale-only'],
                'heartbeat_stale_after_seconds' => 60,
            ], JSON_THROW_ON_ERROR),
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Critical', $metrics['status']);
        $this->assertSame('Unavailable', $metrics['database_queue']['status']);
        $this->assertSame('Unavailable', $metrics['database_queue']['backlog_status']);
        $this->assertNull($metrics['database_queue']['ready_jobs']);
        $this->assertNull($metrics['database_queue']['oldest_ready_job_age_seconds']);
        $this->assertSame(1, $metrics['workers']['stale_unconfirmed_scope_worker_count']);
    }

    public function test_invalid_required_database_queue_configuration_is_critical(): void
    {
        $this->configureDatabaseQueue('');

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Critical', $metrics['status']);
        $this->assertSame('Unavailable', $metrics['database_queue']['status']);
        $this->assertNull($metrics['database_queue']['ready_jobs']);
    }

    public function test_inaccessible_separate_queue_database_is_critical(): void
    {
        $connectionName = 'health-unreachable-queue';
        $missingDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stallspace-queue-'.Str::uuid();
        config([
            "database.connections.{$connectionName}" => [
                'driver' => 'sqlite',
                'database' => $missingDirectory.DIRECTORY_SEPARATOR.'database.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        $this->configureDatabaseQueue('default', $connectionName);
        DB::purge($connectionName);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Critical', $metrics['status']);
        $this->assertSame('Unavailable', $metrics['database_queue']['status']);
    }

    public function test_missing_optional_observability_tables_are_not_healthy(): void
    {
        $this->configureDatabaseQueue();
        $this->createQueueJobsTable();
        $this->createFailedJobsTable();

        $queue = app(QueueHealthMetrics::class)->inspect();
        $scheduler = app(SchedulerHealthMetrics::class)->inspect();

        $this->assertNotSame('Operational', $queue['status']);
        $this->assertSame('Unknown', $queue['workers']['status']);
        $this->assertSame('Warning', $queue['database_queue']['status']);
        $this->assertSame('Unknown', $queue['database_queue']['queue_scope_completeness']);
        $this->assertSame('Unknown', $scheduler['status']);
        $this->assertSame('Unknown', $scheduler['latest_tick']['status']);
    }

    public function test_missing_failed_jobs_table_degrades_visibility_not_backend_availability(): void
    {
        $this->configureDatabaseQueue();
        $this->createQueueJobsTable();
        $this->createProcessHeartbeatTable();
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'worker',
            'heartbeat_at' => $now->format('Y-m-d H:i:s'),
            'metadata' => json_encode([
                'connection' => 'health-database',
                'queue_names' => ['default'],
                'queue_names_complete' => true,
                'heartbeat_stale_after_seconds' => 180,
            ], JSON_THROW_ON_ERROR),
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Warning', $metrics['status']);
        $this->assertSame('Operational', $metrics['database_queue']['status']);
        $this->assertSame('Unavailable', $metrics['failed_jobs']['status']);
        $this->assertNull($metrics['failed_jobs']['last_24_hours']);
    }

    public function test_unsupported_failed_job_drivers_degrade_visibility_not_queue_backend(): void
    {
        $this->configureDatabaseQueue();
        $this->createQueueJobsTable();
        $this->createProcessHeartbeatTable();
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'worker',
            'heartbeat_at' => $now->format('Y-m-d H:i:s'),
            'metadata' => json_encode([
                'connection' => 'health-database',
                'queue_names' => ['default'],
                'queue_names_complete' => true,
                'heartbeat_stale_after_seconds' => 180,
            ], JSON_THROW_ON_ERROR),
        ]);

        foreach (['file', 'dynamodb', 'null'] as $driver) {
            config(['queue.failed.driver' => $driver]);
            $metrics = app(QueueHealthMetrics::class)->inspect();

            $this->assertSame('Warning', $metrics['status']);
            $this->assertSame('Operational', $metrics['database_queue']['status']);
            $this->assertSame('Unknown', $metrics['failed_jobs']['status']);
            $this->assertSame('Unsupported driver', $metrics['failed_jobs']['state']);
            $this->assertNull($metrics['failed_jobs']['last_24_hours']);
        }
    }

    public function test_inaccessible_failed_job_connection_degrades_visibility_only(): void
    {
        $connectionName = 'health-unreachable-failed';
        $missingDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stallspace-failed-'.Str::uuid();
        config([
            "database.connections.{$connectionName}" => [
                'driver' => 'sqlite',
                'database' => $missingDirectory.DIRECTORY_SEPARATOR.'database.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        $this->configureDatabaseQueue();
        config([
            'queue.failed.driver' => 'database-uuids',
            'queue.failed.database' => $connectionName,
        ]);
        $this->createQueueJobsTable();
        $this->createProcessHeartbeatTable();
        DB::purge($connectionName);
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'worker',
            'heartbeat_at' => $now->format('Y-m-d H:i:s'),
            'metadata' => json_encode([
                'connection' => 'health-database',
                'queue_names' => ['default'],
                'queue_names_complete' => true,
                'heartbeat_stale_after_seconds' => 180,
            ], JSON_THROW_ON_ERROR),
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Warning', $metrics['status']);
        $this->assertSame('Operational', $metrics['database_queue']['status']);
        $this->assertSame('Unknown', $metrics['failed_jobs']['status']);
        $this->assertSame('Unavailable', $metrics['failed_jobs']['state']);
    }

    public function test_ambiguous_legacy_queue_metadata_cannot_establish_worker_availability(): void
    {
        $this->configureDatabaseQueue('highdefault');
        config(['queue.failed.driver' => 'null']);
        $this->createProcessHeartbeatTable();
        $this->createQueueJobsTable();
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'worker',
            'heartbeat_at' => $now->format('Y-m-d H:i:s'),
            'metadata' => json_encode([
                'connection' => 'health-database',
                'queue' => 'highdefault',
                'heartbeat_stale_after_seconds' => 180,
            ], JSON_THROW_ON_ERROR),
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(0, $metrics['workers']['matching_worker_count']);
        $this->assertSame(1, $metrics['workers']['ambiguous_queue_metadata_count']);
        $this->assertSame('Unknown', $metrics['workers']['status']);
        $this->assertSame('Unknown', $metrics['database_queue']['queue_scope_completeness']);
        $this->assertSame('Warning', $metrics['database_queue']['status']);
        $this->assertNotSame('Operational', $metrics['status']);
    }

    public function test_new_multi_queue_metadata_matches_only_explicit_queue_names(): void
    {
        $this->configureDatabaseQueue();
        config(['queue.failed.driver' => 'null']);
        $this->createProcessHeartbeatTable();
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        DB::table('process_heartbeats')->insert([
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['high', 'default'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => (string) Str::uuid(),
                'role' => 'worker',
                'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                'metadata' => json_encode([
                    'connection' => 'health-database',
                    'queue_names' => ['secondary'],
                    'queue_names_complete' => true,
                    'heartbeat_stale_after_seconds' => 180,
                ], JSON_THROW_ON_ERROR),
            ],
        ]);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame(1, $metrics['workers']['matching_worker_count']);
        $this->assertSame(1, $metrics['workers']['fresh_count']);
    }

    public function test_ready_job_age_thresholds_use_the_approved_boundaries(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        config([
            'queue.failed.driver' => 'null',
            'queue_health.ready_job_age.degraded_seconds' => 300,
            'queue_health.ready_job_age.unhealthy_seconds' => 900,
        ]);
        $this->createQueueJobsTable();

        foreach ([299 => 'Operational', 300 => 'Warning', 900 => 'Warning', 901 => 'Critical'] as $age => $status) {
            DB::table('health_jobs')->delete();
            $this->insertReadyJobs(1, $now->getTimestamp() - $age);

            $metrics = app(QueueHealthMetrics::class)->inspect();

            $this->assertSame($status, $metrics['database_queue']['backlog_status']);
        }
    }

    public function test_ready_job_count_thresholds_use_the_approved_boundaries(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        config([
            'queue.failed.driver' => 'null',
            'queue_health.ready_job_count.degraded' => 100,
            'queue_health.ready_job_count.unhealthy' => 500,
        ]);
        $this->createQueueJobsTable();

        foreach ([99 => 'Operational', 100 => 'Warning', 499 => 'Warning', 500 => 'Critical'] as $count => $status) {
            DB::table('health_jobs')->delete();
            $this->insertReadyJobs($count, $now->getTimestamp() - 10);

            $metrics = app(QueueHealthMetrics::class)->inspect();

            $this->assertSame($status, $metrics['database_queue']['backlog_status']);
        }
    }

    public function test_more_severe_backlog_condition_wins_and_unknown_metrics_are_not_zero(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->configureDatabaseQueue();
        config(['queue.failed.driver' => 'null']);
        $this->createQueueJobsTable();
        $this->insertReadyJobs(100, $now->getTimestamp() - 901);

        $metrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertSame('Critical', $metrics['database_queue']['backlog_status']);
        $this->assertSame('Critical', $metrics['status']);

        DB::table('health_jobs')->delete();
        Schema::dropIfExists('health_jobs');
        $missingMetrics = app(QueueHealthMetrics::class)->inspect();

        $this->assertNull($missingMetrics['database_queue']['ready_jobs']);
        $this->assertSame('Unavailable', $missingMetrics['database_queue']['backlog_status']);
        $this->assertSame('Critical', $missingMetrics['status']);
    }

    public function test_critical_queue_and_scheduler_states_dominate_overall_health(): void
    {
        $overallStatus = new \ReflectionMethod(SystemHealthMonitor::class, 'overallStatus');
        $overallStatus->setAccessible(true);
        $monitor = app(SystemHealthMonitor::class);
        $operational = ['status' => 'Operational'];
        $healthy = [
            'status' => 'Operational',
        ];

        $this->assertSame(
            'Critical',
            $overallStatus->invoke(
                $monitor,
                $operational,
                $operational,
                $operational,
                ['status' => 'Critical'],
                $healthy,
                false
            )
        );
        $this->assertSame(
            'Critical',
            $overallStatus->invoke(
                $monitor,
                $operational,
                $operational,
                $operational,
                $healthy,
                ['status' => 'Critical'],
                false
            )
        );
        $this->assertSame(
            'Warning',
            $overallStatus->invoke(
                $monitor,
                $operational,
                $operational,
                $operational,
                ['status' => 'Unknown'],
                $healthy,
                false
            )
        );
        $this->assertSame(
            'Warning',
            $overallStatus->invoke(
                $monitor,
                $operational,
                $operational,
                $operational,
                $healthy,
                ['status' => 'Warning'],
                false
            )
        );
    }

    private function createProcessHeartbeatTable(): void
    {
        Schema::create('process_heartbeats', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('role', 20);
            $table->string('instance_identifier', 191)->nullable();
            $table->string('hostname', 255)->nullable();
            $table->unsignedInteger('process_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    private function configureDatabaseQueue(string $queue = 'default', ?string $databaseConnection = null): void
    {
        $databaseConnection ??= (string) config('database.default');
        config([
            'queue.default' => 'health-database',
            'queue.connections.health-database' => [
                'driver' => 'database',
                'connection' => $databaseConnection,
                'table' => 'health_jobs',
                'queue' => $queue,
                'retry_after' => 60,
            ],
            'queue.failed.driver' => 'database',
            'queue.failed.database' => (string) config('database.default'),
            'queue.failed.table' => 'health_failed_jobs',
        ]);
    }

    private function createQueueJobsTable(): void
    {
        Schema::create('health_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
        });
    }

    private function createFailedJobsTable(): void
    {
        Schema::create('health_failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('failed_at');
        });
    }

    private function createScheduledTaskRunsTable(): void
    {
        Schema::create('scheduled_task_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('task_key', 100);
            $table->timestamp('scheduled_for');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->string('outcome', 20);
            $table->integer('exit_code')->nullable();
            $table->string('skip_reason', 100)->nullable();
            $table->timestamps();
        });
    }

    private function createScheduledTaskRunsTableForRecorder(): void
    {
        Schema::create('scheduled_task_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('run_uuid')->unique();
            $table->string('task_key', 100);
            $table->timestamp('scheduled_for');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->string('outcome', 20);
            $table->integer('exit_code')->nullable();
            $table->string('skip_reason', 100)->nullable();
            $table->string('error_class', 191)->nullable();
            $table->text('error_summary')->nullable();
            $table->uuid('scheduler_instance_id')->nullable();
            $table->string('release_id', 100)->nullable();
            $table->timestamps();
        });
    }

    private function insertHealthyExpectedSchedulerRuns(CarbonImmutable $now): void
    {
        $completedAt = $now->format('Y-m-d H:i:s');
        $createdAt = $now->subDay()->format('Y-m-d H:i:s');
        $slots = [
            ['vendors:deactivate-expired', '2026-03-15 00:00:00'],
            ['rental:send-payment-notifications', '2026-03-15 08:00:00'],
            ['rental-summary:retry-notifications', '2026-03-15 09:00:00'],
            ['rental:process-notification-outbox', '2026-03-15 10:08:00'],
            ['rental:process-notification-outbox', '2026-03-15 10:05:00'],
        ];

        foreach ($slots as [$taskKey, $scheduledFor]) {
            DB::table('scheduled_task_runs')->insert([
                'task_key' => $taskKey,
                'scheduled_for' => $scheduledFor,
                'started_at' => $scheduledFor,
                'completed_at' => $completedAt,
                'outcome' => 'success',
                'created_at' => $createdAt,
                'updated_at' => $completedAt,
            ]);
        }
    }

    private function schedulerMetricsWithTickAge(int $ageSeconds): array
    {
        config(['app.timezone' => 'Asia/Manila']);
        $now = CarbonImmutable::parse('2026-03-15 10:10:30', 'Asia/Manila');
        Carbon::setTestNow($now);
        $this->createProcessHeartbeatTable();
        $this->createScheduledTaskRunsTable();
        $this->insertHealthyExpectedSchedulerRuns($now);

        $tickAt = $now->subSeconds($ageSeconds)->format('Y-m-d H:i:s');
        DB::table('process_heartbeats')->insert([
            'id' => (string) Str::uuid(),
            'role' => 'scheduler',
            'started_at' => $tickAt,
            'heartbeat_at' => $tickAt,
            'stopped_at' => $tickAt,
        ]);

        return app(SchedulerHealthMetrics::class)->inspect();
    }

    private function insertRun(string $taskKey, string $scheduledFor, string $createdAt, string $completedAt): void
    {
        DB::table('scheduled_task_runs')->insert([
            'task_key' => $taskKey,
            'scheduled_for' => $scheduledFor,
            'started_at' => $createdAt,
            'completed_at' => $completedAt,
            'outcome' => 'success',
            'created_at' => $createdAt,
            'updated_at' => $completedAt,
        ]);
    }

    private function insertReadyJobs(int $count, int $availableAt): void
    {
        $batch = [];
        for ($index = 0; $index < $count; $index++) {
            $batch[] = [
                'queue' => 'default',
                'reserved_at' => null,
                'available_at' => $availableAt,
            ];
        }

        foreach (array_chunk($batch, 100) as $rows) {
            DB::table('health_jobs')->insert($rows);
        }
    }
}
