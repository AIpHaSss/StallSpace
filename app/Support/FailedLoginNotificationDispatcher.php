<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\SuperAdmin;
use App\Notifications\PortalDatabaseNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class FailedLoginNotificationDispatcher
{
    private const THRESHOLD = 5;

    private const WINDOW_MINUTES = 15;

    public function __construct(
        private readonly PortalNotificationService $notifications
    ) {}

    public function notifyIfThresholdReached(Request $request, string $accountType): void
    {
        try {
            [$actorType, $label] = match ($accountType) {
                'market_administrator' => ['admin', 'Market Administrator'],
                'super_admin' => ['super_admin', 'Super Admin'],
                default => throw new \InvalidArgumentException('Unsupported login account type.'),
            };

            if (
                ! Schema::hasColumn('audit_logs', 'username')
                || ! Schema::hasColumn('audit_logs', 'user_agent')
            ) {
                return;
            }

            $username = Str::limit(
                trim((string) $request->input('username', '')),
                50,
                ''
            );
            $ipAddress = $request->ip();
            $windowStart = now()->subMinutes(self::WINDOW_MINUTES);
            $attempts = AuditLog::query()
                ->where('actor_type', $actorType)
                ->where('action', 'failed_login')
                ->where('module', 'Authentication')
                ->where('created_at', '>=', $windowStart)
                ->when(
                    $username === '',
                    fn ($query) => $query->whereNull('username'),
                    fn ($query) => $query->where('username', $username)
                )
                ->when(
                    $ipAddress === null,
                    fn ($query) => $query->whereNull('ip_address'),
                    fn ($query) => $query->where('ip_address', $ipAddress)
                )
                ->count();

            if ($attempts !== self::THRESHOLD) {
                return;
            }

            $fingerprint = hash_hmac(
                'sha256',
                $actorType.'|'.strtolower($username).'|'.(string) $ipAddress,
                (string) config('app.key')
            );
            $alreadyNotified = DB::table('notifications')
                ->where('notifiable_type', SuperAdmin::class)
                ->where('type', PortalDatabaseNotification::class)
                ->where('data->related_record_type', 'failed_login_threshold')
                ->where('data->related_record_id', $fingerprint)
                ->where('created_at', '>=', $windowStart)
                ->exists();

            if ($alreadyNotified) {
                return;
            }

            $this->notifications->sendToActiveSuperAdministratorsAfterCommitSafely(
                category: 'security.failed_login_threshold',
                title: "Repeated failed {$label} logins",
                message: "At least five failed {$label} login attempts from the same login source were recorded within 15 minutes. Review the Security Center.",
                relatedRecordType: 'failed_login_threshold',
                relatedRecordId: $fingerprint,
                destinationRoute: 'super-admin.security-center',
                displayReference: 'Repeated login failures',
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
