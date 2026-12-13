<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobPopped;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class ProcessHeartbeatRecorder
{
    private const HEARTBEAT_INTERVAL_SECONDS = 30;

    private const ERROR_LOG_INTERVAL_SECONDS = 300;

    private const DATABASE_QUEUE_NAME_MAX_LENGTH = 255;

    private ?string $workerId = null;

    private ?string $workerStartedAt = null;

    private ?string $workerConnectionName = null;

    private array $workerMetadata = [];

    private int $workerTimeoutSeconds = 0;

    private int $workerRetryAfterSeconds = 0;

    private int $workerSleepSeconds = 0;

    private bool $workerMetadataNeedsRefresh = false;

    private bool $workerRowExists = false;

    private ?float $lastWorkerWriteAttemptAt = null;

    private ?string $schedulerTickId = null;

    private ?string $schedulerTickStartedAt = null;

    private bool $schedulerTickRowExists = false;

    private array $lastLoggedErrors = [];

    public function workerStarted(WorkerStarting $event): void
    {
        $this->workerId = (string) Str::uuid();
        $this->workerStartedAt = $this->timestamp();
        $this->workerConnectionName = (string) $event->connectionName;
        $options = $event->workerOptions;
        $this->workerTimeoutSeconds = is_int($options?->timeout ?? null)
            ? $options->timeout
            : 0;
        $this->workerSleepSeconds = is_int($options?->sleep ?? null)
            ? $options->sleep
            : 0;
        $retryAfter = config("queue.connections.{$this->workerConnectionName}.retry_after");
        $this->workerRetryAfterSeconds = is_numeric($retryAfter)
            ? max(0, (int) $retryAfter)
            : 0;
        $queueNames = $this->safeQueueNames($event->queue);
        $this->workerMetadata = [
            'connection' => $this->safeValue($event->connectionName, 100),
            'queue' => $event->queue,
            'queue_names' => $queueNames,
            'queue_names_complete' => $this->queueListCanBeObservedExactly(
                $event->queue,
                $queueNames
            ),
            'worker_options' => $this->workerOptions($event),
            'heartbeat_contract' => 'loop_and_job_boundaries; stale does not prove process death',
            'heartbeat_stale_after_seconds' => $this->workerStaleAfterSeconds(
                $this->workerTimeoutSeconds
            ),
            'active_job_timeout_seconds' => null,
        ];
        $this->workerMetadataNeedsRefresh = false;
        $this->workerRowExists = false;
        $this->lastWorkerWriteAttemptAt = $this->monotonicTime();

        $this->writeWorkerHeartbeat(null, 'started');
    }

    public function workerLooping(Looping $event): void
    {
        if (
            $this->workerId === null
            || $this->workerStartedAt === null
            || (string) $event->connectionName !== $this->workerConnectionName
            || (
                ! $this->workerMetadataNeedsRefresh
                && ! $this->heartbeatIntervalElapsed($this->lastWorkerWriteAttemptAt)
            )
        ) {
            return;
        }

        $this->lastWorkerWriteAttemptAt = $this->monotonicTime();
        $this->writeWorkerHeartbeat(null, 'heartbeat');
    }

    public function workerStopped(WorkerStopping $event): void
    {
        if (
            $event->reason === WorkerStopReason::TimedOut
            || ! $this->isCurrentWorkerConnection((string) $event->connectionName)
        ) {
            return;
        }

        $this->lastWorkerWriteAttemptAt = $this->monotonicTime();
        $this->writeWorkerHeartbeat($this->timestamp(), 'stopped');
    }

    public function workerJobPopped(JobPopped $event): void
    {
        if ($event->job === null) {
            return;
        }

        $this->updateWorkerJobTimeout(
            (string) $event->connectionName,
            $event->job->timeout(),
            persistBeforeTimeout: true
        );
    }

    public function workerJobProcessing(JobProcessing $event): void
    {
        $this->updateWorkerJobTimeout(
            (string) $event->connectionName,
            $event->job->timeout(),
            persistBeforeTimeout: false
        );
    }

    public function workerJobProcessed(JobProcessed $event): void
    {
        $this->workerJobFinished($event->connectionName);
    }

    public function workerJobExceptionOccurred(JobExceptionOccurred $event): void
    {
        $this->workerJobFinished($event->connectionName);
    }

    public function schedulerCommandStarting(CommandStarting $event): void
    {
        if ($event->command !== 'schedule:run' || $this->schedulerTickId !== null) {
            return;
        }

        $this->schedulerTickId = (string) Str::uuid();
        $this->schedulerTickStartedAt = $this->timestamp();
        $this->schedulerTickRowExists = false;

        $this->writeSchedulerHeartbeat(null, 'tick_started');
    }

    public function schedulerCommandFinished(CommandFinished $event): void
    {
        if ($event->command !== 'schedule:run' || $this->schedulerTickId === null) {
            return;
        }

        $this->writeSchedulerHeartbeat($this->timestamp(), 'tick_finished');
        $this->schedulerTickId = null;
        $this->schedulerTickStartedAt = null;
        $this->schedulerTickRowExists = false;
    }

    public function currentSchedulerTickId(): ?string
    {
        return $this->schedulerTickId;
    }

    private function writeWorkerHeartbeat(?string $stoppedAt, string $operation): void
    {
        if ($this->workerId === null || $this->workerStartedAt === null) {
            return;
        }

        $now = $this->timestamp();
        $values = [
            'heartbeat_at' => $now,
            'stopped_at' => $stoppedAt,
            'metadata' => $this->encodeMetadata($this->workerMetadata),
            'updated_at' => $now,
        ];

        try {
            if (! $this->workerRowExists) {
                DB::table('process_heartbeats')->insert([
                    'id' => $this->workerId,
                    'role' => 'worker',
                    'instance_identifier' => $this->instanceIdentifier(),
                    'hostname' => $this->hostname(),
                    'process_id' => $this->processId(),
                    'started_at' => $this->workerStartedAt,
                    ...$values,
                    'created_at' => $this->workerStartedAt,
                ]);
                $this->workerRowExists = true;
                $this->workerMetadataNeedsRefresh = false;

                return;
            }

            $updated = DB::table('process_heartbeats')
                ->where('id', $this->workerId)
                ->update($values);

            if ($updated === 0 && ! DB::table('process_heartbeats')->where('id', $this->workerId)->exists()) {
                $this->workerRowExists = false;
                $this->writeWorkerHeartbeat($stoppedAt, $operation);
            } elseif ($updated > 0) {
                $this->workerMetadataNeedsRefresh = false;
            }
        } catch (Throwable $exception) {
            $this->logPersistenceFailure('worker', $operation, $exception);
        }
    }

    private function writeSchedulerHeartbeat(?string $stoppedAt, string $operation): void
    {
        if ($this->schedulerTickId === null || $this->schedulerTickStartedAt === null) {
            return;
        }

        $now = $this->timestamp();
        $values = [
            'heartbeat_at' => $now,
            'stopped_at' => $stoppedAt,
            'metadata' => $this->encodeMetadata([
                'activity' => 'schedule:run tick',
                'heartbeat_contract' => 'lifecycle_only',
                'completion_source' => $stoppedAt === null ? null : 'command_finished',
            ]),
            'updated_at' => $now,
        ];

        try {
            if (! $this->schedulerTickRowExists) {
                DB::table('process_heartbeats')->insert([
                    'id' => $this->schedulerTickId,
                    'role' => 'scheduler',
                    'instance_identifier' => $this->instanceIdentifier(),
                    'hostname' => $this->hostname(),
                    'process_id' => $this->processId(),
                    'started_at' => $this->schedulerTickStartedAt,
                    ...$values,
                    'created_at' => $this->schedulerTickStartedAt,
                ]);
                $this->schedulerTickRowExists = true;

                return;
            }

            $updated = DB::table('process_heartbeats')
                ->where('id', $this->schedulerTickId)
                ->update($values);

            if ($updated === 0
                && ! DB::table('process_heartbeats')->where('id', $this->schedulerTickId)->exists()) {
                $this->schedulerTickRowExists = false;
                $this->writeSchedulerHeartbeat($stoppedAt, $operation);
            }
        } catch (Throwable $exception) {
            $this->logPersistenceFailure('scheduler', $operation, $exception);
        }
    }

    private function workerJobFinished(string $connectionName): void
    {
        if (! $this->isCurrentWorkerConnection($connectionName)) {
            return;
        }

        $staleAfter = $this->workerStaleAfterSeconds($this->workerTimeoutSeconds);
        $metadataChanged = $staleAfter !== $this->workerMetadata['heartbeat_stale_after_seconds'];
        $this->workerMetadata['active_job_timeout_seconds'] = null;
        $this->workerMetadata['heartbeat_stale_after_seconds'] = $staleAfter;
        $this->workerMetadataNeedsRefresh = $this->workerMetadataNeedsRefresh || $metadataChanged;
    }

    private function updateWorkerJobTimeout(
        string $connectionName,
        ?int $jobTimeout,
        bool $persistBeforeTimeout
    ): void {
        if (! $this->isCurrentWorkerConnection($connectionName)) {
            return;
        }

        $effectiveTimeout = $jobTimeout ?? $this->workerTimeoutSeconds;
        $staleAfter = $this->workerStaleAfterSeconds($effectiveTimeout);
        $metadataChanged = $staleAfter !== $this->workerMetadata['heartbeat_stale_after_seconds'];
        $this->workerMetadata['active_job_timeout_seconds'] = $effectiveTimeout > 0
            ? $effectiveTimeout
            : null;
        $this->workerMetadata['heartbeat_stale_after_seconds'] = $staleAfter;
        $this->workerMetadataNeedsRefresh = $this->workerMetadataNeedsRefresh || $metadataChanged;

        if (
            $persistBeforeTimeout
            && (
                $this->workerMetadataNeedsRefresh
                || $this->heartbeatIntervalElapsed($this->lastWorkerWriteAttemptAt)
            )
        ) {
            $this->lastWorkerWriteAttemptAt = $this->monotonicTime();
            $this->writeWorkerHeartbeat(null, 'job_popped');
        }
    }

    private function isCurrentWorkerConnection(string $connectionName): bool
    {
        return $this->workerId !== null
            && $this->workerStartedAt !== null
            && $connectionName === $this->workerConnectionName;
    }

    private function workerStaleAfterSeconds(int $jobTimeoutSeconds): ?int
    {
        if ($jobTimeoutSeconds <= 0) {
            return null;
        }

        $timeout = max($this->workerTimeoutSeconds, $jobTimeoutSeconds);

        return $timeout
            + $this->workerRetryAfterSeconds
            + $this->workerSleepSeconds
            + (2 * self::HEARTBEAT_INTERVAL_SECONDS);
    }

    private function workerOptions(WorkerStarting $event): array
    {
        $options = $event->workerOptions;

        if ($options === null) {
            return [];
        }

        return [
            'sleep' => $options->sleep,
            'rest' => $options->rest,
            'timeout' => $options->timeout,
            'max_tries' => $options->maxTries,
        ];
    }

    private function instanceIdentifier(): ?string
    {
        $identifier = getenv('APP_INSTANCE_ID');

        return is_string($identifier) ? $this->safeValue($identifier, 191) : null;
    }

    private function hostname(): ?string
    {
        $hostname = gethostname();

        return is_string($hostname) ? $this->safeValue($hostname, 255) : null;
    }

    private function processId(): ?int
    {
        $processId = getmypid();

        return is_int($processId) && $processId > 0 ? $processId : null;
    }

    private function safeValue(mixed $value, int $limit): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $safe = preg_replace('/[^A-Za-z0-9._:-]/', '', $value);

        return is_string($safe) && $safe !== '' ? substr($safe, 0, $limit) : null;
    }

    private function safeQueueNames(mixed $value): array
    {
        if (! is_string($value) || $value === '') {
            return [];
        }

        $queues = [];
        foreach (explode(',', $value) as $queue) {
            $queue = trim($queue);
            if ($queue !== '') {
                $queues[] = $queue;
            }
        }

        return array_values(array_unique($queues));
    }

    private function queueNamesFitDatabaseColumn(array $queueNames): bool
    {
        if ($queueNames === []) {
            return false;
        }

        foreach ($queueNames as $queueName) {
            if (
                ! is_string($queueName)
                || preg_match('//u', $queueName) !== 1
                || mb_strlen($queueName, 'UTF-8') > self::DATABASE_QUEUE_NAME_MAX_LENGTH
            ) {
                return false;
            }
        }

        return true;
    }

    private function queueListCanBeObservedExactly(mixed $value, array $queueNames): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }

        foreach (explode(',', $value) as $queueName) {
            if ($queueName === '' || $queueName !== trim($queueName)) {
                return false;
            }
        }

        return $this->queueNamesFitDatabaseColumn($queueNames);
    }

    private function encodeMetadata(array $metadata): string
    {
        return json_encode($metadata, JSON_THROW_ON_ERROR);
    }

    private function timestamp(): string
    {
        return CarbonImmutable::now((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
    }

    private function heartbeatIntervalElapsed(?float $lastAttemptAt): bool
    {
        return $lastAttemptAt === null
            || $this->monotonicTime() - $lastAttemptAt >= self::HEARTBEAT_INTERVAL_SECONDS;
    }

    private function monotonicTime(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    private function logPersistenceFailure(string $role, string $operation, Throwable $exception): void
    {
        $key = $role.':'.$operation;
        $now = $this->monotonicTime();

        if (
            isset($this->lastLoggedErrors[$key])
            && $now - $this->lastLoggedErrors[$key] < self::ERROR_LOG_INTERVAL_SECONDS
        ) {
            return;
        }

        $this->lastLoggedErrors[$key] = $now;

        Log::error('Process heartbeat persistence failed.', [
            'role' => $role,
            'operation' => $operation,
            'exception' => $exception::class,
        ]);
    }
}
