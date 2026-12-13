<?php

namespace App\Support;

use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Env;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;

final class ProductionQueueConfigurationPolicy
{
    public const DECLARED_WORKER_TIMEOUT_SECONDS = 60;

    public const MINIMUM_RETRY_AFTER_SECONDS = 90;

    public const MINIMUM_WORKER_RETRY_AFTER_MARGIN_SECONDS = 30;

    private const PROTECTED_SCHEDULER_COMMANDS = [
        'schedule:run',
        'schedule:work',
        'vendors:deactivate-expired',
        'rental:send-payment-notifications',
        'rental-summary:retry-notifications',
        'rental:process-notification-outbox',
    ];

    public function assertPayloadConnectionIsValid(mixed $connectionName): void
    {
        $this->assertValid();

        if ($this->isProductionDeployment() && $connectionName !== 'database') {
            throw new RuntimeException('Queue payload connection must be "database".');
        }
    }

    public function assertValid(): void
    {
        if (! $this->isProductionDeployment()) {
            return;
        }

        $errors = [];
        $processEnvironment = $this->requireProcessEnvironment(
            'APP_ENV',
            $errors
        );
        $resolvedEnvironment = config('app.env');
        $this->requireStringMatch(
            'APP_ENV',
            'production',
            $processEnvironment,
            $resolvedEnvironment,
            $errors,
            'APP_ENV must be "production".'
        );

        $processDebug = $this->requireProcessEnvironment(
            'APP_DEBUG',
            $errors
        );
        $resolvedDebug = config('app.debug');
        $this->requireStrictBooleanMatch(
            'APP_DEBUG',
            false,
            $processDebug,
            $resolvedDebug,
            $errors
        );

        $processMarker = $this->requireProcessEnvironment(
            'STALLSPACE_PRODUCTION_DEPLOYMENT',
            $errors
        );
        $resolvedMarker = config('app.production_deployment');
        $this->requireStrictBooleanMatch(
            'STALLSPACE_PRODUCTION_DEPLOYMENT',
            true,
            $processMarker,
            $resolvedMarker,
            $errors
        );

        $processTimezone = $this->requireProcessEnvironment(
            'APP_TIMEZONE',
            $errors
        );
        $resolvedTimezone = config('app.timezone');
        $this->requireStringMatch(
            'APP_TIMEZONE',
            'Asia/Manila',
            $processTimezone,
            $resolvedTimezone,
            $errors,
            'APP_TIMEZONE must be "Asia/Manila".'
        );

        $processQueueConnection = $this->requireProcessEnvironment(
            'QUEUE_CONNECTION',
            $errors
        );
        $resolvedQueueConnection = config('queue.default');
        $this->requireStringMatch(
            'QUEUE_CONNECTION',
            'database',
            $processQueueConnection,
            $resolvedQueueConnection,
            $errors,
            'QUEUE_CONNECTION must be "database".'
        );

        $processQueueName = $this->requireProcessEnvironment(
            'DB_QUEUE',
            $errors
        );
        $databaseQueue = config('queue.connections.database');
        $resolvedQueueName = is_array($databaseQueue)
            ? ($databaseQueue['queue'] ?? null)
            : null;
        $this->requireStringMatch(
            'DB_QUEUE',
            'default',
            $processQueueName,
            $resolvedQueueName,
            $errors,
            'DB_QUEUE must be "default".'
        );

        $processQueueTable = $this->requireProcessEnvironment(
            'DB_QUEUE_TABLE',
            $errors
        );
        $resolvedQueueTable = is_array($databaseQueue)
            ? ($databaseQueue['table'] ?? null)
            : null;
        $this->requireStringMatch(
            'DB_QUEUE_TABLE',
            'jobs',
            $processQueueTable,
            $resolvedQueueTable,
            $errors,
            'DB_QUEUE_TABLE must be "jobs".'
        );

        $processRetryAfter = $this->requireProcessEnvironment(
            'DB_QUEUE_RETRY_AFTER',
            $errors
        );
        $resolvedRetryAfter = is_array($databaseQueue)
            ? ($databaseQueue['retry_after'] ?? null)
            : null;
        $this->requireRetryAfterMatch(
            $processRetryAfter,
            $resolvedRetryAfter,
            $errors
        );

        $processFailedDriver = $this->requireProcessEnvironment(
            'QUEUE_FAILED_DRIVER',
            $errors
        );
        $resolvedFailedDriver = config('queue.failed.driver');
        $this->requireStringMatch(
            'QUEUE_FAILED_DRIVER',
            'database-uuids',
            $processFailedDriver,
            $resolvedFailedDriver,
            $errors,
            'QUEUE_FAILED_DRIVER must be "database-uuids".'
        );

        $processCacheStore = $this->requireProcessEnvironment(
            'CACHE_STORE',
            $errors
        );
        $resolvedCacheStore = config('cache.default');
        $this->requireStringMatch(
            'CACHE_STORE',
            'database',
            $processCacheStore,
            $resolvedCacheStore,
            $errors,
            'CACHE_STORE must be "database".'
        );

        $processSmtpTimeout = $this->requireProcessEnvironment(
            'MAIL_TIMEOUT',
            $errors
        );
        $resolvedSmtpTimeout = config('mail.mailers.smtp.timeout');
        $this->requireSmtpTimeoutMatch(
            $processSmtpTimeout,
            $resolvedSmtpTimeout,
            $errors
        );

        if (! is_array($databaseQueue) || ($databaseQueue['driver'] ?? null) !== 'database') {
            $errors[] = 'queue.connections.database.driver must be "database".';
        }

        $databaseCache = config('cache.stores.database');
        if (! is_array($databaseCache) || ($databaseCache['driver'] ?? null) !== 'database') {
            $errors[] = 'cache.stores.database.driver must be "database".';
        }

        if (is_array($databaseQueue) && is_array($databaseCache)) {
            $this->validateSharedDatabaseConnections($databaseQueue, $databaseCache, $errors);
        }

        if ($errors !== []) {
            throw new RuntimeException(
                'Invalid production runtime configuration: '.implode(' ', array_unique($errors))
            );
        }
    }

