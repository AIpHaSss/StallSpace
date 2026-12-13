<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class DatabaseBackupManager
{
    private const DISK = 'backups';

    public function __construct(private readonly MySqlDumpExporter $exporter) {}

    public function list(): array
    {
        $disk = Storage::disk(self::DISK);
        File::ensureDirectoryExists($this->backupDirectory($disk));
        $files = array_filter(
            $disk->files(),
            fn (string $file): bool => $this->isBackupFile($file)
        );

        usort($files, fn (string $left, string $right): int => strcmp($right, $left));

        return array_map(function (string $filename) use ($disk): array {
            $path = $disk->path($filename);

            return [
                'filename' => $filename,
                'created_at' => Carbon::createFromTimestamp(
                    (int) filemtime($path),
                    config('app.timezone')
                ),
                'size' => (int) filesize($path),
                'sha256' => $this->checksumFor($filename),
                'status' => 'Available',
            ];
        }, array_values($files));
    }

    public function overview(): array
    {
        $disk = Storage::disk(self::DISK);
        $directory = $this->backupDirectory($disk);
        $accessible = is_dir($directory)
            ? is_readable($directory) && is_writable($directory)
            : is_dir(dirname($directory)) && is_writable(dirname($directory));
        $backups = $accessible && is_dir($directory) ? $this->list() : [];

        return [
            'storage_status' => ! $accessible
                ? 'Unavailable'
                : ($backups === [] ? 'Ready' : 'Available'),
            'storage_accessible' => $accessible,
            'count' => count($backups),
            'total_size' => array_sum(array_column($backups, 'size')),
            'latest' => $backups[0]['created_at'] ?? null,
            'backups' => $backups,
        ];
    }

    public function create(): string
    {
        $disk = Storage::disk(self::DISK);
        $directory = $this->backupDirectory($disk);
        File::ensureDirectoryExists($directory);

        $filename = 'database-backup-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(12)).'.sql';
        $partialFilename = $filename.'.partial';
        $partialPath = $disk->path($partialFilename);
        $finalPath = $disk->path($filename);
        $checksumPath = $finalPath.'.sha256';
        $checksumCreated = false;
        $backupPromoted = false;

        try {
            $handle = fopen($partialPath, 'xb');

            if ($handle === false) {
                throw new DatabaseBackupException(
                    'A private backup file could not be created.'
                );
            }

            fclose($handle);
            $this->exporter->export($partialPath);

            if (! is_file($partialPath) || filesize($partialPath) === 0) {
                throw new DatabaseBackupException(
                    'The database export produced no usable backup file.'
                );
            }

            $checksum = hash_file('sha256', $partialPath);

            if ($checksum === false) {
                throw new DatabaseBackupException(
                    'The backup integrity checksum could not be calculated.'
                );
            }

            $checksumHandle = fopen($checksumPath, 'x');

            if ($checksumHandle === false) {
                throw new DatabaseBackupException(
                    'A checksum file for the completed backup could not be created.'
                );
            }

            $checksumCreated = true;
            $checksumWritten = fwrite($checksumHandle, $checksum.PHP_EOL);
            $checksumFlushed = fflush($checksumHandle);
            fclose($checksumHandle);

            if ($checksumWritten !== strlen($checksum.PHP_EOL) || ! $checksumFlushed) {
                throw new DatabaseBackupException(
                    'The backup integrity checksum could not be saved.'
                );
            }

            if (
                file_exists($finalPath)
                || is_link($finalPath)
                || ! @link($partialPath, $finalPath)
            ) {
                throw new DatabaseBackupException(
                    'The completed backup could not be safely finalized without overwriting an existing backup.'
                );
            }
            $backupPromoted = true;

            if (! @unlink($partialPath)) {
                report(new \RuntimeException(
                    'A completed temporary backup could not be removed after promotion.'
                ));
            }

            return $filename;
        } catch (DatabaseBackupException $exception) {
            if ($checksumCreated && ! $backupPromoted) {
                $this->removeChecksumFile($checksumPath);
            }

            if (! $this->removePartialFile($partialPath)) {
                throw new DatabaseBackupException(
                    'Backup creation failed, and an incomplete file could not be removed from private storage.'
                );
            }

            throw $exception;
        } catch (Throwable $exception) {
            if ($checksumCreated && ! $backupPromoted) {
                $this->removeChecksumFile($checksumPath);
            }

            if (! $this->removePartialFile($partialPath)) {
                report($exception);

                throw new DatabaseBackupException(
                    'Backup creation failed, and an incomplete file could not be removed from private storage.'
                );
            }

            report($exception);

            throw new DatabaseBackupException(
                'The database backup could not be completed. No partial backup was retained.'
            );
        }
    }

    public function path(string $filename): string
    {
        $disk = Storage::disk(self::DISK);
        $directory = $this->backupDirectory($disk);

        if (! $this->isValidFilename($filename)) {
            throw new BackupNotFoundException('The requested backup was not found.');
        }

        $path = $disk->path($filename);
        $pathDirectory = rtrim(str_replace('\\', '/', dirname($path)), '/');
        $backupDirectory = rtrim(str_replace('\\', '/', $directory), '/');

        if (
            strcasecmp($pathDirectory, $backupDirectory) !== 0
            || ! $this->isBackupFile($filename)
            || is_link($path)
        ) {
            throw new BackupNotFoundException('The requested backup was not found.');
        }

        return $path;
    }

    public function delete(string $filename): void
    {
        $path = $this->path($filename);

        if (! @unlink($path)) {
            throw new DatabaseBackupException(
                'The selected backup could not be deleted.'
            );
        }

        $this->removeChecksumFile($path.'.sha256');
    }

    private function backupDirectory(FilesystemAdapter $disk): string
    {
        $directory = $disk->path('');
        $resolvedDirectory = realpath($directory);
        $resolvedParent = realpath(dirname($directory));
        $effectiveDirectory = $resolvedDirectory !== false
            ? $resolvedDirectory
            : ($resolvedParent !== false
                ? $resolvedParent.DIRECTORY_SEPARATOR.basename($directory)
                : $directory);
        $normalizedDirectory = rtrim(
            str_replace('\\', '/', $effectiveDirectory),
            '/'
        );
        $publicDirectory = rtrim(
            str_replace('\\', '/', realpath(public_path()) ?: public_path()),
            '/'
        );

        if (
            strcasecmp($normalizedDirectory, $publicDirectory) === 0
            || strncasecmp($normalizedDirectory, $publicDirectory.'/', strlen($publicDirectory) + 1) === 0
        ) {
            throw new DatabaseBackupException(
                'Backup storage must be outside the public web directory.'
            );
        }

        return $resolvedDirectory !== false ? $resolvedDirectory : $effectiveDirectory;
    }

    private function isBackupFile(string $file): bool
    {
        if (
            basename($file) !== $file
            || ! $this->isValidFilename($file)
        ) {
            return false;
        }

        $path = Storage::disk(self::DISK)->path($file);

        return is_file($path) && ! is_link($path) && (int) filesize($path) > 0;
    }

    private function isValidFilename(string $filename): bool
    {
        return preg_match(
            '/\Adatabase-backup-\d{8}-\d{6}-[a-z0-9]{12}\.sql\z/D',
            $filename
        ) === 1;
    }

    private function removePartialFile(string $path): bool
    {
        if (! is_file($path)) {
            return true;
        }

        if (! @unlink($path)) {
            report(new \RuntimeException(
                'A failed partial backup could not be removed from private storage.'
            ));

            return false;
        }

        return true;
    }

    private function checksumFor(string $filename): ?string
    {
        $path = Storage::disk(self::DISK)->path($filename.'.sha256');

        if (! is_file($path) || is_link($path)) {
            return null;
        }

        $checksum = trim((string) file_get_contents($path));

        return preg_match('/\A[a-f0-9]{64}\z/i', $checksum) === 1
            ? strtolower($checksum)
            : null;
    }

    private function removeChecksumFile(string $path): void
    {
        if (is_file($path) && ! @unlink($path)) {
            report(new \RuntimeException(
                'A backup checksum file could not be removed from private storage.'
            ));
        }
    }
}
