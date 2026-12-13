<?php

namespace App\Support;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use UnitEnum;
use WeakMap;

final class ScheduledTaskRunRecorder
{
    private const COMMAND_TASK_KEYS = [
        'vendors:deactivate-expired' => 'vendors:deactivate-expired',
        'rental:send-payment-notifications' => 'rental:send-payment-notifications',
        'rental-summary:retry-notifications' => 'rental-summary:retry-notifications',
        'rental:process-notification-outbox --limit=20' => 'rental:process-notification-outbox',
    ];

    private const FOREGROUND_TASK_ABANDONMENT_GRACE_SECONDS = [
        'vendors:deactivate-expired' => 172800,
        'rental:send-payment-notifications' => 172800,
        'rental-summary:retry-notifications' => 10800,
        'rental:process-notification-outbox' => 1800,
    ];

    private const ERROR_LOG_INTERVAL_SECONDS = 300;

    private WeakMap $runs;

    private ?string $lastRecoveryMinute = null;

    private array $lastLoggedErrors = [];

    public function __construct(
        private readonly ProcessHeartbeatRecorder $processHeartbeats
    ) {
        $this->runs = new WeakMap;
    }

    public function starting(ScheduledTaskStarting $event): void
    {
        $this->recoverAbandonedRuns();

        $taskKey = $this->taskKey($event->task);
        if ($taskKey === null) {
            $this->logUnmappedTask($event->task);

            return;
        }

        $scheduledFor = $this->scheduledFor($event->task);
        $schedulerTickId = $this->processHeartbeats->currentSchedulerTickId();
        $state = [
            'run_uuid' => (string) Str::uuid(),
            'task_key' => $taskKey,
            'scheduled_for' => $scheduledFor,
            'scheduler_tick_id' => $schedulerTickId,
            'scheduler_instance_id' => $event->task->runInBackground
                ? null
                : $schedulerTickId,
            'outcome' => 'running',
            'failure_event_recorded' => false,
        ];
        $this->runs[$event->task] = $state;

        $now = $this->timestamp();

        try {
            DB::table('scheduled_task_runs')->insert([
                'run_uuid' => $state['run_uuid'],
                'task_key' => $taskKey,
                'scheduled_for' => $scheduledFor,
                'started_at' => $now,
                'outcome' => 'running',
                'scheduler_instance_id' => $state['scheduler_instance_id'],
                'release_id' => $this->releaseId(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $exception) {
            $this->logPersistenceFailure('start', $taskKey, $exception);
        }
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        $state = $this->runs[$event->task] ?? null;
        if (! is_array($state)) {
            $this->logUncorrelatedEvent('finished', $event->task);

            return;
        }

        if ($state['outcome'] !== 'running' && $state['outcome'] !== 'abandoned') {
            return;
        }

        $skippedForOverlap = $event->task->skippedBecauseOverlapping;
        $exitCode = $this->exitCode($event->task);
        $outcome = $skippedForOverlap
            ? 'skipped'
            : ($exitCode === 0 ? 'success' : 'failure');
        $now = $this->timestamp();

        $values = [
            'completed_at' => $now,
            'duration_ms' => $this->durationMilliseconds($event->runtime),
            'outcome' => $outcome,
            'exit_code' => $exitCode,
            'skip_reason' => $skippedForOverlap ? 'overlap_prevented' : null,
            'error_summary' => $outcome === 'failure'
                ? 'Scheduled command did not finish with a successful exit code.'
                : null,
            'updated_at' => $now,
        ];

        $updated = $this->updateRun(
            $state,
            $values,
            ['running', 'abandoned'],
            'finished'
        );

        if ($updated) {
            $state['outcome'] = $outcome;
            $this->runs[$event->task] = $state;
        }
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        $state = $this->runs[$event->task] ?? null;
        if (! is_array($state)) {
            $this->logUncorrelatedEvent('failed', $event->task);

            return;
        }

        if ($state['failure_event_recorded'] || $state['outcome'] === 'skipped') {
            return;
        }

        $now = $this->timestamp();
        $updated = $this->updateRun(
            $state,
            [
                'completed_at' => $now,
                'duration_ms' => $event->runtime === null
                    ? null
                    : $this->durationMilliseconds($event->runtime),
                'outcome' => 'failure',
                'exit_code' => $this->exitCode($event->task),
                'error_class' => substr($event->exception::class, 0, 191),
                'error_summary' => 'Scheduled task raised an exception.',
                'updated_at' => $now,
            ],
            ['running', 'success', 'failure', 'abandoned'],
            'failed'
        );

        if ($updated) {
            $state['outcome'] = 'failure';
            $state['failure_event_recorded'] = true;
            $this->runs[$event->task] = $state;
        }
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        $this->recoverAbandonedRuns();

        $taskKey = $this->taskKey($event->task);
        if ($taskKey === null) {
            $this->logUnmappedTask($event->task);

            return;
        }

        $scheduledFor = $this->scheduledFor($event->task);
        $now = $this->timestamp();
        $runUuid = (string) Str::uuid();

        try {
            DB::table('scheduled_task_runs')->insert([
                'run_uuid' => $runUuid,
                'task_key' => $taskKey,
                'scheduled_for' => $scheduledFor,
                'completed_at' => $now,
                'outcome' => 'skipped',
                'skip_reason' => $this->skipReason($event->reason),
                'scheduler_instance_id' => $this->processHeartbeats->currentSchedulerTickId(),
                'release_id' => $this->releaseId(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $exception) {
            $this->logPersistenceFailure('skipped', $taskKey, $exception);
        }
    }

    public function schedulerTickFinished(?string $schedulerTickId): void
    {
        if ($schedulerTickId === null) {
            return;
        }

        foreach ($this->runs as $task => $state) {
            if (($state['scheduler_tick_id'] ?? null) === $schedulerTickId) {
                unset($this->runs[$task]);
            }
        }
    }

    private function updateRun(
        array $state,
        array $values,
        array $allowedOutcomes,
        string $operation
    ): bool {
        try {
            $updated = DB::table('scheduled_task_runs')
                ->where('run_uuid', $state['run_uuid'])
                ->whereIn('outcome', $allowedOutcomes)
                ->update($values);

            if ($updated > 0) {
                return true;
            }

            if (in_array($state['outcome'], $allowedOutcomes, true)) {
                $this->logMissingRun($operation, $state['task_key']);
            }
        } catch (Throwable $exception) {
            $this->logPersistenceFailure($operation, $state['task_key'], $exception);
        }

        return false;
    }

    private function recoverAbandonedRuns(): void
    {
        $minute = CarbonImmutable::now((string) config('app.timezone', 'UTC'))
            ->startOfMinute()
            ->format('Y-m-d H:i:s');

        if ($this->lastRecoveryMinute === $minute) {
            return;
        }

        $this->lastRecoveryMinute = $minute;
        $now = $this->timestamp();

        foreach (self::FOREGROUND_TASK_ABANDONMENT_GRACE_SECONDS as $taskKey => $graceSeconds) {
            $cutoff = CarbonImmutable::now((string) config('app.timezone', 'UTC'))
                ->subSeconds($graceSeconds)
                ->format('Y-m-d H:i:s');

            try {
                $unresolvedCount = DB::table('scheduled_task_runs')
                    ->where('task_key', $taskKey)
                    ->where('outcome', 'running')
                    ->whereNull('completed_at')
                    ->where('scheduled_for', '<', $cutoff)
                    ->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('process_heartbeats')
                            ->whereColumn(
                                'process_heartbeats.id',
                                'scheduled_task_runs.scheduler_instance_id'
                            )
                            ->where('process_heartbeats.role', 'scheduler')
                            ->whereNotNull('process_heartbeats.stopped_at');
                    })
                    ->count();

                if ($unresolvedCount > 0) {
                    $this->logUnresolvedRuns($taskKey, $unresolvedCount);
                }

                DB::table('scheduled_task_runs')
                    ->where('task_key', $taskKey)
                    ->where('outcome', 'running')
                    ->whereNull('completed_at')
                    ->where('scheduled_for', '<', $cutoff)
                    ->whereNotNull('scheduler_instance_id')
                    ->whereExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('process_heartbeats')
                            ->whereColumn(
                                'process_heartbeats.id',
                                'scheduled_task_runs.scheduler_instance_id'
                            )
                            ->where('process_heartbeats.role', 'scheduler')
                            ->whereNotNull('process_heartbeats.stopped_at');
                    })
                    ->update([
                        'outcome' => 'abandoned',
                        'completed_at' => $now,
                        'error_summary' => 'The scheduler tick ended without a task completion record.',
                        'updated_at' => $now,
                    ]);
            } catch (Throwable $exception) {
                $this->logPersistenceFailure('abandoned_recovery', $taskKey, $exception);
            }
        }
    }

    private function taskKey(ScheduledEvent $task): ?string
    {
        if (! is_string($task->command)) {
            return null;
        }

        $command = trim(ScheduledEvent::normalizeCommand($task->command));

        foreach (self::COMMAND_TASK_KEYS as $signature => $taskKey) {
            if ($command === $signature || str_ends_with($command, ' '.$signature)) {
                return $taskKey;
            }
        }

        return null;
    }

    private function scheduledFor(ScheduledEvent $task): string
    {
        $timezone = $task->timezone ?: (string) config('app.timezone', 'UTC');

        return CarbonImmutable::now($timezone)
            ->startOfMinute()
            ->format('Y-m-d H:i:s');
    }

    private function skipReason(mixed $reason): string
    {
        if ($reason instanceof BackedEnum) {
            $value = (string) $reason->value;
        } elseif ($reason instanceof UnitEnum) {
            $value = $reason->name;
        } elseif (is_string($reason)) {
            $value = $reason;
        } else {
            $value = 'unspecified';
        }

        $safe = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $value);

        return is_string($safe) && $safe !== '' ? substr($safe, 0, 100) : 'unspecified';
    }

    private function exitCode(ScheduledEvent $task): ?int
    {
        return is_int($task->exitCode) ? $task->exitCode : null;
    }

    private function durationMilliseconds(?float $runtime): ?int
    {
        return $runtime === null || ! is_finite($runtime)
            ? null
            : max(0, (int) round($runtime * 1000));
    }

    private function releaseId(): ?string
    {
        $release = getenv('APP_RELEASE_ID');
        if (! is_string($release) || $release === '') {
            return null;
        }

        $safe = preg_replace('/[^A-Za-z0-9._:-]/', '', $release);

        return is_string($safe) && $safe !== '' ? substr($safe, 0, 100) : null;
    }

    private function timestamp(): string
    {
        return CarbonImmutable::now((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
    }

    private function logUnmappedTask(ScheduledEvent $task): void
    {
        Log::warning('Scheduled task observability encountered an unregistered task.', [
            'event_type' => $task::class,
        ]);
    }

    private function logUncorrelatedEvent(string $operation, ScheduledEvent $task): void
    {
        $this->logPersistenceFailure(
            $operation.'_uncorrelated',
            null,
            new \RuntimeException('Scheduled task event had no correlated start record.')
        );
    }

    private function logMissingRun(string $operation, string $taskKey): void
    {
        $this->logPersistenceFailure(
            $operation.'_missing_run',
            $taskKey,
            new \RuntimeException('Scheduled task run record was not updated.')
        );
    }

    private function logUnresolvedRuns(string $taskKey, int $count): void
    {
        $key = 'unresolved:'.$taskKey;
        $now = microtime(true);

        if (
            isset($this->lastLoggedErrors[$key])
            && $now - $this->lastLoggedErrors[$key] < self::ERROR_LOG_INTERVAL_SECONDS
        ) {
            return;
        }

        $this->lastLoggedErrors[$key] = $now;

        Log::warning('Scheduled task runs remain unresolved; process termination could not be established.', [
            'task_key' => $taskKey,
            'unresolved_runs' => $count,
        ]);
    }

    private function logPersistenceFailure(
        string $operation,
        ?string $taskKey,
        Throwable $exception
    ): void {
        $key = $operation.':'.($taskKey ?? 'unknown');
        $now = microtime(true);

        if (
            isset($this->lastLoggedErrors[$key])
            && $now - $this->lastLoggedErrors[$key] < self::ERROR_LOG_INTERVAL_SECONDS
        ) {
            return;
        }

        $this->lastLoggedErrors[$key] = $now;

        Log::error('Scheduled task observability persistence failed.', [
            'operation' => $operation,
            'task_key' => $taskKey,
            'exception' => $exception::class,
        ]);
    }
}
