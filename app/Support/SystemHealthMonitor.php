<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Monolog\Handler\StreamHandler;
use Throwable;

class SystemHealthMonitor
{
    private const LOG_READ_LIMIT = 65536;

    private const LOG_ERROR_LIMIT = 10;

    public function inspect(): array
    {
        $database = $this->checkDatabase();
        $storage = $this->checkStorage();
        $cache = $this->checkCache();
        $queue = $this->checkQueue();
        $scheduler = app(SchedulerHealthMetrics::class)->inspect();
        $maintenanceMode = app()->isDownForMaintenance();

        if ($database['status'] === 'Operational') {
            $maintenanceMode = $maintenanceMode
                || app(SystemSettings::class)->maintenanceEnabled();
        }

        return [
            'checked_at' => now(),
            'overall_status' => $this->overallStatus(
                $database,
                $storage,
                $cache,
                $queue,
                $scheduler,
                $maintenanceMode
            ),
            'application' => [
                'name' => (string) config('app.name', 'Unknown'),
                'laravel_version' => app()->version(),
                'environment' => app()->environment(),
                'maintenance_mode' => $maintenanceMode,
                'timezone' => (string) config('app.timezone', 'Unknown'),
            ],
            'database' => $database,
            'storage' => $storage,
            'cache' => $cache,
            'queue' => $queue,
            'scheduler' => $scheduler,
            'server' => [
                'php_version' => PHP_VERSION,
                'software' => $this->serverSoftware(),
                'memory_limit' => $this->iniValue('memory_limit'),
                'max_execution_time' => $this->iniValue('max_execution_time'),
            ],
            'errors' => $this->checkErrors(),
            'backups' => $this->backupStatus(),
        ];
    }

    private function checkDatabase(): array
    {
        $connectionName = (string) config('database.default', '');
        $connectionConfig = $connectionName !== ''
            ? config("database.connections.{$connectionName}", [])
            : [];
        $driver = is_array($connectionConfig) ? ($connectionConfig['driver'] ?? null) : null;

        if (! is_string($driver) || $driver === '') {
            return [
                'status' => 'Unavailable',
                'driver' => 'Unknown',
                'database_name' => 'Unavailable',
                'response_time_ms' => null,
                'last_successful_check' => null,
                'message' => 'No database connection is configured.',
            ];
        }

        $startedAt = microtime(true);

        try {
            $connection = DB::connection($connectionName);
            $connection->select('SELECT 1');

            return [
                'status' => 'Operational',
                'driver' => $connection->getDriverName(),
                'database_name' => $this->safeDatabaseName(
                    $connection->getDriverName(),
                    $connection->getDatabaseName()
                ),
                'response_time_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'last_successful_check' => now(),
                'message' => 'A lightweight read-only query succeeded.',
            ];
        } catch (Throwable) {
            return [
                'status' => 'Critical',
                'driver' => $driver,
                'database_name' => 'Unavailable',
                'response_time_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'last_successful_check' => null,
                'message' => 'The database connection check failed. Connection details are hidden.',
            ];
        }
    }

