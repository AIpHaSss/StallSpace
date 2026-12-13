<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class QueueHealthMetrics
{
    private const WORKER_BATCH_SIZE = 200;

    private const HEARTBEAT_INTERVAL_SECONDS = 30;

    public function inspect(): array
    {
        $connection = (string) config('queue.default', '');
        $connectionConfig = $connection !== ''
            ? config("queue.connections.{$connection}")
            : null;
        $driver = is_array($connectionConfig) && is_string($connectionConfig['driver'] ?? null)
            ? $connectionConfig['driver']
            : null;
        $configuredQueue = is_array($connectionConfig) && array_key_exists('queue', $connectionConfig)
            ? $connectionConfig['queue']
            : null;
        $queue = is_string($configuredQueue) ? $configuredQueue : '';

        if ($driver === null) {
            return $this->unconfiguredQueue($connection);
        }

        $workerQueueNames = [];
        $workerMetrics = in_array($driver, ['sync', 'null', 'deferred', 'background'], true)
            ? $this->notApplicableWorkers($driver)
            : $this->workerMetrics($connection, $queue, $workerQueueNames);
        $databaseQueue = $driver === 'database'
            ? $this->databaseQueueMetrics($connectionConfig, $queue, $workerQueueNames, $workerMetrics)
            : $this->notApplicableDatabaseQueue();
        $failedJobs = $this->failedJobMetrics();

        $status = $this->queueStatus($driver, $workerMetrics, $databaseQueue, $failedJobs);
        $messages = array_filter([
            $workerMetrics['message'] ?? null,
            $databaseQueue['message'] ?? null,
            $failedJobs['message'] ?? null,
        ], static fn (?string $message): bool => $message !== null && $message !== '');

        return [
            'status' => $status,
            'connection' => $connection,
            'driver' => $driver,
            'worker_status' => $workerMetrics['worker_status'],
            'workers' => $workerMetrics,
            'database_queue' => $databaseQueue,
            'failed_jobs' => $failedJobs,
            'message' => $messages !== []
                ? implode(' ', $messages)
                : 'Queue configuration and available metrics are operational.',
        ];
    }

    private function workerMetrics(string $connection, string $queue, array &$workerQueueNames): array
    {
        try {
            $databaseConnection = (string) config('database.default', '');
            if ($databaseConnection === '' || ! Schema::connection($databaseConnection)->hasTable('process_heartbeats')) {
                return $this->unknownWorkers('Worker heartbeat schema is unavailable.');
            }

            $configuredQueues = $this->queueNames($queue);
            $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
            $stoppedWorkerCount = DB::connection($databaseConnection)
                ->table('process_heartbeats')
                ->where('role', 'worker')
                ->whereNotNull('stopped_at')
                ->where('metadata->connection', $connection)
                ->count();
            $counts = [
                'fresh_count' => 0,
                'stale_unconfirmed_count' => 0,
                'unbounded_count' => 0,
                'ambiguous_queue_metadata_count' => 0,
                'stale_unconfirmed_scope_worker_count' => 0,
                'incomplete_scope_worker_count' => 0,
                'stopped_worker_count' => $stoppedWorkerCount,
            ];
            $latestHeartbeat = null;

            DB::connection($databaseConnection)
                ->table('process_heartbeats')
                ->where('role', 'worker')
                ->whereNull('stopped_at')
                ->select(['id', 'heartbeat_at', 'metadata'])
                ->orderBy('id')
                ->chunkById(self::WORKER_BATCH_SIZE, function ($workers) use (
                    $connection,
                    $configuredQueues,
                    $now,
                    &$counts,
                    &$latestHeartbeat,
                    &$workerQueueNames
                ): void {
                    foreach ($workers as $worker) {
                        $metadata = $this->decodeMetadata($worker->metadata);
                        $metadataConnection = $metadata['connection'] ?? null;
                        if (
                            ! is_string($metadataConnection)
                            || trim($metadataConnection) === ''
                        ) {
                            $counts['incomplete_scope_worker_count']++;
                            $counts['ambiguous_queue_metadata_count']++;

                            continue;
                        }

                        if ($metadataConnection !== $connection) {
                            continue;
                        }

                        $explicitQueueNames = $this->explicitWorkerQueueNames($metadata);
                        $staleAfter = $this->workerStaleAfterSeconds($metadata);
                        $heartbeatValue = $worker->heartbeat_at;
                        $heartbeatAt = is_string($heartbeatValue) && trim($heartbeatValue) !== ''
                            ? CarbonImmutable::parse(
                                $heartbeatValue,
                                (string) config('app.timezone', 'UTC')
                            )
                            : null;
                        $age = $heartbeatAt === null
                            ? null
                            : max(0, $now->getTimestamp() - $heartbeatAt->getTimestamp());
                        $isFresh = $staleAfter !== null
                            && $age !== null
                            && $age <= $staleAfter;

                        if ($isFresh) {
                            $workerScopeIncomplete = $explicitQueueNames === null
                                || ($metadata['queue_names_complete'] ?? null) !== true;
                            if (! $workerScopeIncomplete) {
                                $unsupportedName = false;
                                foreach ($explicitQueueNames as $workerQueueName) {
                                    if (! $this->databaseQueueNameIsSupported($workerQueueName)) {
                                        $unsupportedName = true;
                                    }
                                }

                                if ($unsupportedName) {
                                    $workerScopeIncomplete = true;
                                } else {
                                    $workerQueueNames = array_merge($workerQueueNames, $explicitQueueNames);
                                }
                            }
                            if ($workerScopeIncomplete) {
                                $counts['incomplete_scope_worker_count']++;
                            }
                        } elseif ($this->workerCouldExpandQueueScope($metadata, $explicitQueueNames, $configuredQueues)) {
                            $counts['stale_unconfirmed_scope_worker_count']++;
                        }

                        $workerQueueNames = array_values(array_unique($workerQueueNames));
                        $queueMatch = $this->workerMatchesQueue($metadata, $connection, $configuredQueues);
                        if ($queueMatch === null) {
                            $counts['ambiguous_queue_metadata_count']++;

                            continue;
                        }

                        if (! $queueMatch) {
                            continue;
                        }

                        if ($heartbeatAt !== null
                            && ($latestHeartbeat === null || $heartbeatAt->greaterThan($latestHeartbeat))) {
                            $latestHeartbeat = $heartbeatAt;
                        }

                        if ($staleAfter === null) {
                            $counts['unbounded_count']++;

                            continue;
                        }

                        if ($age === null) {
                            $counts['stale_unconfirmed_count']++;
                        } elseif ($age <= $staleAfter) {
                            $counts['fresh_count']++;
                        } else {
                            $counts['stale_unconfirmed_count']++;
                        }
                    }
                }, 'id');

            $workerStatus = $this->workerStatus($counts, app()->isDownForMaintenance());

            return [
                'status' => $workerStatus['status'],
                'worker_status' => $workerStatus['worker_status'],
                'matching_worker_count' => $workerStatus['matching_worker_count'],
                ...$counts,
                'fresh_supplemental_queue_count' => count(array_diff(
                    $workerQueueNames,
                    $configuredQueues
                )),
                'queue_scope_completeness' => $counts['stale_unconfirmed_scope_worker_count'] > 0
                    || $counts['incomplete_scope_worker_count'] > 0
                    ? 'Unknown'
                    : 'Complete',
                'latest_heartbeat_at' => $latestHeartbeat,
                'message' => $workerStatus['message'],
            ];
        } catch (Throwable) {
            return $this->unknownWorkers('Worker heartbeat metrics are unavailable.');
        }
    }

    private function databaseQueueMetrics(
        array $connectionConfig,
        string $queue,
        array $workerQueueNames,
        array $workers
    ): array
    {
        $table = $connectionConfig['table'] ?? null;
        $databaseConnection = $connectionConfig['connection'] ?? config('database.default');
        $configuredQueueNames = $this->queueNames($queue);
        $supportedConfiguredQueueNames = array_values(array_filter(
            $configuredQueueNames,
            fn (string $name): bool => $this->databaseQueueNameIsSupported($name)
        ));
        $unsupportedConfiguredQueueCount = count($configuredQueueNames) - count($supportedConfiguredQueueNames);
        $configuredQueueListComplete = $this->queueListCanBeObservedExactly($queue);
        $queueNames = array_values(array_unique(array_merge(
            $supportedConfiguredQueueNames,
            $workerQueueNames
        )));

        if (
            ! is_string($table)
            || $table === ''
            || $configuredQueueNames === []
            || $queueNames === []
            || ! is_string($databaseConnection)
            || $databaseConnection === ''
        ) {
            return $this->unavailableDatabaseQueue(
                'Database queue table, connection, or queue scope configuration is unavailable.'
            );
        }

        if ($supportedConfiguredQueueNames === []) {
            return $this->unavailableDatabaseQueue(
                'The configured queue scope has no names supported by the 255-character database queue column.'
            );
        }

        if (! $configuredQueueListComplete) {
            return [
                ...$this->unavailableDatabaseQueue(
                    'The configured queue list cannot be measured exactly because Laravel consumes its comma-separated tokens without trimming.'
                ),
                'status' => 'Unknown',
                'configured_queue_list_complete' => false,
                'backlog_status' => 'Unknown',
            ];
        }

        try {
            if (! Schema::connection($databaseConnection)->hasTable($table)) {
                return $this->unavailableDatabaseQueue('The configured database queue table is unavailable.');
            }

            $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'))->getTimestamp();
            $retryAfter = $connectionConfig['retry_after'] ?? 60;
            $retryAfter = is_numeric($retryAfter) ? max(0, (int) $retryAfter) : 60;
            $staleReservationCutoff = $now - $retryAfter;

            $row = DB::connection($databaseConnection)
                ->table($table)
                ->whereIn('queue', $queueNames)
                ->selectRaw(
                    'SUM(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 ELSE 0 END) AS ready_jobs, '
                    .'SUM(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 ELSE 0 END) AS delayed_jobs, '
                    .'SUM(CASE WHEN reserved_at IS NOT NULL THEN 1 ELSE 0 END) AS reserved_jobs, '
                    .'SUM(CASE WHEN reserved_at IS NOT NULL AND reserved_at <= ? THEN 1 ELSE 0 END) AS stale_reservations, '
                    .'MIN(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN available_at END) AS oldest_ready_at',
                    [$now, $now, $staleReservationCutoff, $now]
                )
                ->first();

            $oldestReadyAt = is_numeric($row->oldest_ready_at ?? null)
                ? (int) $row->oldest_ready_at
                : null;
            $readyJobs = (int) ($row->ready_jobs ?? 0);
            $oldestReadyAge = $oldestReadyAt === null
                ? null
                : max(0, $now - $oldestReadyAt);
            $backlog = $this->backlogStatus($readyJobs, $oldestReadyAge);
            $staleScopeWorkerCount = $workers['stale_unconfirmed_scope_worker_count'] ?? null;
            $incompleteScopeWorkerCount = $workers['incomplete_scope_worker_count'] ?? null;
            $scopeCompleteness = ! $configuredQueueListComplete
                || $unsupportedConfiguredQueueCount > 0
                || ($workers['queue_scope_completeness'] ?? 'Unknown') !== 'Complete'
                ? 'Unknown'
                : 'Complete';
            $scopeMessage = $scopeCompleteness === 'Unknown'
                ? 'Queue-scope completeness is unknown because stale or incomplete worker evidence, or unsupported or noncanonical configured names, may leave queues unmeasured.'
                : null;
            $messages = array_filter(
                [$backlog['message'], $scopeMessage],
                static fn (?string $message): bool => $message !== null && $message !== ''
            );

            return [
                'status' => $scopeCompleteness === 'Complete' ? 'Operational' : 'Warning',
                'queue_scope_count' => count($queueNames),
                'configured_queue_count' => count($supportedConfiguredQueueNames),
                'unsupported_configured_queue_count' => $unsupportedConfiguredQueueCount,
                'fresh_supplemental_queue_count' => count(array_diff(
                    $queueNames,
                    $supportedConfiguredQueueNames
                )),
                'queue_scope_source' => $workerQueueNames === []
                    ? 'connection_configuration'
                    : 'connection_configuration_and_fresh_worker_heartbeats',
                'queue_scope_completeness' => $scopeCompleteness,
                'configured_queue_list_complete' => $configuredQueueListComplete,
                'stale_unconfirmed_scope_worker_count' => $staleScopeWorkerCount,
                'incomplete_scope_worker_count' => $incompleteScopeWorkerCount,
                'stopped_worker_count' => $workers['stopped_worker_count'] ?? null,
                'ready_jobs' => $readyJobs,
                'delayed_jobs' => (int) ($row->delayed_jobs ?? 0),
                'reserved_jobs' => (int) ($row->reserved_jobs ?? 0),
                'stale_reservations' => (int) ($row->stale_reservations ?? 0),
                'oldest_ready_job_age_seconds' => $oldestReadyAge,
                'retry_after_seconds' => $retryAfter,
                'backlog_status' => $backlog['status'],
                'backlog_thresholds' => $backlog['thresholds'],
                'message' => $messages !== [] ? implode(' ', $messages) : null,
            ];
        } catch (Throwable) {
            return $this->unavailableDatabaseQueue('The configured database queue backend could not be read.');
        }
    }

    private function backlogStatus(?int $readyJobs, ?int $oldestReadyAge): array
    {
        $ageThresholds = $this->backlogThresholds(
            'ready_job_age',
            'degraded_seconds',
            'unhealthy_seconds'
        );
        $countThresholds = $this->backlogThresholds(
            'ready_job_count',
            'degraded',
            'unhealthy'
        );

        if ($readyJobs === null || $ageThresholds === null || $countThresholds === null) {
            return [
                'status' => 'Unknown',
                'thresholds' => null,
                'message' => 'Queue backlog health is unknown because metrics or threshold configuration is unavailable.',
            ];
        }

        if ($readyJobs > 0 && $oldestReadyAge === null) {
            return [
                'status' => 'Unknown',
                'thresholds' => [
                    'ready_job_age' => $ageThresholds,
                    'ready_job_count' => $countThresholds,
                ],
                'message' => 'Ready jobs exist, but their oldest-ready age could not be determined.',
            ];
        }

        $countStatus = $readyJobs >= $countThresholds['unhealthy']
            ? 'Critical'
            : ($readyJobs >= $countThresholds['degraded'] ? 'Warning' : 'Operational');
        $ageStatus = $oldestReadyAge === null
            ? 'Operational'
            : ($oldestReadyAge > $ageThresholds['unhealthy_seconds']
                ? 'Critical'
                : ($oldestReadyAge >= $ageThresholds['degraded_seconds'] ? 'Warning' : 'Operational'));
        $status = $countStatus === 'Critical' || $ageStatus === 'Critical'
            ? 'Critical'
            : ($countStatus === 'Warning' || $ageStatus === 'Warning' ? 'Warning' : 'Operational');

        return [
            'status' => $status,
            'thresholds' => [
                'ready_job_age' => $ageThresholds,
                'ready_job_count' => $countThresholds,
            ],
            'message' => match ($status) {
                'Critical' => 'Queue backlog exceeded an unhealthy count or oldest-ready-age threshold.',
                'Warning' => 'Queue backlog exceeded a degraded count or oldest-ready-age threshold.',
                default => null,
            },
        ];
    }

    private function backlogThresholds(
        string $group,
        string $degradedKey,
        string $unhealthyKey
    ): ?array {
        $degraded = config("queue_health.{$group}.{$degradedKey}");
        $unhealthy = config("queue_health.{$group}.{$unhealthyKey}");

        if (
            ! is_numeric($degraded)
            || ! is_numeric($unhealthy)
            || (int) $degraded < 0
            || (int) $unhealthy <= (int) $degraded
        ) {
            return null;
        }

        return [
            $degradedKey => (int) $degraded,
            $unhealthyKey => (int) $unhealthy,
        ];
    }

    private function failedJobMetrics(): array
    {
        $driver = (string) config('queue.failed.driver', '');
        if (! in_array($driver, ['database', 'database-uuids'], true)) {
            return [
                'status' => 'Unknown',
                'state' => 'Unsupported driver',
                'last_24_hours' => null,
                'last_7_days' => null,
                'message' => 'Failed-job metrics are not available for the configured failed-job driver.',
            ];
        }

        $table = config('queue.failed.table', 'failed_jobs');
        $databaseConnection = config('queue.failed.database', config('database.default'));
        if (
            ! is_string($table)
            || $table === ''
            || ! is_string($databaseConnection)
            || $databaseConnection === ''
        ) {
            return $this->unavailableFailedJobs('Failed-job table configuration is unavailable.');
        }

        try {
            if (! Schema::connection($databaseConnection)->hasTable($table)) {
                return $this->unavailableFailedJobs('The configured failed-job table is unavailable.');
            }

            $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
            $last24Hours = $now->subDay()->format('Y-m-d H:i:s');
            $last7Days = $now->subDays(7)->format('Y-m-d H:i:s');
            $nowTimestamp = $now->format('Y-m-d H:i:s');
            $row = DB::connection($databaseConnection)
                ->table($table)
                ->where('failed_at', '>=', $last7Days)
                ->where('failed_at', '<=', $nowTimestamp)
                ->selectRaw(
                    'SUM(CASE WHEN failed_at >= ? THEN 1 ELSE 0 END) AS last_24_hours, COUNT(*) AS last_7_days',
                    [$last24Hours]
                )
                ->first();

            return [
                'status' => 'Operational',
                'state' => 'Available',
                'last_24_hours' => (int) ($row->last_24_hours ?? 0),
                'last_7_days' => (int) ($row->last_7_days ?? 0),
                'message' => null,
            ];
        } catch (Throwable) {
            return [
                'status' => 'Unknown',
                'state' => 'Unavailable',
                'last_24_hours' => null,
                'last_7_days' => null,
                'message' => 'Failed-job metrics could not be read.',
            ];
        }
    }

    private function queueStatus(
        string $driver,
        array $workers,
        array $databaseQueue,
        array $failedJobs
    ): string {
        if ($driver === 'null') {
            return 'Warning';
        }

        if ($driver === 'database' && $databaseQueue['status'] === 'Unavailable') {
            return 'Critical';
        }

        if ($driver === 'database' && ($databaseQueue['backlog_status'] ?? null) === 'Critical') {
            return 'Critical';
        }

        $workerStatus = $workers['status'];
        $hasDedicatedWorker = ! in_array($driver, ['sync', 'deferred', 'background'], true);
        if ($hasDedicatedWorker && $workerStatus !== 'Operational') {
            return 'Warning';
        }

        if (
            ($databaseQueue['status'] === 'Operational' && ($databaseQueue['stale_reservations'] ?? 0) > 0)
            || ($driver === 'database' && ($databaseQueue['backlog_status'] ?? null) !== 'Operational')
            || (
                $failedJobs['status'] === 'Operational'
                && (
                    ($failedJobs['last_24_hours'] ?? 0) > 0
                    || ($failedJobs['last_7_days'] ?? 0) > 0
                )
            )
            || in_array($failedJobs['status'], ['Unavailable', 'Unknown', 'Not applicable'], true)
            || ($driver === 'database' && ($databaseQueue['queue_scope_completeness'] ?? 'Unknown') !== 'Complete')
            || ($driver === 'database' && $databaseQueue['status'] !== 'Operational')
        ) {
            return 'Warning';
        }

        return 'Operational';
    }

    private function workerStatus(array $counts, bool $maintenanceMode): array
    {
        $total = $counts['fresh_count']
            + $counts['stale_unconfirmed_count']
            + $counts['unbounded_count'];
        $ambiguousMetadata = $counts['ambiguous_queue_metadata_count'];

        if ($total === 0 && $ambiguousMetadata > 0) {
            return [
                'status' => 'Unknown',
                'worker_status' => 'Unconfirmed (legacy queue metadata cannot be scoped safely)',
                'matching_worker_count' => 0,
                'message' => 'Worker heartbeats with ambiguous queue metadata are excluded until refreshed.',
            ];
        }

        if ($total === 0) {
            return [
                'status' => 'Warning',
                'worker_status' => 'No matching worker heartbeat recorded',
                'matching_worker_count' => 0,
                'message' => 'No worker heartbeat matched the configured queue connection and queue.',
            ];
        }

        if ($counts['fresh_count'] > 0) {
            $hasUnconfirmed = $counts['stale_unconfirmed_count'] > 0
                || $counts['unbounded_count'] > 0
                || $ambiguousMetadata > 0;

            return [
                'status' => $hasUnconfirmed ? 'Warning' : 'Operational',
                'matching_worker_count' => $total,
                'worker_status' => $hasUnconfirmed
                    ? 'Fresh workers available; other worker heartbeats are unconfirmed'
                    : 'Available (fresh heartbeat)',
                'message' => $hasUnconfirmed
                    ? 'At least one matching worker has a fresh heartbeat; stale or unbounded heartbeats do not prove termination.'
                    : 'A matching worker heartbeat is current within its configured stale threshold.',
            ];
        }

        if ($counts['unbounded_count'] > 0) {
            return [
                'status' => 'Unknown',
                'matching_worker_count' => $total,
                'worker_status' => 'Indeterminate (timeout has no finite bound)',
                'message' => 'Worker termination cannot be inferred from a heartbeat without a finite timeout bound.',
            ];
        }

        if ($ambiguousMetadata > 0) {
            return [
                'status' => 'Unknown',
                'matching_worker_count' => $total,
                'worker_status' => 'Unconfirmed (legacy queue metadata cannot be scoped safely)',
                'message' => 'Worker heartbeats with ambiguous queue metadata are excluded until refreshed.',
            ];
        }

        if ($maintenanceMode) {
            return [
                'status' => 'Unknown',
                'matching_worker_count' => $total,
                'worker_status' => 'Indeterminate (maintenance mode may suspend heartbeat updates)',
                'message' => 'A stale heartbeat does not establish worker termination while maintenance mode may pause polling.',
            ];
        }

        return [
            'status' => 'Warning',
            'matching_worker_count' => $total,
            'worker_status' => 'Stale (worker termination is unconfirmed)',
            'message' => 'Matching worker heartbeats are stale; this does not establish process termination.',
        ];
    }

    private function workerMatchesQueue(array $metadata, string $connection, array $configuredQueues): ?bool
    {
        if (($metadata['connection'] ?? null) !== $connection) {
            return false;
        }

        if (($metadata['queue_names_complete'] ?? null) !== true) {
            return null;
        }

        if (! array_key_exists('queue_names', $metadata) || ! is_array($metadata['queue_names'])) {
            return null;
        }

        if ($metadata['queue_names'] === []) {
            return null;
        }

        foreach ($metadata['queue_names'] as $workerQueue) {
            if (! is_string($workerQueue) || $workerQueue === '') {
                return null;
            }
        }

        foreach ($metadata['queue_names'] as $workerQueue) {
            if (in_array($workerQueue, $configuredQueues, true)) {
                return true;
            }
        }

        return false;
    }

    private function explicitWorkerQueueNames(array $metadata): ?array
    {
        $queueNames = $metadata['queue_names'] ?? null;
        if (! is_array($queueNames) || $queueNames === []) {
            return null;
        }

        $normalized = [];
        foreach ($queueNames as $queueName) {
            if (! is_string($queueName) || $queueName === '') {
                return null;
            }

            $normalized[] = $queueName;
        }

        return array_values(array_unique($normalized));
    }

    private function workerCouldExpandQueueScope(
        array $metadata,
        ?array $queueNames,
        array $configuredQueues
    ): bool {
        if ($queueNames === null || ($metadata['queue_names_complete'] ?? null) !== true) {
            return true;
        }

        foreach ($queueNames as $queueName) {
            if (
                ! $this->databaseQueueNameIsSupported($queueName)
                || ! in_array($queueName, $configuredQueues, true)
            ) {
                return true;
            }
        }

        return false;
    }

    private function databaseQueueNameIsSupported(string $queueName): bool
    {
        return preg_match('//u', $queueName) === 1
            && mb_strlen($queueName, 'UTF-8') <= 255;
    }

    private function workerStaleAfterSeconds(array $metadata): ?int
    {
        if (array_key_exists('heartbeat_stale_after_seconds', $metadata)) {
            $value = $metadata['heartbeat_stale_after_seconds'];

            return is_int($value) && $value > 0 ? $value : null;
        }

        $workerOptions = $metadata['worker_options'] ?? null;
        if (! is_array($workerOptions) || ! is_int($workerOptions['timeout'] ?? null)) {
            return null;
        }

        $connection = $metadata['connection'] ?? null;
        $retryAfter = is_string($connection)
            ? config("queue.connections.{$connection}.retry_after", 0)
            : 0;
        $sleep = is_int($workerOptions['sleep'] ?? null)
            ? max(0, $workerOptions['sleep'])
            : 0;
        $timeout = $workerOptions['timeout'];
        $jobTimeout = is_int($metadata['active_job_timeout_seconds'] ?? null)
            ? $metadata['active_job_timeout_seconds']
            : $timeout;
        $timeout = max($timeout, $jobTimeout);

        if ($timeout <= 0) {
            return null;
        }

        return $timeout
            + (is_numeric($retryAfter) ? max(0, (int) $retryAfter) : 0)
            + $sleep
            + (2 * self::HEARTBEAT_INTERVAL_SECONDS);
    }

    private function decodeMetadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }

        if (! is_string($metadata)) {
            return [];
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function queueNames(string $queue): array
    {
        $queues = array_map('trim', explode(',', $queue));

        return array_values(array_unique(array_filter(
            $queues,
            static fn (string $name): bool => $name !== ''
        )));
    }

    private function queueListCanBeObservedExactly(string $queue): bool
    {
        if ($queue === '') {
            return false;
        }

        foreach (explode(',', $queue) as $queueName) {
            if ($queueName === '' || $queueName !== trim($queueName)) {
                return false;
            }
        }

        return true;
    }

    private function notApplicableWorkers(string $driver): array
    {
        $description = match ($driver) {
            'sync' => 'Not applicable (synchronous queue driver)',
            'null' => 'Not applicable (jobs are discarded)',
            default => 'Not applicable (no dedicated queue worker)',
        };

        return [
            'status' => $driver === 'null' ? 'Warning' : 'Operational',
            'worker_status' => $description,
            'matching_worker_count' => null,
            'fresh_count' => null,
            'stale_unconfirmed_count' => null,
            'unbounded_count' => null,
            'ambiguous_queue_metadata_count' => null,
            'latest_heartbeat_at' => null,
            'message' => $driver === 'null' ? 'The configured null queue discards jobs.' : null,
        ];
    }

    private function notApplicableDatabaseQueue(): array
    {
        return [
            'status' => 'Not applicable',
            'queue_scope_count' => null,
            'configured_queue_count' => null,
            'unsupported_configured_queue_count' => null,
            'fresh_supplemental_queue_count' => null,
            'queue_scope_source' => 'not_applicable',
            'queue_scope_completeness' => 'Not applicable',
            'configured_queue_list_complete' => null,
            'stale_unconfirmed_scope_worker_count' => null,
            'incomplete_scope_worker_count' => null,
            'stopped_worker_count' => null,
            'ready_jobs' => null,
            'delayed_jobs' => null,
            'reserved_jobs' => null,
            'stale_reservations' => null,
            'oldest_ready_job_age_seconds' => null,
            'retry_after_seconds' => null,
            'backlog_status' => 'Not applicable',
            'backlog_thresholds' => null,
            'message' => null,
        ];
    }

    private function unknownWorkers(string $message): array
    {
        return [
            'status' => 'Unknown',
            'worker_status' => 'Unknown (heartbeat metrics unavailable)',
            'matching_worker_count' => null,
            'fresh_count' => null,
            'stale_unconfirmed_count' => null,
            'unbounded_count' => null,
            'ambiguous_queue_metadata_count' => null,
            'stale_unconfirmed_scope_worker_count' => null,
            'incomplete_scope_worker_count' => null,
            'stopped_worker_count' => null,
            'fresh_supplemental_queue_count' => null,
            'queue_scope_completeness' => 'Unknown',
            'configured_queue_list_complete' => null,
            'latest_heartbeat_at' => null,
            'message' => $message,
        ];
    }

    private function unavailableDatabaseQueue(string $message): array
    {
        return [
            'status' => 'Unavailable',
            'queue_scope_count' => null,
            'configured_queue_count' => null,
            'unsupported_configured_queue_count' => null,
            'fresh_supplemental_queue_count' => null,
            'queue_scope_source' => 'unavailable',
            'queue_scope_completeness' => 'Unknown',
            'configured_queue_list_complete' => null,
            'stale_unconfirmed_scope_worker_count' => null,
            'incomplete_scope_worker_count' => null,
            'stopped_worker_count' => null,
            'ready_jobs' => null,
            'delayed_jobs' => null,
            'reserved_jobs' => null,
            'stale_reservations' => null,
            'oldest_ready_job_age_seconds' => null,
            'retry_after_seconds' => null,
            'backlog_status' => 'Unavailable',
            'backlog_thresholds' => null,
            'message' => $message,
        ];
    }

    private function unavailableFailedJobs(string $message): array
    {
        return [
            'status' => 'Unavailable',
            'state' => 'Unavailable',
            'last_24_hours' => null,
            'last_7_days' => null,
            'message' => $message,
        ];
    }

    private function unconfiguredQueue(string $connection): array
    {
        return [
            'status' => 'Critical',
            'connection' => $connection !== '' ? $connection : 'Unconfigured',
            'driver' => 'Unknown',
            'queue' => null,
            'worker_status' => 'Unknown (not checked)',
            'workers' => $this->unknownWorkers('Queue connection configuration is unavailable.'),
            'database_queue' => $this->unavailableDatabaseQueue('Queue connection configuration is unavailable.'),
            'failed_jobs' => $this->unavailableFailedJobs('Failed-job configuration is unavailable.'),
            'message' => 'Queue connection configuration is unavailable.',
        ];
    }
}
