<?php

namespace App\Services;

use App\Models\VendorDocument;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class VendorDocumentDeletionService
{
    public function delete(VendorDocument $document): ?string
    {
        if ($document->verification_status === 'Verified') {
            throw new RuntimeException(
                'This document has already been approved and cannot be deleted.'
            );
        }

        $filePath = $document->file_path;

        if (! is_string($filePath) || trim($filePath) === '') {
            $this->deleteRecord($document, $filePath);

            return null;
        }

        $vendorId = (int) $document->vendor_id;
        $documentId = (int) $document->document_id;
        $disk = Storage::disk('local');
        $filePath = $this->validatedFilePath($disk, $vendorId, $filePath);

        try {
            $fileExists = $disk->exists($filePath);
        } catch (Throwable $exception) {
            report($exception);

            throw new RuntimeException(
                'The uploaded file could not be checked. The document record was retained.'
            );
        }

        if (! $fileExists) {
            throw new RuntimeException(
                'The uploaded file is missing. The document record was retained.'
            );
        }

        $recoveryPath = 'vendor-documents/'.$vendorId
            .'/.deletion-recovery-'.$documentId.'-'.Str::uuid();

        try {
            $copied = $disk->copy($filePath, $recoveryPath);
            $recoveryCopyExists = $copied && $disk->exists($recoveryPath);
        } catch (Throwable $exception) {
            report($exception);
            $this->removeRecoveryCopy($disk, $recoveryPath, $vendorId, $documentId);

            throw new RuntimeException(
                'A private recovery copy could not be created. The document was not deleted.'
            );
        }

        if (! $recoveryCopyExists) {
            $this->removeRecoveryCopy($disk, $recoveryPath, $vendorId, $documentId);

            throw new RuntimeException(
                'A private recovery copy could not be created. The document was not deleted.'
            );
        }

        try {
            $fileDeleted = $disk->delete($filePath);
        } catch (Throwable $exception) {
            report($exception);
            $fileDeleted = false;
        }

        if (! $fileDeleted) {
            try {
                $fileRestored = $disk->exists($filePath)
                    || $this->restoreFile($disk, $recoveryPath, $filePath);
            } catch (Throwable $exception) {
                report($exception);
                $fileRestored = false;
            }
            $recoveryRemoved = $fileRestored
                && $this->removeRecoveryCopy($disk, $recoveryPath, $vendorId, $documentId);

            Log::error('A vendor document file could not be deleted.', [
                'vendor_id' => $vendorId,
                'document_id' => $documentId,
                'file_restored' => $fileRestored,
                'recovery_copy_removed' => $recoveryRemoved,
            ]);

            if (! $fileRestored) {
                throw new RuntimeException(
                    'The file could not be deleted. Its document record was retained and a private recovery copy remains.'
                );
            }

            if (! $recoveryRemoved) {
                throw new RuntimeException(
                    'The file could not be deleted. Its document record and original file were retained, but a recovery copy remains.'
                );
            }

            throw new RuntimeException(
                'The uploaded file could not be deleted. The document record and file were retained.'
            );
        }

        try {
            $this->deleteRecord($document, $filePath);
        } catch (Throwable $exception) {
            report($exception);
            $fileRestored = $this->restoreFile($disk, $recoveryPath, $filePath);

            if (! $fileRestored) {
                Log::critical('A vendor document could not be restored after its database deletion failed.', [
                    'vendor_id' => $vendorId,
                    'document_id' => $documentId,
                ]);

                throw new RuntimeException(
                    'The document record was retained, but its file could not be restored. A private recovery copy remains.'
                );
            }

            $recoveryRemoved = $this->removeRecoveryCopy(
                $disk,
                $recoveryPath,
                $vendorId,
                $documentId
            );

            if (! $recoveryRemoved) {
                throw new RuntimeException(
                    'The database operation failed. The document and original file were retained, but a recovery copy remains.'
                );
            }

            throw new RuntimeException(
                'The database operation failed. The document record and file were retained.'
            );
        }

        if (! $this->removeRecoveryCopy($disk, $recoveryPath, $vendorId, $documentId)) {
            return 'The document record was removed, but its private recovery copy could not be cleaned up.';
        }

        return null;
    }

    private function deleteRecord(
        VendorDocument $document,
        ?string $expectedFilePath
    ): void {
        DB::transaction(function () use ($document, $expectedFilePath): void {
            $lockedDocument = VendorDocument::query()
                ->whereKey($document->document_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedDocument->verification_status === 'Verified') {
                throw new RuntimeException(
                    'This document has already been approved and cannot be deleted.'
                );
            }

            if ($lockedDocument->file_path !== $expectedFilePath) {
                throw new RuntimeException(
                    'The document changed while deletion was in progress.'
                );
            }

            if (! $lockedDocument->delete()) {
                throw new RuntimeException('The document record could not be deleted.');
            }
        });
    }

    private function validatedFilePath(
        FilesystemAdapter $disk,
        int $vendorId,
        string $filePath
    ): string {
        $prefix = 'vendor-documents/'.$vendorId.'/';
        $segments = explode('/', $filePath);

        if (
            str_contains($filePath, '\\')
            || ! str_starts_with($filePath, $prefix)
            || in_array('', $segments, true)
            || in_array('.', $segments, true)
            || in_array('..', $segments, true)
        ) {
            throw new RuntimeException(
                'The document file is outside its private vendor directory. No data was deleted.'
            );
        }

        $diskRoot = realpath($disk->path(''));
        $vendorDirectory = realpath($disk->path('vendor-documents/'.$vendorId));
        $absoluteFilePath = $disk->path($filePath);
        $realFilePath = realpath($absoluteFilePath);

        if (
            $diskRoot === false
            || $vendorDirectory === false
            || $realFilePath === false
            || is_link($absoluteFilePath)
            || ! is_file($realFilePath)
            || ! $this->isWithinDirectory($vendorDirectory, $diskRoot)
            || ! $this->isWithinDirectory($realFilePath, $vendorDirectory)
        ) {
            throw new RuntimeException(
                'The document file is outside its private vendor directory. No data was deleted.'
            );
        }

        return $filePath;
    }

    private function isWithinDirectory(string $path, string $directory): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $directory = rtrim(str_replace('\\', '/', $directory), '/').'/';

        return strncasecmp($path.'/', $directory, strlen($directory)) === 0;
    }

    private function restoreFile(
        FilesystemAdapter $disk,
        string $recoveryPath,
        string $filePath
    ): bool {
        try {
            if ($disk->exists($filePath)) {
                return true;
            }

            return $disk->copy($recoveryPath, $filePath)
                && $disk->exists($filePath);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    private function removeRecoveryCopy(
        FilesystemAdapter $disk,
        string $recoveryPath,
        int $vendorId,
        int $documentId
    ): bool {
        try {
            if (! $disk->exists($recoveryPath)) {
                return true;
            }

            if ($disk->delete($recoveryPath)) {
                return true;
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        Log::error('A temporary vendor document recovery copy could not be removed.', [
            'vendor_id' => $vendorId,
            'document_id' => $documentId,
        ]);

        return false;
    }
}
