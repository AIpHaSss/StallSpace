<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ActivityLogController extends Controller
{
    public function index(Request $request): View
    {
        $hasUsername = Schema::hasColumn('audit_logs', 'username');
        $hasUserAgent = Schema::hasColumn('audit_logs', 'user_agent');
        $actorTypes = AuditLog::query()
            ->whereNotNull('actor_type')
            ->distinct()
            ->orderBy('actor_type')
            ->pluck('actor_type')
            ->all();
        $modules = AuditLog::query()
            ->whereNotNull('module')
            ->distinct()
            ->orderBy('module')
            ->pluck('module')
            ->all();
        $actions = AuditLog::query()
            ->whereNotNull('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action')
            ->all();

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'record_id' => ['nullable', 'string', 'max:100'],
            'actor_type' => ['nullable', 'string', Rule::in($actorTypes)],
            'module' => ['nullable', 'string', Rule::in($modules)],
            'action' => ['nullable', 'string', Rule::in($actions)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
        $hasFilters = collect($filters)->contains(
            fn ($value): bool => $value !== null && $value !== ''
        );

        $columns = $this->columns($hasUsername, $hasUserAgent);
        $activities = $this->applyFilters(AuditLog::query(), $filters, $hasUsername)
            ->select($columns)
            ->orderByDesc('created_at')
            ->orderByDesc('audit_id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (AuditLog $activity): array => $this->present($activity));

        $today = now()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $recentSince = now()->subDays(7);

        $mostActiveModules = AuditLog::query()
            ->selectRaw('module, COUNT(*) AS activity_count')
            ->whereNotNull('module')
            ->groupBy('module')
            ->orderByDesc('activity_count')
            ->orderBy('module')
            ->limit(5)
            ->get();

        return view('super-admin.activity-logs.index', [
            'activities' => $activities,
            'filters' => $filters,
            'hasFilters' => $hasFilters,
            'usernameAvailable' => $hasUsername,
            'userAgentAvailable' => $hasUserAgent,
            'actorTypes' => collect($actorTypes)->map(fn (string $type): array => [
                'value' => $type,
                'label' => $this->actorTypeLabel($type),
            ]),
            'modules' => $modules,
            'moduleCount' => count($modules),
            'actions' => collect($actions)->map(fn (string $action): array => [
                'value' => $action,
                'label' => Str::headline($action),
            ]),
            'summaries' => [
                'total' => AuditLog::query()->count(),
                'today' => AuditLog::query()
                    ->where('created_at', '>=', $today)
                    ->where('created_at', '<', $tomorrow)
                    ->count(),
                'recent' => AuditLog::query()
                    ->where('created_at', '>=', $recentSince)
                    ->count(),
            ],
            'mostActiveModules' => $mostActiveModules,
        ]);
    }

    public function show(int $auditId): View
    {
        $hasUsername = Schema::hasColumn('audit_logs', 'username');
        $hasUserAgent = Schema::hasColumn('audit_logs', 'user_agent');
        $activity = AuditLog::query()
            ->select($this->columns($hasUsername, $hasUserAgent))
            ->findOrFail($auditId);

        return view('super-admin.activity-logs.show', [
            'activity' => $activity,
            'actorType' => $this->actorTypeLabel((string) $activity->actor_type),
            'actorName' => $this->safeText($activity->actor_name),
            'username' => $hasUsername ? $this->safeText($activity->username) : null,
            'userAgent' => $hasUserAgent ? $this->safeText($activity->user_agent) : null,
            'description' => $this->safeText($activity->description),
            'affectedRecordId' => $this->safeText($activity->affected_record_id),
        ]);
    }

    private function columns(bool $hasUsername, bool $hasUserAgent): array
    {
        $columns = [
            'audit_id',
            'actor_type',
            'actor_id',
            'actor_name',
            'action',
            'module',
            'description',
            'affected_record_id',
            'ip_address',
            'created_at',
        ];

        if ($hasUsername) {
            $columns[] = 'username';
        }

        if ($hasUserAgent) {
            $columns[] = 'user_agent';
        }

        return $columns;
    }

    private function applyFilters(Builder $query, array $filters, bool $hasUsername): Builder
    {
        if (($filters['search'] ?? '') !== '') {
            $search = '%'.$filters['search'].'%';
            $query->where(function (Builder $actorQuery) use ($search, $hasUsername): void {
                $actorQuery->where('actor_name', 'like', $search);

                if ($hasUsername) {
                    $actorQuery->orWhere('username', 'like', $search);
                }
            });
        }

        if (($filters['record_id'] ?? '') !== '') {
            $query->where('affected_record_id', 'like', '%'.$filters['record_id'].'%');
        }

        foreach (['actor_type', 'module', 'action'] as $column) {
            if (($filters[$column] ?? '') !== '') {
                $query->where($column, $filters[$column]);
            }
        }

        if (($filters['date_from'] ?? '') !== '') {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }

        if (($filters['date_to'] ?? '') !== '') {
            $query->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }

        return $query;
    }

    private function present(AuditLog $activity): array
    {
        return [
            'audit_id' => $activity->audit_id,
            'actor_name' => $this->safeText($activity->actor_name) ?: 'Not recorded',
            'username' => $this->safeText($activity->username),
            'actor_type' => $this->actorTypeLabel((string) $activity->actor_type),
            'module' => $this->safeText($activity->module),
            'action' => Str::headline((string) $activity->action),
            'description' => $this->safeText($activity->description),
            'affected_record_id' => $this->safeText($activity->affected_record_id),
            'created_at' => $activity->created_at,
        ];
    }

    private function actorTypeLabel(string $actorType): string
    {
        return match ($actorType) {
            'super_admin' => 'Super Admin',
            'admin' => 'Market Administrator',
            'vendor' => 'Vendor',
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
        $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [redacted]', $value) ?? '';

        return $value;
    }
}
