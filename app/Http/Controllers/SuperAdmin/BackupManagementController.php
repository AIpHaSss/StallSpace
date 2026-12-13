<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\AuditLogger;
use App\Support\BackupNotFoundException;
use App\Support\DatabaseBackupException;
use App\Support\DatabaseBackupManager;
use App\Support\PortalNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BackupManagementController extends Controller
{
    public function index(DatabaseBackupManager $backups): View
    {
        $overview = $backups->overview();

        return view('super-admin.backups.index', [
            'backups' => $overview['backups'],
            'summary' => $overview,
        ]);
    }

    public function store(
        Request $request,
        DatabaseBackupManager $backups,
        PortalNotificationService $notifications
    ): RedirectResponse {
        try {
            $filename = $backups->create();
        } catch (DatabaseBackupException $exception) {
            report($exception);
            $notifications->sendToActiveSuperAdministratorsAfterCommitSafely(
                category: 'system.backup.failed',
                title: 'Database backup failed',
                message: 'A database backup attempt could not be completed. Review Backup Management for the current system state.',
                relatedRecordType: 'database_backup',
                destinationRoute: 'super-admin.backups.index',
                displayReference: 'Backup creation failed',
            );

            return redirect()->route('super-admin.backups.index')
                ->with('error', $exception->getMessage());
        }

        AuditLogger::record(
            $request,
            'backup_created',
            'Backup Management',
            'Created database backup '.$filename,
            $filename
        );

        $notifications->sendToActiveSuperAdministratorsAfterCommitSafely(
            category: 'system.backup.completed',
            title: 'Database backup completed',
            message: "Database backup {$filename} completed successfully.",
            relatedRecordType: 'database_backup',
            relatedRecordId: $filename,
            destinationRoute: 'super-admin.backups.index',
            displayReference: $filename,
        );

        return redirect()->route('super-admin.backups.index')
            ->with('success', 'Database backup created successfully.');
    }

    public function download(
        Request $request,
        string $filename,
        DatabaseBackupManager $backups
    ): BinaryFileResponse {
        try {
            $path = $backups->path($filename);
        } catch (BackupNotFoundException) {
            abort(404);
        } catch (DatabaseBackupException $exception) {
            report($exception);

            abort(503, 'Backup storage is temporarily unavailable.');
        }

        AuditLogger::record(
            $request,
            'backup_downloaded',
            'Backup Management',
            'Downloaded database backup '.$filename,
            $filename
        );

        return response()->download($path, $filename, [
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    public function destroy(
        Request $request,
        string $filename,
        DatabaseBackupManager $backups
    ): RedirectResponse {
        $request->validate([
            'confirmed' => ['required', 'accepted'],
        ]);

        try {
            $backups->delete($filename);
        } catch (BackupNotFoundException) {
            abort(404);
        } catch (DatabaseBackupException $exception) {
            report($exception);

            return redirect()->route('super-admin.backups.index')
                ->with('error', $exception->getMessage());
        }

        AuditLogger::record(
            $request,
            'backup_deleted',
            'Backup Management',
            'Deleted database backup '.$filename,
            $filename
        );

        return redirect()->route('super-admin.backups.index')
            ->with('success', 'Database backup deleted successfully.');
    }
}
