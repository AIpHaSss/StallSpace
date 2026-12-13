<?php

namespace App\Support;

use App\Models\Administrator;
use App\Models\AuditLog;
use App\Models\MarketStaff;
use App\Models\SuperAdmin;
use App\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class AuditLogger
{
    public static function recordSystem(
        string $action,
        string $module,
        string $description,
        int|string|null $affectedRecordId = null
    ): void {
        try {
            AuditLog::create([
                'actor_type' => 'system',
                'actor_id' => null,
                'actor_name' => 'StallSpace Scheduler',
                'action' => $action,
                'module' => $module,
                'description' => $description,
                'affected_record_id' => $affectedRecordId === null
                    ? null
                    : (string) $affectedRecordId,
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public static function record(
        Request $request,
        string $action,
        string $module,
        string $description,
        int|string|null $affectedRecordId = null
    ): void {
        try {
            $actorType = null;
            $actorId = null;
            $actorName = null;
            $actorUsername = null;

            if (
                $request->attributes->get('audit_actor_type') === 'market_staff'
                && $request->session()->has('market_staff_id')
            ) {
                $actorType = 'market_staff';
                $actorId = (int) $request->session()->get('market_staff_id');
                $marketStaff = $request->attributes->get('market_staff');

                if (! $marketStaff instanceof MarketStaff || (int) $marketStaff->staff_id !== $actorId) {
                    $marketStaff = MarketStaff::find($actorId);
                }

                if ($marketStaff) {
                    $actorName = $marketStaff->full_name;
                    $actorUsername = $marketStaff->username;
                }
            } elseif (
                $request->attributes->get('audit_actor_type') === 'admin'
                && $request->session()->has('admin_id')
            ) {
                $actorType = 'admin';
                $actorId = (int) $request->session()->get('admin_id');
                $administrator = Administrator::find($actorId);

                if ($administrator) {
                    $actorName = trim(
                        $administrator->first_name.' '.$administrator->last_name
                    );
                    $actorUsername = $administrator->username;
                }
            } elseif ($request->session()->has('super_admin_id')) {
                $actorType = 'super_admin';
                $actorId = (int) $request->session()->get('super_admin_id');
                $superAdmin = SuperAdmin::find($actorId);

                if ($superAdmin) {
                    $actorName = trim(
                        $superAdmin->first_name.' '.$superAdmin->last_name
                    );
                    $actorUsername = $superAdmin->username;
                }
            } elseif ($request->session()->has('admin_id')) {
                $actorType = 'admin';
                $actorId = (int) $request->session()->get('admin_id');
                $administrator = Administrator::find($actorId);

                if ($administrator) {
                    $actorName = trim(
                        $administrator->first_name.' '.$administrator->last_name
                    );
                    $actorUsername = $administrator->username;
                }
            } elseif ($request->session()->has('vendor_id')) {
                $actorType = 'vendor';
                $actorId = (int) $request->session()->get('vendor_id');
                $vendor = Vendor::find($actorId);
                $actorName = $vendor?->full_name;
            } else {
                return;
            }

            $data = [
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'actor_name' => $actorName,
                'action' => $action,
                'module' => $module,
                'description' => $description,
                'affected_record_id' => $affectedRecordId === null
                    ? null
                    : (string) $affectedRecordId,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ];

            if (
                $module === 'Authentication'
                && in_array($action, ['login', 'logout', 'password_changed'], true)
                && in_array($actorType, ['super_admin', 'admin', 'market_staff'], true)
            ) {
                if (Schema::hasColumn('audit_logs', 'username')) {
                    $data['username'] = $actorUsername;
                }

                if (Schema::hasColumn('audit_logs', 'user_agent')) {
                    $data['user_agent'] = self::userAgent($request);
                }
            } elseif (
                $module === 'Administrator Management'
                && $affectedRecordId !== null
                && Schema::hasColumn('audit_logs', 'username')
            ) {
                $data['username'] = Administrator::find($affectedRecordId)?->username;
            }

            AuditLog::create($data);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public static function recordFailedLogin(Request $request, string $accountType): void
    {
        try {
            [$actorType, $label] = match ($accountType) {
                'super_admin' => ['super_admin', 'Super Administrator'],
                'market_administrator' => ['admin', 'Market Administrator'],
                'market_staff' => ['market_staff', 'Market Staff'],
                default => throw new \InvalidArgumentException('Unsupported authentication account type.'),
            };

            if (
                ! Schema::hasColumn('audit_logs', 'username')
                || ! Schema::hasColumn('audit_logs', 'user_agent')
            ) {
                self::reportMissingAuthenticationColumns();

                return;
            }

            $username = Str::limit(trim((string) $request->input('username', '')), 50, '');

            AuditLog::create([
                'actor_type' => $actorType,
                'actor_id' => null,
                'actor_name' => null,
                'username' => $username !== '' ? $username : null,
                'user_agent' => self::userAgent($request),
                'action' => 'failed_login',
                'module' => 'Authentication',
                'description' => "Failed {$label} login attempt.",
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private static function userAgent(Request $request): ?string
    {
        $userAgent = $request->userAgent();

        if (! is_string($userAgent) || $userAgent === '') {
            return null;
        }

        $userAgent = Str::substr($userAgent, 0, 512);
        $userAgent = preg_replace(
            '/\b(password|passphrase|token|access[_-]?token|secret|session[_-]?id|authorization)\b\s*[:=]\s*[^;\s,]+/i',
            '$1=[redacted]',
            $userAgent
        ) ?? '';
        $userAgent = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [redacted]', $userAgent) ?? '';

        return $userAgent !== '' ? $userAgent : null;
    }

    private static function reportMissingAuthenticationColumns(): void
    {
        static $reported = false;

        if ($reported) {
            return;
        }

        $reported = true;
        report(new \RuntimeException(
            'Authentication activity logging requires the audit log security details migration.'
        ));
    }
}