    private function checkStorage(): array
    {
        $defaultDisk = (string) config('filesystems.default', '');
        $diskConfigs = config('filesystems.disks', []);
        $configuredDisks = [];

        foreach (is_array($diskConfigs) ? $diskConfigs : [] as $name => $diskConfig) {
            if (is_array($diskConfig)) {
                $configuredDisks[] = [
                    'name' => (string) $name,
                    'driver' => (string) ($diskConfig['driver'] ?? 'Unknown'),
                    'default' => (string) $name === $defaultDisk,
                ];
            }
        }

        $diskConfig = is_array($diskConfigs) ? ($diskConfigs[$defaultDisk] ?? null) : null;

        if (! is_array($diskConfig) || $defaultDisk === '') {
            return [
                'status' => 'Unavailable',
                'default_disk' => $defaultDisk !== '' ? $defaultDisk : 'Unconfigured',
                'driver' => 'Unknown',
                'accessible' => false,
                'read_write_available' => false,
                'capacity_total' => null,
                'capacity_free' => null,
                'configured_disks' => $configuredDisks,
                'message' => 'The default filesystem disk is not configured.',
            ];
        }

        $disk = null;
        $probeKey = '.stallspace-system-health-'.Str::uuid().'.tmp';
        $probeContents = 'health-check-'.Str::random(32);
        $directoryAccessible = false;
        $writeSucceeded = false;
        $readSucceeded = false;
        $cleanupSucceeded = true;
        $writeAttempted = false;

        try {
            try {
                $disk = Storage::disk($defaultDisk);
                $directoryAccessible = $disk->getDriver()->directoryExists('');
            } catch (Throwable) {
                $directoryAccessible = false;
            }

            if ($directoryAccessible && $disk !== null) {
                $writeAttempted = true;
                try {
                    $writeSucceeded = $disk->put($probeKey, $probeContents) === true;
                    $readSucceeded = $writeSucceeded && $disk->get($probeKey) === $probeContents;
                } catch (Throwable) {
                    $writeSucceeded = false;
                    $readSucceeded = false;
                }
            }
        } finally {
            if ($disk !== null && $writeAttempted) {
                try {
                    if ($disk->exists($probeKey)) {
                        $cleanupSucceeded = $disk->delete($probeKey);
                    }
                } catch (Throwable) {
                    $cleanupSucceeded = false;
                }
            }
        }

        $readWriteAvailable = $writeSucceeded && $readSucceeded && $cleanupSucceeded;
        $driver = (string) ($diskConfig['driver'] ?? 'Unknown');
        $capacity = $this->storageCapacity($driver, $diskConfig, $directoryAccessible);
        $status = ! $directoryAccessible
            ? 'Critical'
            : ($readWriteAvailable ? 'Operational' : 'Warning');

        return [
            'status' => $status,
            'default_disk' => $defaultDisk,
            'driver' => $driver,
            'accessible' => $directoryAccessible,
            'read_write_available' => $readWriteAvailable,
            'capacity_total' => $capacity['total'],
            'capacity_free' => $capacity['free'],
            'configured_disks' => $configuredDisks,
            'message' => $readWriteAvailable
                ? 'The configured disk passed an accessibility and temporary read/write check.'
                : 'The configured disk could not complete its read/write check. Temporary cleanup is attempted automatically.',
        ];
    }

    private function checkCache(): array
    {
        $storeName = (string) config('cache.default', '');
        $storeConfig = $storeName !== '' ? config("cache.stores.{$storeName}") : null;
        $driver = is_array($storeConfig) ? ($storeConfig['driver'] ?? null) : null;

        if (! is_string($driver) || $driver === '') {
            return [
                'status' => 'Unavailable',
                'driver' => $driver ?: 'Unknown',
                'accessible' => false,
                'message' => 'No cache store is configured.',
            ];
        }

        if ($driver === 'null') {
            return [
                'status' => 'Warning',
                'driver' => $driver,
                'accessible' => false,
                'message' => 'The null cache driver does not retain cache entries.',
            ];
        }

        try {
            Cache::store($storeName)->get('stallspace:system-health:read-probe');

            return [
                'status' => 'Operational',
                'driver' => $driver,
                'accessible' => true,
                'message' => 'A read-only cache probe completed.',
            ];
        } catch (Throwable) {
            return [
                'status' => 'Warning',
                'driver' => $driver,
                'accessible' => false,
                'message' => 'The cache read probe failed. Connection details are hidden.',
            ];
        }
    }

    private function checkQueue(): array
    {
        return app(QueueHealthMetrics::class)->inspect();
    }

