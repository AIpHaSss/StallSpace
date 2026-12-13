<?php

namespace App\Support;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class MySqlDumpExporter
{
    public function export(string $destination): void
    {
        $connectionName = (string) config('database.default', '');
        $connection = config("database.connections.{$connectionName}", []);
        $driver = is_array($connection) ? ($connection['driver'] ?? null) : null;

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new DatabaseBackupException(
                'Database backups require a MySQL or MariaDB connection.'
            );
        }

        $binary = $this->findDumpBinary();

        if ($binary === null) {
            throw new DatabaseBackupException(
                'The mysqldump utility is unavailable to the application. No backup was created.'
            );
        }

        try {
            $connection = $this->connectionFromUrl($connection);
        } catch (DatabaseBackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new DatabaseBackupException(
                'The configured database connection could not be interpreted. No backup was created.'
            );
        }

        $database = (string) ($connection['database'] ?? '');

        if ($database === '') {
            throw new DatabaseBackupException(
                'The configured database could not be identified. No backup was created.'
            );
        }

        $credentialsPath = null;

        try {
            $privateDirectory = $this->privateDirectory();

            if (! is_dir($privateDirectory) && ! mkdir($privateDirectory, 0770, true) && ! is_dir($privateDirectory)) {
                throw new DatabaseBackupException(
                    'Private storage is unavailable. No backup was created.'
                );
            }

            $credentialsPath = tempnam($privateDirectory, '.backup-client-');

            if ($credentialsPath === false) {
                throw new DatabaseBackupException(
                    'A temporary private database configuration could not be created.'
                );
            }

            if (file_put_contents($credentialsPath, $this->clientOptions($connection), LOCK_EX) === false) {
                throw new DatabaseBackupException(
                    'A temporary private database configuration could not be written.'
                );
            }

            if (! $this->secureCredentialFile($credentialsPath)) {
                throw new DatabaseBackupException(
                    'Database client file permissions could not be secured. No backup was created.'
                );
            }

            $process = new Process([
                $binary,
                '--defaults-extra-file='.$credentialsPath,
                '--single-transaction',
                '--quick',
                '--hex-blob',
                '--triggers',
                '--routines',
                '--events',
                '--result-file='.$destination,
                '--',
                $database,
            ]);
            $process->setTimeout(3600);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new DatabaseBackupException(
                    'The database export failed. Check database export permissions and mysqldump availability.'
                );
            }

            if (! is_file($destination) || filesize($destination) === 0) {
                throw new DatabaseBackupException(
                    'The database export produced no usable backup file.'
                );
            }
        } catch (DatabaseBackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new DatabaseBackupException(
                'The database export could not be completed. No backup was created.'
            );
        } finally {
            if (is_string($credentialsPath) && is_file($credentialsPath) && ! unlink($credentialsPath)) {
                throw new DatabaseBackupException(
                    'Temporary database configuration could not be safely removed.'
                );
            }
        }
    }

    protected function privateDirectory(): string
    {
        return storage_path('app/private');
    }

    protected function findDumpBinary(): ?string
    {
        return (new ExecutableFinder)->find('mysqldump');
    }

    protected function secureCredentialFile(string $path): bool
    {
        if (! chmod($path, 0600)) {
            return false;
        }

        $permissions = fileperms($path);

        return $permissions !== false
            && ($permissions & 0777) === 0600;
    }

    private function connectionFromUrl(array $connection): array
    {
        $url = $connection['url'] ?? null;

        if (! is_string($url) || $url === '') {
            return $connection;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            throw new DatabaseBackupException(
                'The configured database connection could not be interpreted. No backup was created.'
            );
        }

        return array_merge($connection, [
            'host' => $parts['host'] ?? ($connection['host'] ?? ''),
            'port' => $parts['port'] ?? ($connection['port'] ?? ''),
            'database' => isset($parts['path'])
                ? rawurldecode(ltrim($parts['path'], '/'))
                : ($connection['database'] ?? ''),
            'username' => isset($parts['user'])
                ? rawurldecode($parts['user'])
                : ($connection['username'] ?? ''),
            'password' => isset($parts['pass'])
                ? rawurldecode($parts['pass'])
                : ($connection['password'] ?? ''),
        ]);
    }

    private function clientOptions(array $connection): string
    {
        $options = ['[client]'];
        $socket = (string) ($connection['unix_socket'] ?? '');

        if ($socket !== '') {
            $options[] = 'socket='.$this->quoteOption($socket);
        } else {
            $host = (string) ($connection['host'] ?? '');

            if ($host !== '') {
                $options[] = 'host='.$this->quoteOption($host);
            }

            $port = $connection['port'] ?? null;

            if (is_numeric($port)) {
                $options[] = 'port='.(int) $port;
            }
        }

        $options[] = 'user='.$this->quoteOption((string) ($connection['username'] ?? ''));
        $options[] = 'password='.$this->quoteOption((string) ($connection['password'] ?? ''));

        return implode(PHP_EOL, $options).PHP_EOL;
    }

    private function quoteOption(string $value): string
    {
        $escaped = str_replace(
            ['\\', '"', "\n", "\r", "\t"],
            ['\\\\', '\\"', '\\n', '\\r', '\\t'],
            $value
        );

        return '"'.$escaped.'"';
    }
}