    public function assertWorkerOptionsAreValid(
        string $connectionName,
        string $queue,
        WorkerOptions $options
    ): void {
        if (! $this->isProductionDeployment()) {
            return;
        }

        $this->assertValid();
        $this->assertWorkerRuntimeConfigurationIsValid(
            $connectionName,
            $queue,
            $options->timeout,
            $options->sleep,
            $options->maxTries
        );
    }

    public function assertConsoleCommandStartupIsValid(
        string $command,
        InputInterface $input
    ): void {
        if (! $this->isProductionDeployment()) {
            return;
        }

        if (in_array($command, self::PROTECTED_SCHEDULER_COMMANDS, true)) {
            $this->assertValid();

            return;
        }

        $isQueueWorker = $command === 'queue:work';
        $isQueueListener = $command === 'queue:listen';

        if (! $isQueueWorker && ! $isQueueListener) {
            return;
        }

        $this->assertValid();

        $connectionName = $input->getArgument('connection') ?: config('queue.default');
        $queue = $input->getOption('queue')
            ?: config("queue.connections.{$connectionName}.queue");

        $this->assertWorkerRuntimeConfigurationIsValid(
            $connectionName,
            $queue,
            $input->getOption('timeout'),
            $input->getOption('sleep'),
            $input->getOption('tries')
        );
    }

    public function isProductionDeployment(): bool
    {
        $processEnvironment = Env::get('APP_ENV');
        $processMarker = Env::get('STALLSPACE_PRODUCTION_DEPLOYMENT');

        return $this->isProductionEnvironment($processEnvironment)
            || $this->isEnabled($processMarker)
            || $this->markerValueIsPresentAndNotStrictFalse($processMarker);
    }

    public function assertActivationRetryAfterIsSafe(mixed $retryAfter): void
    {
        if (! is_numeric($retryAfter) || (int) $retryAfter < self::MINIMUM_RETRY_AFTER_SECONDS) {
            throw new RuntimeException(
                'Activation email delivery requires queue retry_after to be at least '
                .self::MINIMUM_RETRY_AFTER_SECONDS.' seconds.'
            );
        }
    }

