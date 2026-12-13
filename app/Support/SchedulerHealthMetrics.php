<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class SchedulerHealthMetrics
{
    private const RECENT_RUN_WINDOW_HOURS = 24;

    private const RECENT_EXECUTION_LIMIT = 20;

    private const TICK_FRESHNESS_SECONDS = 120;

    private const TASKS = [
        'vendors:deactivate-expired' => [
            'frequency' => 'daily_midnight',
            'warning_grace_seconds' => 3600,
            'critical_grace_seconds' => null,
            'on_one_server' => false,
        ],
        'rental:send-payment-notifications' => [
            'frequency' => 'daily_0800',
            'warning_grace_seconds' => 900,
            'critical_grace_seconds' => 3600,
            'on_one_server' => false,
        ],
        'rental-summary:retry-notifications' => [
            'frequency' => 'hourly',
            'warning_grace_seconds' => 900,
            'critical_grace_seconds' => 3600,
            'on_one_server' => false,
        ],
        'rental:process-notification-outbox' => [
            'frequency' => 'every_minute',
            'warning_grace_seconds' => 120,
            'critical_grace_seconds' => 300,
            'on_one_server' => true,
        ],
    ];

    public function inspect(): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $now = CarbonImmutable::now($timezone);
        $latestTick = $this->latestTick($now, $timezone);
        $runs = $this->runMetrics($now, $timezone);
        $status = $this->schedulerStatus($latestTick, $runs);

        return [
            'status' => $status,
            'latest_tick' => $latestTick,
            'recent_run_counts' => $runs['recent_counts'],
            'unresolved_running_count' => $runs['unresolved_running_count'],
            'overdue_unresolved_count' => $runs['overdue_unresolved_count'],
            'expected_slots' => $runs['expected_slots'],
            'missed_slots_warning_count' => $runs['missed_slots_warning_count'],
            'missed_slots_critical_count' => $runs['missed_slots_critical_count'],
            'monitoring_baseline' => $runs['monitoring_baseline'],
            'recent_executions' => $runs['recent_executions'],
            'message' => $this->schedulerMessage($status, $latestTick, $runs),
        ];
    }

    private function latestTick(CarbonImmutable $now, string $timezone): array
    {
        try {
            if (! Schema::hasTable('process_heartbeats')) {
                return [
                    'status' => 'Unknown',
                    'started_at' => null,
                    'heartbeat_at' => null,
                    'stopped_at' => null,
                    'age_seconds' => null,
                    'state' => 'Unavailable (scheduler heartbeat schema missing)',
                    'freshness' => 'Unknown',
                    'message' => 'Scheduler tick metrics are unavailable until the heartbeat schema is applied.',
                ];
            }

            $tick = DB::table('process_heartbeats')
                ->where('role', 'scheduler')
                ->orderByDesc('started_at')
                ->first(['started_at', 'heartbeat_at', 'stopped_at']);

            if ($tick === null) {
                return [
                    'status' => 'Unknown',
                    'started_at' => null,
                    'heartbeat_at' => null,
                    'stopped_at' => null,
                    'age_seconds' => null,
                    'state' => 'No scheduler tick recorded',
                    'freshness' => 'Unknown',
                    'message' => 'No schedule:run tick has recorded lifecycle evidence.',
                ];
            }

            $startedAt = CarbonImmutable::parse((string) $tick->started_at, $timezone);
            $heartbeatAt = CarbonImmutable::parse((string) $tick->heartbeat_at, $timezone);
            $age = max(0, $now->getTimestamp() - $heartbeatAt->getTimestamp());
            $completedAt = $tick->stopped_at === null
                ? null
                : CarbonImmutable::parse((string) $tick->stopped_at, $timezone);
            $isFresh = $age <= self::TICK_FRESHNESS_SECONDS;

            return [
                'status' => $isFresh ? 'Operational' : 'Warning',
                'started_at' => $startedAt,
                'heartbeat_at' => $heartbeatAt,
                'stopped_at' => $completedAt,
                'age_seconds' => $age,
                'state' => $completedAt === null
                    ? 'Unfinished (termination unconfirmed)'
                    : 'Completed',
                'freshness' => $isFresh
                    ? 'Recent tick evidence'
                    : 'Stale tick evidence; does not establish parent scheduler process liveness',
                'message' => $isFresh
                    ? null
                    : 'The latest scheduler tick is older than 120 seconds; this does not prove the schedule:work parent process has terminated.',
            ];
        } catch (Throwable) {
            return [
                'status' => 'Unknown',
                'started_at' => null,
                'heartbeat_at' => null,
                'stopped_at' => null,
                'age_seconds' => null,
                'state' => 'Unknown',
                'freshness' => 'Unknown',
                'message' => 'Scheduler tick metrics could not be read.',
            ];
        }
    }

    private function runMetrics(CarbonImmutable $now, string $timezone): array
    {
        $empty = [
            'status' => 'Unknown',
            'recent_counts' => [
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
                'message' => 'Scheduled-task run metrics are unavailable until the run schema is applied.',
            ],
            'recent_executions' => [],
            'message' => 'Scheduled-task run metrics are unavailable until the run schema is applied.',
        ];

        try {
            if (! Schema::hasTable('scheduled_task_runs')) {
                return $empty;
            }

            $keys = array_keys(self::TASKS);
            $recentSince = $now->subHours(self::RECENT_RUN_WINDOW_HOURS)->format('Y-m-d H:i:s');
            $recentCounts = [
                'success' => 0,
                'failure' => 0,
                'skipped' => 0,
                'abandoned' => 0,
            ];

            $counts = DB::table('scheduled_task_runs')
                ->whereIn('task_key', $keys)
                ->where('completed_at', '>=', $recentSince)
                ->select('outcome')
                ->selectRaw('COUNT(*) AS run_count')
                ->groupBy('outcome')
                ->get();

            foreach ($counts as $count) {
                if (array_key_exists($count->outcome, $recentCounts)) {
                    $recentCounts[$count->outcome] = (int) $count->run_count;
                }
            }

            $unresolvedRunning = (int) DB::table('scheduled_task_runs')
                ->whereIn('task_key', $keys)
                ->where('outcome', 'running')
                ->whereNull('completed_at')
                ->count();
            $overdueUnresolved = $this->overdueUnresolvedCount($now);
            $baselineValue = DB::table('scheduled_task_runs')
                ->whereIn('task_key', $keys)
                ->whereNotNull('created_at')
                ->min('created_at');
            $baselineAt = is_string($baselineValue)
                ? CarbonImmutable::parse($baselineValue, $timezone)
                : null;
            $expectedSlots = $baselineAt === null
                ? []
                : $this->expectedSlots($now, $timezone, $baselineAt);
            $recentExecutions = $this->recentExecutions($keys, $timezone);
            $monitoringBaseline = [
                'status' => $baselineAt === null ? 'Insufficient' : 'Established',
                'observed_at' => $baselineAt,
                'message' => $baselineAt === null
                    ? 'Insufficient monitoring history; missed slots are not evaluated until a scheduled-run record establishes the baseline.'
                    : null,
            ];

            return [
                'status' => $baselineAt === null ? 'Insufficient' : 'Operational',
                'recent_counts' => $recentCounts,
                'unresolved_running_count' => $unresolvedRunning,
                'overdue_unresolved_count' => $overdueUnresolved,
                'expected_slots' => $expectedSlots,
                'missed_slots_warning_count' => $baselineAt === null
                    ? null
                    : count(array_filter(
                        $expectedSlots,
                        static fn (array $slot): bool => $slot['warning_slot_status'] === 'missed'
                    )),
                'missed_slots_critical_count' => $baselineAt === null
                    ? null
                    : count(array_filter(
                        $expectedSlots,
                        static fn (array $slot): bool => $slot['critical_slot_status'] === 'missed'
                    )),
                'monitoring_baseline' => $monitoringBaseline,
                'recent_executions' => $recentExecutions,
                'message' => $monitoringBaseline['message'],
            ];
        } catch (Throwable) {
            return [
                ...$empty,
                'message' => 'Scheduled-task run metrics could not be read.',
            ];
        }
    }

    private function expectedSlots(
        CarbonImmutable $now,
        string $timezone,
        CarbonImmutable $baselineAt
    ): array
    {
        $slots = [];
        $lookup = [];

        foreach (self::TASKS as $taskKey => $definition) {
            $warningSlot = $this->lastExpectedSlot(
                $now->subSeconds($definition['warning_grace_seconds']),
                $definition['frequency']
            );
            $criticalSlot = $definition['critical_grace_seconds'] === null
                ? null
                : $this->lastExpectedSlot(
                    $now->subSeconds($definition['critical_grace_seconds']),
                    $definition['frequency']
                );
            $warningKey = $warningSlot->format('Y-m-d H:i:s');
            $criticalKey = $criticalSlot?->format('Y-m-d H:i:s');
            $lookup[$taskKey] = [
                'definition' => $definition,
                'warning_slot' => $warningKey,
                'critical_slot' => $criticalKey,
            ];
            $slots[$taskKey] = array_values(array_unique(array_filter([$warningKey, $criticalKey])));
        }

        $outcomes = $this->slotOutcomes($slots, $timezone);
        $expected = [];

        foreach ($lookup as $taskKey => $candidate) {
            $warningSlot = CarbonImmutable::createFromFormat(
                'Y-m-d H:i:s',
                $candidate['warning_slot'],
                $timezone
            );
            $warningEligible = $warningSlot->greaterThanOrEqualTo($baselineAt);
            $warningState = $warningEligible
                ? ($outcomes[$taskKey][$candidate['warning_slot']] ?? 'missed')
                : 'insufficient_history';
            $criticalSlot = $candidate['critical_slot'] === null
                ? null
                : CarbonImmutable::createFromFormat('Y-m-d H:i:s', $candidate['critical_slot'], $timezone);
            $criticalEligible = $criticalSlot !== null
                && $criticalSlot->greaterThanOrEqualTo($baselineAt);
            $criticalState = $criticalSlot === null
                ? null
                : ($criticalEligible
                    ? ($outcomes[$taskKey][$candidate['critical_slot']] ?? 'missed')
                    : 'insufficient_history');
            $slotStatus = 'Unknown';

            if ($criticalEligible && $criticalState !== 'success') {
                $slotStatus = 'Critical';
            } elseif ($warningEligible && $warningState !== 'success') {
                $slotStatus = 'Warning';
            } elseif ($warningEligible || $criticalEligible) {
                $slotStatus = 'Operational';
            }

            $expected[$taskKey] = [
                'expected_slot_at' => $warningSlot,
                'warning_grace_seconds' => $candidate['definition']['warning_grace_seconds'],
                'critical_grace_seconds' => $candidate['definition']['critical_grace_seconds'],
                'warning_slot_status' => $warningState,
                'critical_slot_at' => $criticalSlot,
                'critical_slot_status' => $criticalState,
                'on_one_server' => $candidate['definition']['on_one_server'],
                'status' => $slotStatus,
            ];
        }

        return $expected;
    }

    private function slotOutcomes(array $slots, string $timezone): array
    {
        $query = DB::table('scheduled_task_runs')
            ->whereIn('task_key', array_keys($slots))
            ->select(['task_key', 'scheduled_for'])
            ->selectRaw(
                'SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS successful_runs, '
                .'SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS failed_runs, '
                .'SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS skipped_runs, '
                .'SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS abandoned_runs, '
                .'SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS running_runs',
                ['success', 'failure', 'skipped', 'abandoned', 'running']
            )
            ->groupBy('task_key', 'scheduled_for')
            ->where(function ($query) use ($slots): void {
                foreach ($slots as $taskKey => $scheduledSlots) {
                    $query->orWhere(function ($query) use ($taskKey, $scheduledSlots): void {
                        $query->where('task_key', $taskKey)
                            ->whereIn('scheduled_for', $scheduledSlots);
                    });
                }
            })
            ->get();

        $outcomes = [];
        foreach ($query as $row) {
            if ((int) $row->successful_runs > 0) {
                $state = 'success';
            } elseif ((int) $row->failed_runs > 0) {
                $state = 'failed';
            } elseif ((int) $row->abandoned_runs > 0) {
                $state = 'abandoned';
            } elseif ((int) $row->running_runs > 0) {
                $state = 'unresolved';
            } elseif ((int) $row->skipped_runs > 0) {
                $state = 'skipped';
            } else {
                $state = 'missed';
            }

            $slot = CarbonImmutable::parse((string) $row->scheduled_for, $timezone)
                ->format('Y-m-d H:i:s');
            $outcomes[$row->task_key][$slot] = $state;
        }

        return $outcomes;
    }

    private function overdueUnresolvedCount(CarbonImmutable $now): int
    {
        $query = DB::table('scheduled_task_runs')
            ->where('outcome', 'running')
            ->whereNull('completed_at')
            ->where(function ($query) use ($now): void {
                foreach (self::TASKS as $taskKey => $definition) {
                    $cutoff = $now
                        ->subSeconds($definition['warning_grace_seconds'])
                        ->format('Y-m-d H:i:s');

                    $query->orWhere(function ($query) use ($taskKey, $cutoff): void {
                        $query->where('task_key', $taskKey)
                            ->where('scheduled_for', '<', $cutoff);
                    });
                }
            });

        return (int) $query->count();
    }

    private function recentExecutions(array $keys, string $timezone): array
    {
        return DB::table('scheduled_task_runs')
            ->whereIn('task_key', $keys)
            ->orderByDesc('scheduled_for')
            ->orderByDesc('id')
            ->limit(self::RECENT_EXECUTION_LIMIT)
            ->get([
                'task_key',
                'scheduled_for',
                'started_at',
                'completed_at',
                'duration_ms',
                'outcome',
                'exit_code',
                'skip_reason',
            ])
            ->map(static function ($run) use ($timezone): array {
                return [
                    'task_key' => (string) $run->task_key,
                    'scheduled_for' => CarbonImmutable::parse((string) $run->scheduled_for, $timezone),
                    'started_at' => $run->started_at === null
                        ? null
                        : CarbonImmutable::parse((string) $run->started_at, $timezone),
                    'completed_at' => $run->completed_at === null
                        ? null
                        : CarbonImmutable::parse((string) $run->completed_at, $timezone),
                    'duration_ms' => is_numeric($run->duration_ms) ? (int) $run->duration_ms : null,
                    'outcome' => in_array($run->outcome, ['running', 'success', 'failure', 'skipped', 'abandoned'], true)
                        ? $run->outcome
                        : 'unknown',
                    'exit_code' => is_numeric($run->exit_code) ? (int) $run->exit_code : null,
                    'skip_reason' => self::safeSkipReason($run->skip_reason),
                ];
            })
            ->all();
    }

    private function lastExpectedSlot(CarbonImmutable $instant, string $frequency): CarbonImmutable
    {
        return match ($frequency) {
            'every_minute' => $instant->startOfMinute(),
            'hourly' => $instant->startOfHour(),
            'daily_0800' => $this->dailyAt($instant, 8),
            default => $this->dailyAt($instant, 0),
        };
    }

    private function dailyAt(CarbonImmutable $instant, int $hour): CarbonImmutable
    {
        $slot = $instant->startOfDay()->setTime($hour, 0);

        return $slot->greaterThan($instant) ? $slot->subDay() : $slot;
    }

    private function schedulerStatus(array $latestTick, array $runs): string
    {
        foreach ($runs['expected_slots'] as $slot) {
            if ($slot['status'] === 'Critical') {
                return 'Critical';
            }
        }

        if (
            $runs['recent_counts']['failure'] > 0
            || $runs['recent_counts']['abandoned'] > 0
            || $runs['overdue_unresolved_count'] > 0
        ) {
            return 'Warning';
        }

        if ($runs['status'] === 'Insufficient') {
            return 'Unknown';
        }

        foreach ($runs['expected_slots'] as $slot) {
            if ($slot['status'] === 'Warning') {
                return 'Warning';
            }
        }

        foreach ($runs['expected_slots'] as $slot) {
            if ($slot['status'] === 'Unknown') {
                return 'Unknown';
            }
        }

        if ($runs['status'] !== 'Operational') {
            return $latestTick['status'] === 'Operational' ? 'Warning' : 'Unknown';
        }

        return match ($latestTick['status']) {
            'Operational' => 'Operational',
            'Warning' => 'Warning',
            default => 'Unknown',
        };
    }

    private function schedulerMessage(string $status, array $latestTick, array $runs): string
    {
        $messages = array_filter([
            $latestTick['message'] ?? null,
            $runs['message'] ?? null,
        ], static fn (?string $message): bool => $message !== null && $message !== '');

        if ($messages !== []) {
            return implode(' ', $messages);
        }

        if ($status === 'Critical') {
            return 'One or more expected scheduled-task slots exceeded their critical grace period; unresolved executions are not treated as failed.';
        }

        if ($status === 'Warning') {
            return sprintf(
                'Scheduler activity needs attention: %d recent failures, %d skipped runs, and %d overdue unresolved executions.',
                $runs['recent_counts']['failure'],
                $runs['recent_counts']['skipped'],
                $runs['overdue_unresolved_count']
            );
        }

        return 'Scheduler tick evidence describes schedule:run activity only, not the schedule:work parent process.';
    }

    private static function safeSkipReason(mixed $reason): ?string
    {
        if (! is_string($reason) || $reason === '') {
            return null;
        }

        $safe = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $reason);

        return is_string($safe) && $safe !== '' ? substr($safe, 0, 100) : null;
    }
}
