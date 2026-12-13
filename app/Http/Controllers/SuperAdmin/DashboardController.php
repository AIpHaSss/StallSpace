<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $databaseAvailable = false;
        $totalAdministrators = null;
        $activeAdministrators = null;
        $inactiveAdministrators = null;
        $administratorStatusAvailable = false;
        $recentActivities = collect();
        $auditActivitiesAvailable = false;

        try {
            DB::connection()->select('select 1');
            $databaseAvailable = true;
        } catch (Throwable $exception) {
            report($exception);
        }

        if ($databaseAvailable) {
            try {
                $administratorStatusAvailable = Schema::hasColumn('administrator', 'is_active');
                $statistics = Administrator::query()->selectRaw('COUNT(*) as total');

                if ($administratorStatusAvailable) {
                    $statistics
                        ->selectRaw('SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active')
                        ->selectRaw('SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive');
                }

                $statistics = $statistics->first();
                $totalAdministrators = (int) $statistics->total;

                if ($administratorStatusAvailable) {
                    $activeAdministrators = (int) $statistics->active;
                    $inactiveAdministrators = (int) $statistics->inactive;
                }
            } catch (Throwable $exception) {
                report($exception);
            }

            try {
                $recentActivities = AuditLog::query()
                    ->select([
                        'audit_id',
                        'actor_type',
                        'actor_name',
                        'action',
                        'module',
                        'description',
                        'created_at',
                    ])
                    ->orderByDesc('created_at')
                    ->orderByDesc('audit_id')
                    ->limit(10)
                    ->get()
                    ->map(static function (AuditLog $activity): array {
                        $actorType = match ($activity->actor_type) {
                            'super_admin' => 'Super Admin',
                            'admin' => 'Market Administrator',
                            'vendor' => 'Vendor',
                            default => 'Other',
                        };

                        return [
                            'actorName' => $activity->actor_name ?: 'Unknown actor',
                            'actorType' => $actorType,
                            'action' => $activity->action,
                            'module' => $activity->module,
                            'description' => $activity->description,
                            'createdAt' => $activity->created_at,
                        ];
                    });
                $auditActivitiesAvailable = true;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $storageAvailable = false;

        try {
            $storageAvailable = Storage::disk()->getDriver()->directoryExists('');
        } catch (Throwable $exception) {
            report($exception);
        }

        $maintenanceMode = app()->isDownForMaintenance();
        $applicationStatus = $maintenanceMode
            ? 'Maintenance mode'
            : ($databaseAvailable && $storageAvailable ? 'Operational' : 'Degraded');
        $superAdmin = $request->attributes->get('super_admin');

        return view('super-admin.dashboard', [
            'superAdmin' => $superAdmin,
            'totalAdministrators' => $totalAdministrators,
            'activeAdministrators' => $activeAdministrators,
            'inactiveAdministrators' => $inactiveAdministrators,
            'administratorStatusAvailable' => $administratorStatusAvailable,
            'databaseAvailable' => $databaseAvailable,
            'storageAvailable' => $storageAvailable,
            'applicationStatus' => $applicationStatus,
            'recentActivities' => $recentActivities,
            'auditActivitiesAvailable' => $auditActivitiesAvailable,
            'lastSuccessfulLogin' => $superAdmin->last_login_at,
        ]);
    }
}