    private function assertWorkerRuntimeConfigurationIsValid(
        mixed $connectionName,
        mixed $queue,
        mixed $timeout,
        mixed $sleep,
        mixed $tries
    ): void {
        $errors = [];

        if ($connectionName !== 'database') {
            $errors[] = 'Worker connection must be "database".';
        }

        if ($queue !== 'default') {
            $errors[] = 'Worker queue must be "default".';
        }

        $timeoutSeconds = $this->integerValue($timeout);
        if (
            $timeoutSeconds === null
            || $timeoutSeconds < 1
            || $timeoutSeconds > self::DECLARED_WORKER_TIMEOUT_SECONDS
        ) {
            $errors[] = 'Worker timeout must be a positive integer no greater than 60 seconds.';
        }

        $retryAfter = config('queue.connections.database.retry_after');
        if (
            $timeoutSeconds !== null
            && (
                ! is_numeric($retryAfter)
                || (int) $retryAfter < $timeoutSeconds + self::MINIMUM_WORKER_RETRY_AFTER_MARGIN_SECONDS
            )
        ) {
            $errors[] = 'DB_QUEUE_RETRY_AFTER must be at least 30 seconds greater than the effective worker timeout.';
        }

        if ($this->integerValue($sleep) !== 3) {
            $errors[] = 'Worker sleep must be 3 seconds.';
        }

        if ($this->integerValue($tries) !== 3) {
            $errors[] = 'Worker tries must be 3.';
        }

        if ($errors !== []) {
            throw new RuntimeException(
                'Invalid production worker configuration: '.implode(' ', $errors)
            );
        }
    }

    private function validateSharedDatabaseConnections(
        array $databaseQueue,
        array $databaseCache,
        array &$errors
    ): void {
        $defaultConnection = config('database.default');
        $connections = config('database.connections');

        if (
            ! is_string($defaultConnection)
            || trim($defaultConnection) === ''
            || ! is_array($connections)
            || ! isset($connections[$defaultConnection])
            || ! is_array($connections[$defaultConnection])
        ) {
            $errors[] = 'database.default must name a configured database connection.';

            return;
        }

        if (
            ! is_string($connections[$defaultConnection]['driver'] ?? null)
            || trim($connections[$defaultConnection]['driver']) === ''
        ) {
            $errors[] = 'database.default connection must have a configured driver.';
        }

        $queueConnection = $this->connectionName($databaseQueue['connection'] ?? null, $defaultConnection);
        $cacheConnection = $this->connectionName($databaseCache['connection'] ?? null, $defaultConnection);
        $lockConnection = $this->connectionName(
            $databaseCache['lock_connection'] ?? null,
            $cacheConnection ?? $defaultConnection
        );
        $failedJobs = config('queue.failed');
        $failedJobsConnection = is_array($failedJobs)
            ? $this->connectionName($failedJobs['database'] ?? null, $defaultConnection)
            : null;

        foreach ([
            'queue.connections.database.connection' => $queueConnection,
            'cache.stores.database.connection' => $cacheConnection,
            'cache.stores.database.lock_connection' => $lockConnection,
            'queue.failed.database' => $failedJobsConnection,
        ] as $setting => $connectionName) {
            if (
                $connectionName === null
                || $connectionName !== $defaultConnection
                || ! isset($connections[$connectionName])
                || ! is_array($connections[$connectionName])
            ) {
                $errors[] = $setting.' must resolve to the configured database.default connection.';
            }
        }
    }

    private function connectionName(mixed $connectionName, string $fallback): ?string
    {
        if ($connectionName === null) {
            return $fallback;
        }

        if (! is_string($connectionName) || trim($connectionName) === '') {
            return null;
        }

        return $connectionName;
    }

    private function requireProcessEnvironment(string $variable, array &$errors): mixed
    {
        $value = Env::get($variable);

        if ($value === null || $value === '' || (is_string($value) && trim($value) === '')) {
            $errors[] = $variable.' must be explicitly configured in the process environment.';
        }

        return $value;
    }

    private function requireStringMatch(
        string $variable,
        string $approved,
        mixed $processValue,
        mixed $resolvedValue,
        array &$errors,
        string $resolvedMessage
    ): void {
        if (
            is_string($processValue)
            && $processValue === $approved
        ) {
            // The process value is valid.
        } elseif (
            $processValue !== null
            && $processValue !== ''
        ) {
            $errors[] = $variable.' must be "'.$approved.'" in the process environment.';
        }

        if ($resolvedValue !== $approved) {
            $errors[] = $resolvedMessage;
        }

        if (
            is_string($processValue)
            && $processValue === $approved
            && $resolvedValue !== $approved
        ) {
            $errors[] = $variable.' must agree with the resolved Laravel configuration.';
        } elseif (
            $resolvedValue === $approved
            && (
                ! is_string($processValue)
                || $processValue !== $approved
            )
            && $processValue !== null
            && $processValue !== ''
        ) {
            $errors[] = $variable.' must agree with the resolved Laravel configuration.';
        }
    }

