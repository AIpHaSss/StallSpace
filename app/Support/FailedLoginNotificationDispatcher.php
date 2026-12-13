<?php

namespace App\Support;

use App\Models\SuperAdmin;
use App\Notifications\PortalDatabaseNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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

            $loginId = Str::upper(trim((string) $request->input('login_id', '')));
            $ipAddress = $request->ip();
            $windowStart = now()->subMinutes(self::WINDOW_MINUTES);
            $fingerprint = hash_hmac(
                'sha256',
                $actorType.'|'.strtolower($loginId).'|'.(string) $ipAddress,
                (string) config('app.key')
            );
            $attemptKey = 'failed-login-notification:'.$fingerprint;
            RateLimiter::hit($attemptKey, self::WINDOW_MINUTES * 60);

            if (RateLimiter::attempts($attemptKey) !== self::THRESHOLD) {
                return;
            }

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
