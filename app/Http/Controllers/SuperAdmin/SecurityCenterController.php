<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SecurityCenterController extends Controller
{
    private const SECURITY_ACTIONS = [
        'login',
        'failed_login',
        'logout',
        'created',
        'updated',
        'activated',
        'deactivated',
        'password_reset',
    ];

    private const LOG_COLUMNS = [
        'audit_id',
        'actor_type',
        'actor_id',
        'actor_name',
        'username',
        'action',
        'module',
        'description',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'username' => ['nullable', 'string', 'max:50'],
            'account_type' => ['nullable', Rule::in(['super_admin', 'market_administrator'])],
            'event_type' => ['nullable', Rule::in(self::SECURITY_ACTIONS)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $trackingAvailable = Schema::hasTable('audit_logs')
            && Schema::hasColumn('audit_logs', 'username')
            && Schema::hasColumn('audit_logs', 'user_agent');

        if (! $trackingAvailable) {
            $emptyPaginator = fn (string $pageName) => new LengthAwarePaginator(
                [],
                0,
                10,
                LengthAwarePaginator::resolveCurrentPage($pageName),
                [
                    'path' => $request->url(),
                    'pageName' => $pageName,
                    'query' => $request->query(),
                ]
            );

            return view('super-admin.security-center', [
                'trackingAvailable' => false,
                'migrationNotice' => 'Persistent login tracking is not enabled. Run the pending additive database migration to activate Security Center monitoring.',
                'filters' => $filters,
                'overview' => [
                    'successful_logins' => null,
                    'failed_logins' => null,
                    'recent_logouts' => null,
                    'recent_security_events' => null,
                ],
                'loginActivity' => $emptyPaginator('login_page'),
                'failedAttempts' => $emptyPaginator('failed_page'),
                'securityEvents' => $emptyPaginator('events_page'),
                'repeatedIps' => collect(),
                'repeatedUsernames' => collect(),
            ]);
        }

        $authentication = fn () => AuditLog::query()
            ->where('module', 'Authentication')
            ->whereIn('actor_type', ['super_admin', 'admin']);
        $recentSince = now()->subDays(30);

        $failedQuery = $this->filteredQuery(
            $authentication()->where('action', 'failed_login'),
            $filters
        );

        $loginActivity = $this->filteredQuery(
            $authentication()->whereIn('action', ['login', 'logout']),
            $filters
        )
            ->select(self::LOG_COLUMNS)
            ->orderByDesc('created_at')
            ->orderByDesc('audit_id')
            ->paginate(10, ['*'], 'login_page')
            ->withQueryString()
            ->through(fn (AuditLog $log): array => $this->present($log));

        $failedAttempts = (clone $failedQuery)
            ->select(self::LOG_COLUMNS)
            ->orderByDesc('created_at')
            ->orderByDesc('audit_id')
            ->paginate(10, ['*'], 'failed_page')
            ->withQueryString()
            ->through(fn (AuditLog $log): array => $this->present($log));

        $securityEvents = $this->filteredQuery(
            AuditLog::query()
                ->where(function (Builder $query): void {
                    $query->where(function (Builder $authentication): void {
                        $authentication
                            ->where('module', 'Authentication')
                            ->whereIn('actor_type', ['super_admin', 'admin'])
                            ->whereIn('action', ['login', 'failed_login', 'logout']);
                    })->orWhere(function (Builder $administratorManagement): void {
                        $administratorManagement
                            ->where('module', 'Administrator Management')
                            ->whereIn('action', ['created', 'updated', 'activated', 'deactivated', 'password_reset']);
                    });
                }),
            $filters
        )
            ->select(self::LOG_COLUMNS)
            ->orderByDesc('created_at')
            ->orderByDesc('audit_id')
            ->paginate(10, ['*'], 'events_page')
            ->withQueryString()
            ->through(fn (AuditLog $log): array => $this->present($log));

        $repeatedIps = (clone $failedQuery)
            ->selectRaw('ip_address, COUNT(*) AS attempts, MAX(created_at) AS latest_attempt')
            ->whereNotNull('ip_address')
            ->groupBy('ip_address')
            ->havingRaw('COUNT(*) > 1')
            ->orderByDesc('attempts')
            ->limit(5)
            ->get();

        $repeatedUsernames = (clone $failedQuery)
            ->selectRaw('username, COUNT(*) AS attempts, MAX(created_at) AS latest_attempt')
            ->whereNotNull('username')
            ->groupBy('username')
            ->havingRaw('COUNT(*) > 1')
            ->orderByDesc('attempts')
            ->limit(5)
            ->get();

        return view('super-admin.security-center', [
            'trackingAvailable' => true,
            'migrationNotice' => null,
            'filters' => $filters,
            'overview' => [
                'successful_logins' => $authentication()->where('action', 'login')->count(),
                'failed_logins' => $authentication()->where('action', 'failed_login')->count(),
                'recent_logouts' => $authentication()->where('action', 'logout')
                    ->where('created_at', '>=', $recentSince)
                    ->count(),
                'recent_security_events' => $this->securityEventsQuery()
                    ->where('created_at', '>=', $recentSince)
                    ->count(),
            ],
            'loginActivity' => $loginActivity,
            'failedAttempts' => $failedAttempts,
            'securityEvents' => $securityEvents,
            'repeatedIps' => $repeatedIps,
            'repeatedUsernames' => $repeatedUsernames,
        ]);
    }

    private function securityEventsQuery(): Builder
    {
        return AuditLog::query()
            ->where(function (Builder $query): void {
                $query->where(function (Builder $authentication): void {
                    $authentication
                        ->where('module', 'Authentication')
                        ->whereIn('action', ['login', 'failed_login', 'logout']);
                })->orWhere(function (Builder $administratorManagement): void {
                    $administratorManagement
                        ->where('module', 'Administrator Management')
                        ->whereIn('action', ['created', 'updated', 'activated', 'deactivated', 'password_reset']);
                });
            });
    }

    private function filteredQuery(Builder $query, array $filters): Builder
    {
        if (($filters['username'] ?? '') !== '') {
            $query->where('username', 'like', '%'.$filters['username'].'%');
        }

        if (($filters['account_type'] ?? '') !== '') {
            $query->where(
                'actor_type',
                $filters['account_type'] === 'market_administrator' ? 'admin' : 'super_admin'
            );
        }

        if (($filters['event_type'] ?? '') !== '') {
            $query->where('action', $filters['event_type']);
        }

        if (($filters['date_from'] ?? '') !== '') {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }

        if (($filters['date_to'] ?? '') !== '') {
            $query->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }

        return $query;
    }

    private function present(AuditLog $log): array
    {
        return [
            'account_type' => match ($log->actor_type) {
                'super_admin' => 'Super Admin',
                'admin' => 'Market Administrator',
                default => 'Other',
            },
            'account_id' => $log->actor_id,
            'actor' => $log->actor_name ?: match ($log->actor_type) {
                'super_admin' => 'Super Admin',
                'admin' => 'Market Administrator',
                default => 'Unknown actor',
            },
            'username' => $log->username ?: 'Not captured',
            'event_type' => match ($log->action) {
                'login' => 'Successful Login',
                'failed_login' => 'Failed Login',
                'logout' => 'Logout',
                'activated' => 'Administrator Activated',
                'deactivated' => 'Administrator Deactivated',
                'password_reset' => 'Administrator Password Reset',
                'created' => 'Administrator Account Created',
                'updated' => 'Administrator Profile Updated',
                default => 'Security Event',
            },
            'ip_address' => $log->ip_address ?: 'Unavailable',
            'user_agent' => $log->user_agent ?: 'Unavailable',
            'description' => $log->description,
            'occurred_at' => $log->created_at,
        ];
    }
}