    private function requireStrictBooleanMatch(
        string $variable,
        bool $approved,
        mixed $processValue,
        mixed $resolvedValue,
        array &$errors
    ): void {
        $processBoolean = $approved
            ? (
                $processValue === true
                || (is_string($processValue) && $processValue === 'true')
            )
            : (
                $processValue === false
                || (is_string($processValue) && $processValue === 'false')
            );

        if (
            $processValue !== null
            && $processValue !== ''
            && ! $processBoolean
        ) {
            $errors[] = $variable.' must be '
                .($approved ? 'true' : 'false')
                .' in the process environment.';
        }

        if ($resolvedValue !== $approved) {
            $errors[] = $variable.' must be '
                .($approved ? 'true' : 'false')
                .' in resolved Laravel configuration.';
        }

        if (
            $processBoolean
            && $resolvedValue !== $approved
        ) {
            $errors[] = $variable.' must agree with the resolved Laravel configuration.';
        }
    }

    private function requireSmtpTimeoutMatch(
        mixed $processValue,
        mixed $resolvedValue,
        array &$errors
    ): void {
        $processTimeout = null;
        if (
            is_int($processValue)
            || (
                is_string($processValue)
                && preg_match('/\A\d+\z/', $processValue) === 1
            )
        ) {
            $processTimeout = (int) $processValue;
        }

        if (
            $processValue !== null
            && $processValue !== ''
            && (
                $processTimeout === null
                || $processTimeout < 1
                || $processTimeout > 20
            )
        ) {
            $errors[] = 'MAIL_TIMEOUT must be a digits-only integer between 1 and 20 in the process environment.';
        }

        $resolvedTimeout = null;
        if (
            is_int($resolvedValue)
            || (
                is_string($resolvedValue)
                && preg_match('/\A\d+\z/', $resolvedValue) === 1
            )
        ) {
            $resolvedTimeout = (int) $resolvedValue;
        }

        if (
            $resolvedTimeout === null
            || $resolvedTimeout < 1
            || $resolvedTimeout > 20
        ) {
            $errors[] = 'MAIL_TIMEOUT must be a digits-only integer between 1 and 20 in resolved Laravel configuration.';
        }

        if (
            $processTimeout !== null
            && $resolvedTimeout !== null
            && $processTimeout !== $resolvedTimeout
        ) {
            $errors[] = 'MAIL_TIMEOUT must agree with the resolved Laravel configuration.';
        }
    }

    private function requireRetryAfterMatch(
        mixed $processValue,
        mixed $resolvedValue,
        array &$errors
    ): void {
        $processRetryAfter = null;
        if (
            is_int($processValue)
            || (
                is_string($processValue)
                && preg_match('/\A\d+\z/', $processValue) === 1
            )
        ) {
            $processRetryAfter = (int) $processValue;
        }

        if (
            $processValue !== null
            && $processValue !== ''
            && (
                $processRetryAfter === null
                || $processRetryAfter !== self::MINIMUM_RETRY_AFTER_SECONDS
            )
        ) {
            $errors[] = 'DB_QUEUE_RETRY_AFTER must be the numeric value 90 in the process environment.';
        }

        $resolvedRetryAfter = is_int($resolvedValue)
            ? $resolvedValue
            : (
                is_string($resolvedValue)
                    && preg_match('/\A\d+\z/', trim($resolvedValue)) === 1
                    ? (int) trim($resolvedValue)
                    : null
            );

        if (
            $resolvedRetryAfter === null
            || $resolvedRetryAfter !== self::MINIMUM_RETRY_AFTER_SECONDS
        ) {
            $errors[] = 'DB_QUEUE_RETRY_AFTER must be the numeric value 90 in resolved Laravel configuration.';
        }

        if (
            $processRetryAfter !== null
            && $resolvedRetryAfter !== null
            && $processRetryAfter !== $resolvedRetryAfter
        ) {
            $errors[] = 'DB_QUEUE_RETRY_AFTER must agree with the resolved Laravel configuration.';
        }
    }

    private function integerValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value) || preg_match('/\A-?\d+\z/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    private function environmentValueIsPresent(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    private function isEnabled(mixed $value): bool
    {
        return $value === true
            || (is_string($value) && $value === 'true');
    }

    private function markerValueIsPresentAndNotStrictFalse(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        if ($value === false) {
            return false;
        }

        return ! (is_string($value) && $value === 'false');
    }

    private function isProductionEnvironment(mixed $value): bool
    {
        return is_string($value) && strtolower(trim($value)) === 'production';
    }
}