    private function checkErrors(): array
    {
        $channel = (string) config('logging.default', '');
        $logPath = $this->configuredLogPath($channel);

        if ($logPath === null || ! is_file($logPath) || ! is_readable($logPath)) {
            return [
                'status' => 'Unavailable',
                'channel' => $channel !== '' ? $channel : 'Unconfigured',
                'supported' => false,
                'error_count' => null,
                'scanned_bytes' => 0,
                'entries' => [],
                'message' => 'The configured log file is missing, inaccessible, or not supported for safe extraction.',
            ];
        }

        $file = @fopen($logPath, 'rb');

        if ($file === false) {
            return [
                'status' => 'Unavailable',
                'channel' => $channel,
                'supported' => false,
                'error_count' => null,
                'scanned_bytes' => 0,
                'entries' => [],
                'message' => 'The configured log file could not be read.',
            ];
        }

        try {
            $size = @filesize($logPath);
            $size = $size === false ? 0 : $size;
            $offset = max(0, $size - self::LOG_READ_LIMIT);

            if ($offset > 0 && fseek($file, $offset) !== 0) {
                return [
                    'status' => 'Unavailable',
                    'channel' => $channel,
                    'supported' => false,
                    'error_count' => null,
                    'scanned_bytes' => 0,
                    'entries' => [],
                    'message' => 'The configured log file could not be safely scanned.',
                ];
            }

            $contents = fread($file, self::LOG_READ_LIMIT);
        } finally {
            fclose($file);
        }

        if ($contents === false) {
            return [
                'status' => 'Unavailable',
                'channel' => $channel,
                'supported' => false,
                'error_count' => null,
                'scanned_bytes' => 0,
                'entries' => [],
                'message' => 'The configured log file could not be read.',
            ];
        }

        $errorEntries = [];
        foreach (explode("\n", $contents) as $line) {
            if (! preg_match(
                '/^\[(?<timestamp>[^\]]+)\]\s+\S+\.(?<level>EMERGENCY|ALERT|CRITICAL|ERROR):\s*(?<message>.*)$/',
                trim($line),
                $matches
            )) {
                continue;
            }

            try {
                $occurredAt = Carbon::parse($matches['timestamp']);
            } catch (Throwable) {
                continue;
            }

            $errorEntries[] = [
                'occurred_at' => $occurredAt,
                'level' => $matches['level'],
                'summary' => $this->safeErrorSummary($matches['message']),
            ];
        }

        return [
            'status' => count($errorEntries) > 0 ? 'Warning' : 'Operational',
            'channel' => $channel,
            'supported' => true,
            'error_count' => count($errorEntries),
            'scanned_bytes' => strlen($contents),
            'entries' => array_slice(array_reverse($errorEntries), 0, self::LOG_ERROR_LIMIT),
            'message' => 'Only the last 64 KB of the configured local log file was scanned; stack traces and raw messages are not shown.',
        ];
    }

    private function configuredLogPath(string $defaultChannel): ?string
    {
        $channels = config('logging.channels', []);
        if (! is_array($channels) || $defaultChannel === '') {
            return null;
        }

        $pending = [$defaultChannel];
        $seen = [];

        while ($pending !== []) {
            $channelName = array_shift($pending);
            if (! is_string($channelName) || isset($seen[$channelName])) {
                continue;
            }
            $seen[$channelName] = true;

            $channelConfig = $channels[$channelName] ?? null;
            if (! is_array($channelConfig)) {
                continue;
            }

            $driver = $channelConfig['driver'] ?? null;
            if ($driver === 'stack') {
                $members = $channelConfig['channels'] ?? [];
                $pending = array_merge(
                    $pending,
                    is_array($members) ? $members : explode(',', (string) $members)
                );

                continue;
            }

            if (in_array($driver, ['single', 'emergency'], true)) {
                $path = $channelConfig['path'] ?? null;

                return is_string($path) && $path !== '' ? $path : null;
            }

            if ($driver === 'daily') {
                $path = $channelConfig['path'] ?? null;

                return is_string($path) ? $this->mostRecentDailyLog($path) : null;
            }

            if (
                $driver === 'monolog'
                && ($channelConfig['handler'] ?? null) === StreamHandler::class
            ) {
                $stream = $channelConfig['handler_with']['stream'] ?? null;

                return is_string($stream) && ! str_starts_with($stream, 'php://')
                    ? $stream
                    : null;
            }
        }

        return null;
    }

    private function mostRecentDailyLog(string $basePath): ?string
    {
        $extension = pathinfo($basePath, PATHINFO_EXTENSION);
        $name = pathinfo($basePath, PATHINFO_FILENAME);
        $directory = dirname($basePath);
        $pattern = $directory.DIRECTORY_SEPARATOR.$name.'-*'.($extension !== '' ? '.'.$extension : '');
        $files = glob($pattern, GLOB_NOSORT) ?: [];
        $files = array_values(array_filter($files, 'is_file'));

        if ($files === []) {
            return null;
        }

        usort($files, static fn (string $left, string $right): int => (filemtime($right) ?: 0) <=> (filemtime($left) ?: 0));

        return $files[0];
    }

    private function safeErrorSummary(string $message): string
    {
        if (preg_match(
            '/^(?<class>(?:[A-Za-z_][A-Za-z0-9_]*\\\\)*[A-Za-z_][A-Za-z0-9_]*(?:Exception|Error))(?::|\s|$)/',
            trim($message),
            $matches
        )) {
            $classParts = explode('\\', $matches['class']);

            return 'Application error: '.end($classParts);
        }

        return 'Application error recorded; details hidden.';
    }

