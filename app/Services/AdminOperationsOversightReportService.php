<?php

namespace App\Services;

use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AdminOperationsOversightReportService
{
    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $eventsAvailable = Schema::hasTable('audit_logs');
        $eventQuery = $eventsAvailable
            ? AuditLog::query()->whereBetween('created_at', [$from, $to])
            : null;

        $notificationAvailable = Schema::hasTable('rental_notification_deliveries');
        $adminEmailAvailable = Schema::hasTable('rental_admin_email_deliveries');
        $scheduledAvailable = Schema::hasTable('scheduled_task_runs');

        $notificationsGenerated = 0;
        $notificationsAttempted = 0;
        $notificationsDelivered = 0;
        $notificationsFailed = 0;
        if ($notificationAvailable) {
            $notificationsGenerated = DB::table('rental_notification_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->count();
            $notificationsAttempted = DB::table('rental_notification_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->where('email_attempts', '>', 0)
                ->count();
            $notificationsDelivered = DB::table('rental_notification_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->where('email_status', 'sent')
                ->whereNotNull('email_sent_at')
                ->count();
            $notificationsFailed = DB::table('rental_notification_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->where('email_status', 'failed')
                ->count();
        }
        if ($adminEmailAvailable) {
            $notificationsGenerated += DB::table('rental_admin_email_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->count();
            $notificationsAttempted += DB::table('rental_admin_email_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->where('email_attempts', '>', 0)
                ->count();
            $notificationsDelivered += DB::table('rental_admin_email_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->where('email_status', 'sent')
                ->whereNotNull('email_sent_at')
                ->count();
            $notificationsFailed += DB::table('rental_admin_email_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->where('email_status', 'failed')
                ->count();
        }

        $scheduled = ['runs' => 0, 'success' => 0, 'failure' => 0, 'skipped' => 0, 'abandoned' => 0];
        if ($scheduledAvailable) {
            $scheduled['runs'] = DB::table('scheduled_task_runs')
                ->whereBetween('scheduled_for', [$from, $to])
                ->count();
            foreach (['success', 'failure', 'skipped', 'abandoned'] as $outcome) {
                $scheduled[$outcome] = DB::table('scheduled_task_runs')
                    ->whereBetween('scheduled_for', [$from, $to])
                    ->where('outcome', $outcome)
                    ->count();
            }
        }

        $moduleCounts = $eventsAvailable
            ? (clone $eventQuery)
                ->selectRaw('module, COUNT(*) as total')
                ->whereNotNull('module')
                ->groupBy('module')
                ->orderByDesc('total')
                ->limit(8)
                ->get()
                ->map(fn ($row): array => [
                    'module' => (string) $row->module,
                    'total' => (int) $row->total,
                ])
                ->all()
            : [];

        return [
            'metrics' => [
                'recorded_events' => $eventQuery ? (clone $eventQuery)->count() : 0,
                'market_staff_events' => $eventQuery ? (clone $eventQuery)->where('actor_type', 'market_staff')->count() : 0,
                'market_admin_events' => $eventQuery ? (clone $eventQuery)->where('actor_type', 'admin')->count() : 0,
                'reservation_events' => $eventQuery ? (clone $eventQuery)->whereIn('module', ['Reservations', 'Reservation Requests'])->count() : 0,
                'vendor_events' => $eventQuery ? (clone $eventQuery)->whereIn('module', ['Vendors', 'Vendor Documents', 'Vendor Registration'])->count() : 0,
                'payment_events' => $eventQuery ? (clone $eventQuery)->whereIn('module', ['Payments', 'Rental Payment', 'Additional Rental Charges'])->count() : 0,
                'document_events' => $eventQuery ? (clone $eventQuery)->whereIn('module', ['Vendor Documents', 'Documents'])->count() : 0,
                'administrative_decisions' => $eventQuery ? (clone $eventQuery)->whereIn('module', ['Reservations', 'Vendor Approval', 'Stalls', 'Administrator Management', 'Backup Management'])->count() : 0,
                'notifications_generated' => $notificationsGenerated,
                'notifications_attempted' => $notificationsAttempted,
                'notifications_delivered' => $notificationsDelivered,
                'notifications_failed' => $notificationsFailed,
                'scheduled_task_runs' => $scheduled['runs'],
                'scheduled_successes' => $scheduled['success'],
                'scheduled_failures' => $scheduled['failure'],
            ],
            'module_counts' => $moduleCounts,
            'audit_available' => $eventsAvailable,
            'notification_ledger_available' => $notificationAvailable || $adminEmailAvailable,
            'scheduled_runs_available' => $scheduledAvailable,
        ];
    }

    public function directoryQuery(array $filters, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        if (! Schema::hasTable('audit_logs')) {
            return AuditLog::query()->whereRaw('1 = 0');
        }

        $query = AuditLog::query()->whereBetween('created_at', [$from, $to]);

        if (filled($filters['actor_type'] ?? null)) {
            $query->where('actor_type', $filters['actor_type']);
        }
        if (filled($filters['module'] ?? null)) {
            $query->where('module', $filters['module']);
        }
        if (filled($filters['action'] ?? null)) {
            $query->where('action', $filters['action']);
        }
        if (filled($filters['record_reference'] ?? null)) {
            $query->where(
                'affected_record_id',
                'like',
                '%'.trim((string) $filters['record_reference']).'%'
            );
        }
        if (filled($filters['search'] ?? null)) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery
                    ->where('actor_name', 'like', $search)
                    ->orWhere('action', 'like', $search)
                    ->orWhere('module', 'like', $search)
                    ->orWhere('description', 'like', $search)
                    ->orWhere('affected_record_id', 'like', $search);
            });
        }

        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';
        $allowlist = ['created_at', 'audit_id', 'actor_type', 'action', 'module'];
        if (! in_array($sort, $allowlist, true)) {
            $sort = 'created_at';
        }

        return $query
            ->orderBy($sort, $direction)
            ->when($sort !== 'audit_id', fn (Builder $builder) =>
                $builder->orderByDesc('audit_id')
            );
    }

    public function staffActivity(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('audit_logs')) {
            return [];
        }

        return AuditLog::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('actor_type', 'market_staff')
            ->selectRaw(
                'actor_id, actor_name, COUNT(*) as action_count, '
                ."COALESCE(SUM(CASE WHEN module LIKE '%Reservation%' THEN 1 ELSE 0 END), 0) as reservation_actions, "
                ."COALESCE(SUM(CASE WHEN module LIKE '%Vendor%' THEN 1 ELSE 0 END), 0) as vendor_actions, "
                ."COALESCE(SUM(CASE WHEN module LIKE '%Payment%' THEN 1 ELSE 0 END), 0) as payment_actions, "
                ."COALESCE(SUM(CASE WHEN module LIKE '%Stall%' THEN 1 ELSE 0 END), 0) as stall_actions"
            )
            ->groupBy('actor_id', 'actor_name')
            ->orderByDesc('action_count')
            ->get()
            ->map(fn ($row): array => [
                'staff_id' => $row->actor_id !== null ? (int) $row->actor_id : null,
                'name' => $row->actor_name ?: 'Not recorded',
                'actions' => (int) $row->action_count,
                'reservation_actions' => (int) $row->reservation_actions,
                'vendor_actions' => (int) $row->vendor_actions,
                'payment_actions' => (int) $row->payment_actions,
                'stall_actions' => (int) $row->stall_actions,
            ])
            ->all();
    }

    public function administrativeActivity(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('audit_logs')) {
            return [];
        }

        return AuditLog::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('actor_type', 'admin')
            ->whereIn('module', [
                'Reservations',
                'Reservation Requests',
                'Vendor Approval',
                'Vendors',
                'Stalls',
                'Administrator Management',
                'Market Staff',
                'Contract',
                'Backup Management',
            ])
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map(fn (AuditLog $log): array => $this->presentAudit($log))
            ->all();
    }

    public function notificationActivity(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        if (Schema::hasTable('rental_notification_deliveries')) {
            DB::table('rental_notification_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->orderByDesc('created_at')
                ->limit(25)
                ->get()
                ->each(function ($row) use (&$rows): void {
                    $rows[] = [
                        'type' => (string) ($row->event_type ?? 'Notification'),
                        'category' => 'Vendor inbox / email',
                        'status' => (string) $row->email_status,
                        'attempts' => (int) $row->email_attempts,
                        'created_at' => $row->created_at,
                        'sent_at' => $row->email_sent_at,
                    ];
                });
        }
        if (Schema::hasTable('rental_admin_email_deliveries')) {
            DB::table('rental_admin_email_deliveries')
                ->whereBetween('created_at', [$from, $to])
                ->orderByDesc('created_at')
                ->limit(25)
                ->get()
                ->each(function ($row) use (&$rows): void {
                    $rows[] = [
                        'type' => 'Fully-paid payment notice',
                        'category' => 'Administrator email',
                        'status' => (string) $row->email_status,
                        'attempts' => (int) $row->email_attempts,
                        'created_at' => $row->created_at,
                        'sent_at' => $row->email_sent_at,
                    ];
                });
        }

        usort($rows, fn (array $a, array $b): int =>
            strcmp((string) $b['created_at'], (string) $a['created_at'])
        );

        return array_slice($rows, 0, 25);
    }

    public function systemActivity(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('scheduled_task_runs')) {
            return [];
        }

        return DB::table('scheduled_task_runs')
            ->whereBetween('scheduled_for', [$from, $to])
            ->orderByDesc('scheduled_for')
            ->limit(25)
            ->get()
            ->map(fn ($row): array => [
                'task_key' => (string) $row->task_key,
                'scheduled_for' => $row->scheduled_for,
                'started_at' => $row->started_at,
                'completed_at' => $row->completed_at,
                'outcome' => (string) $row->outcome,
                'exit_code' => $row->exit_code,
                'error_summary' => $row->error_summary,
            ])
            ->all();
    }

    public function filterOptions(): array
    {
        if (! Schema::hasTable('audit_logs')) {
            return ['actor_types' => [], 'modules' => [], 'actions' => []];
        }

        return [
            'actor_types' => AuditLog::query()
                ->whereNotNull('actor_type')
                ->distinct()
                ->orderBy('actor_type')
                ->pluck('actor_type')
                ->all(),
            'modules' => AuditLog::query()
                ->whereNotNull('module')
                ->distinct()
                ->orderBy('module')
                ->pluck('module')
                ->all(),
            'actions' => AuditLog::query()
                ->whereNotNull('action')
                ->distinct()
                ->orderBy('action')
                ->pluck('action')
                ->all(),
        ];
    }

    public function presentAudit(AuditLog $log): array
    {
        return [
            'audit_id' => (int) $log->audit_id,
            'created_at' => $log->created_at,
            'actor_type' => $this->actorLabel((string) $log->actor_type),
            'actor_name' => $this->safeText($log->actor_name) ?: 'Not recorded',
            'action' => Str::headline((string) $log->action),
            'module' => $this->safeText($log->module) ?: 'Not recorded',
            'affected_record_id' => $this->safeText($log->affected_record_id),
            'description' => $this->safeText($log->description) ?: 'Not recorded',
        ];
    }

    private function actorLabel(string $actorType): string
    {
        return match ($actorType) {
            'super_admin' => 'Super Admin',
            'admin' => 'Market Admin',
            'market_staff' => 'Market Staff',
            'vendor' => 'Vendor',
            'system' => 'System',
            default => Str::headline($actorType),
        };
    }

    private function safeText(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $value = preg_replace(
            '/\b(password(?:_hash)?|passphrase|access[_-]?token|token|secret|session[_-]?id|authorization)\b\s*[:=]\s*[^;\s,]+/i',
            '$1=[redacted]',
            $value
        ) ?? '';

        return preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [redacted]', $value) ?? '';
    }
}
