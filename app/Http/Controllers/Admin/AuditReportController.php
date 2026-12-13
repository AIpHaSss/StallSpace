<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AuditReportController extends Controller
{
    public function index(Request $request)
    {
        $filters = $this->validatedFilters($request);

        return view('admin.audit-reports.index', [
            'auditLogs' => $this->filteredLogs($filters)
                ->orderByDesc('created_at')
                ->orderByDesc('audit_id')
                ->paginate(25)
                ->withQueryString(),
            'modules' => AuditLog::query()
                ->select('module')
                ->distinct()
                ->orderBy('module')
                ->pluck('module'),
            'actions' => AuditLog::query()
                ->select('action')
                ->distinct()
                ->orderBy('action')
                ->pluck('action'),
            'filters' => $filters,
        ]);
    }

    public function export(Request $request)
    {
        $filters = $this->validatedFilters($request);
        $logs = $this->filteredLogs($filters)
            ->orderByDesc('created_at')
            ->orderByDesc('audit_id');

        return response()->streamDownload(function () use ($logs) {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                throw new \RuntimeException('Unable to open the CSV output stream.');
            }

            fputcsv($output, [
                'Timestamp',
                'Actor Type',
                'Actor ID',
                'Actor Name',
                'Action',
                'Module',
                'Description',
                'Affected Record ID',
                'IP Address',
            ], ',', '"', '');

            foreach ($logs->cursor() as $log) {
                fputcsv($output, array_map($this->safeCsvCell(...), [
                    $log->created_at?->toDateTimeString(),
                    $log->actor_type,
                    $log->actor_id === null ? '' : (string) $log->actor_id,
                    $log->actor_name,
                    $log->action,
                    $log->module,
                    $log->description,
                    $log->affected_record_id,
                    $log->ip_address,
                ]), ',', '"', '');
            }

            fclose($output);
        }, 'audit-reports.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'actor' => ['nullable', Rule::in(['admin', 'vendor'])],
            'module' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);
    }

    private function filteredLogs(array $filters): Builder
    {
        $query = AuditLog::query();

        if (!empty($filters['actor'])) {
            $query->where('actor_type', $filters['actor']);
        }

        if (!empty($filters['module'])) {
            $query->where('module', $filters['module']);
        }

        if (!empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        if (!empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if (!empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        if (!empty($filters['q'])) {
            $search = '%' . $filters['q'] . '%';
            $query->where(function (Builder $searchQuery) use ($search) {
                $searchQuery->where('actor_name', 'like', $search)
                    ->orWhere('actor_type', 'like', $search)
                    ->orWhere('actor_id', 'like', $search)
                    ->orWhere('action', 'like', $search)
                    ->orWhere('module', 'like', $search)
                    ->orWhere('description', 'like', $search)
                    ->orWhere('affected_record_id', 'like', $search)
                    ->orWhere('ip_address', 'like', $search);
            });
        }

        return $query;
    }

    private function safeCsvCell(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value)
            ? "'" . $value
            : $value;
    }
}