    private function storageCapacity(string $driver, array $diskConfig, bool $accessible): array
    {
        if ($driver !== 'local' || ! $accessible || ! is_string($diskConfig['root'] ?? null)) {
            return ['total' => null, 'free' => null];
        }

        $totalBytes = @disk_total_space($diskConfig['root']);
        $freeBytes = @disk_free_space($diskConfig['root']);

        return [
            'total' => is_float($totalBytes) || is_int($totalBytes) ? $this->formatBytes($totalBytes) : null,
            'free' => is_float($freeBytes) || is_int($freeBytes) ? $this->formatBytes($freeBytes) : null,
        ];
    }

    private function formatBytes(float|int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $unit = 0;

        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return number_format($size, 1).' '.$units[$unit];
    }

    private function safeDatabaseName(string $driver, string $name): string
    {
        if ($driver === 'sqlite') {
            return $name === ':memory:' ? 'SQLite in-memory database' : 'SQLite database (path hidden)';
        }

        $safeName = preg_replace('/[^A-Za-z0-9_.-]/', '', $name);

        return is_string($safeName) && $safeName !== '' ? $safeName : 'Unavailable';
    }

    private function serverSoftware(): string
    {
        $software = $_SERVER['SERVER_SOFTWARE'] ?? null;

        if (! is_string($software) || trim($software) === '') {
            return 'Unavailable';
        }

        $name = explode('/', $software, 2)[0];
        $safeName = preg_replace('/[^A-Za-z0-9 ._-]/', '', $name);

        return is_string($safeName) && $safeName !== '' ? substr($safeName, 0, 80) : 'Unavailable';
    }

    private function iniValue(string $name): string
    {
        $value = ini_get($name);

        return is_string($value) && $value !== '' ? $value : 'Unavailable';
    }

    private function overallStatus(
        array $database,
        array $storage,
        array $cache,
        array $queue,
        array $scheduler,
        bool $maintenanceMode
    ): string {
        if (
            $database['status'] !== 'Operational'
            || $storage['status'] === 'Critical'
            || $queue['status'] === 'Critical'
            || $scheduler['status'] === 'Critical'
        ) {
            return 'Critical';
        }

        if (
            $maintenanceMode
            || $storage['status'] !== 'Operational'
            || $cache['status'] !== 'Operational'
            || $queue['status'] !== 'Operational'
            || $scheduler['status'] !== 'Operational'
        ) {
            return 'Warning';
        }

        return 'Operational';
    }

    private function backupStatus(): array
    {
        try {
            $disk = Storage::disk('backups');
            $directory = $disk->path('');
            $accessible = is_dir($directory)
                ? is_readable($directory) && is_writable($directory)
                : is_dir(dirname($directory)) && is_writable(dirname($directory));

            if (! $accessible) {
                return [
                    'status' => 'Unavailable',
                    'configured' => true,
                    'directory_accessible' => false,
                    'recognized_files' => 0,
                    'most_recent_at' => null,
                    'most_recent_size' => null,
                    'integrity' => 'Not checked',
                    'message' => 'Private backup storage is not accessible.',
                ];
            }

            $files = is_dir($directory)
                ? array_values(array_filter(
                    $disk->files(),
                    function (string $file) use ($disk): bool {
                        if (
                            basename($file) !== $file
                            || preg_match('/\Adatabase-backup-\d{8}-\d{6}-[a-z0-9]{12}\.sql\z/D', $file) !== 1
                        ) {
                            return false;
                        }

                        $path = $disk->path($file);

                        return is_file($path) && ! is_link($path) && (int) filesize($path) > 0;
                    }
                ))
                : [];
            usort($files, fn (string $left, string $right): int => strcmp($right, $left));

            $latestPath = isset($files[0]) ? $disk->path($files[0]) : null;

            return [
                'status' => $files === [] ? 'Warning' : 'Operational',
                'configured' => true,
                'directory_accessible' => true,
                'recognized_files' => count($files),
                'most_recent_at' => $latestPath !== null
                    ? Carbon::createFromTimestamp(
                        (int) filemtime($latestPath),
                        config('app.timezone')
                    )
                    : null,
                'most_recent_size' => $latestPath !== null ? (int) filesize($latestPath) : null,
                'integrity' => 'Not checked',
                'message' => $files === []
                    ? 'Private backup storage is ready; no backups have been created.'
                    : 'Private backup storage is accessible and contains completed backup files.',
            ];
        } catch (Throwable) {
            return [
                'status' => 'Unavailable',
                'configured' => true,
                'directory_accessible' => false,
                'recognized_files' => null,
                'most_recent_at' => null,
                'most_recent_size' => null,
                'integrity' => 'Not checked',
                'message' => 'Private backup storage could not be checked.',
            ];
        }
    }
}
