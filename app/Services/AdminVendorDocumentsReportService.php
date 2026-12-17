<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Vendor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

class AdminVendorDocumentsReportService
{
    private const VERIFIED_DESCRIPTION = 'Set document verification status to Verified.';

    private const REJECTED_DESCRIPTION = 'Set document verification status to Rejected.';

    public function summary(
        CarbonImmutable $from,
        CarbonImmutable $to
    ): array {
        $totalVendors = Vendor::query()->count();
        $statusCounts = $this->groupedCounts('vendor', 'status');
        $activationCounts = DB::table('vendor as vendors')
            ->leftJoin(
                'vendor_accounts as accounts',
                'accounts.vendor_id',
                '=',
                'vendors.vendor_id'
            )
            ->selectRaw(
                "CASE WHEN accounts.vendor_id IS NULL THEN 'Not provisioned' "
                ."WHEN accounts.email_verified_at IS NULL THEN 'Awaiting email verification' "
                ."ELSE 'Email verified' END as label, COUNT(*) as total"
            )
            ->groupBy('label')
            ->get()
            ->map(fn ($row): array => [
                'label' => $row->label,
                'total' => (int) $row->total,
            ])
            ->all();

        $documentStatuses = $this->groupedCounts('vendor_document', 'verification_status');
        $documentTypes = collect(config('vendor_documents.required', []))
            ->merge(DB::table('vendor_document')->distinct()->pluck('document_type'))
            ->filter(fn ($type): bool => is_string($type) && trim($type) !== '')
            ->unique()
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
        $documentTypeCounts = DB::table('vendor_document')
            ->select('document_type', 'verification_status')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('document_type', 'verification_status')
            ->get()
            ->groupBy('document_type')
            ->map(fn ($rows): array => $this->statusBreakdown(
                $rows->map(fn ($row): array => [
                    'label' => $row->verification_status ?: 'Not recorded',
                    'total' => (int) $row->total,
                ])->all()
            ))
            ->all();

        $registrationRequests = [
            'self_registration' => $this->statusBreakdown(
                $this->groupedCounts('vendor_self_registration_requests', 'status')
            ),
            'staff_submitted_registration' => $this->statusBreakdown(
                $this->groupedCounts(
                    'vendor_approval_requests',
                    'status',
                    'request_type',
                    'registration'
                )
            ),
        ];
        $reviewActivity = $this->reviewActivity($from, $to);
        $documentCompletion = $this->groupedCounts('vendor_document', 'document_status');

        return [
            'metrics' => [
                'total_vendors' => $totalVendors,
                'new_vendors' => Vendor::query()
                    ->whereBetween('created_at', [$from, $to])
                    ->count(),
                'active_vendors' => $this->countForLabel($statusCounts, 'Active'),
                'pending_vendors' => $this->countForLabel($statusCounts, 'Pending'),
                'inactive_vendors' => $this->countForLabel($statusCounts, 'Inactive'),
                'documents_total' => array_sum(array_column($documentStatuses, 'total')),
                'documents_pending' => $this->countForLabel($documentStatuses, 'Pending'),
                'documents_verified' => $this->countForLabel($documentStatuses, 'Verified'),
                'documents_rejected' => $this->countForLabel($documentStatuses, 'Rejected'),
                'vendors_missing_required_documents' => $this->countVendorsMissingRequiredDocuments(),
                'documents_reviewed' => $reviewActivity['documents_reviewed'],
                'review_events' => $reviewActivity['review_events'],
                'approved_review_events' => $reviewActivity['approved_events'],
                'rejected_review_events' => $reviewActivity['rejected_events'],
                'pending_document_backlog' => $this->countForLabel(
                    $documentStatuses,
                    'Pending'
                ),
            ],
            'vendor_statuses' => $this->statusBreakdown($statusCounts, $totalVendors),
            'activation_statuses' => $this->statusBreakdown(
                $activationCounts,
                $totalVendors
            ),
            'registration_requests' => $registrationRequests,
            'document_statuses' => $this->statusBreakdown(
                $documentStatuses,
                array_sum(array_column($documentStatuses, 'total'))
            ),
            'document_completion' => $this->statusBreakdown(
                $documentCompletion,
                array_sum(array_column($documentCompletion, 'total'))
            ),
            'document_types' => $documentTypes,
            'documents_by_type' => $documentTypeCounts,
            'reviewers' => $reviewActivity['reviewers'],
            'review_outcomes_by_type' => $reviewActivity['by_type'],
            'trends' => $this->trends($from, $to),
            'required_document_count' => count(config('vendor_documents.required', [])),
        ];
    }

    public function vendorDirectoryQuery(
        array $filters,
        CarbonImmutable $from,
        CarbonImmutable $to
    ): Builder {
        $query = Vendor::query()
            ->select([
                'vendor_id',
                'staff_id',
                'first_name',
                'middle_name',
                'last_name',
                'business_name',
                'business_type',
                'status',
                'created_at',
            ])
            ->with([
                'staff:staff_id,first_name,last_name',
                'account:vendor_id,email_verified_at',
                'currentReservation:reservation_id,vendor_id,reservation_status',
                'currentReservation.stalls:stall_id,stall_number',
                'documents' => fn (Relation $documents) => $documents
                    ->select([
                        'document_id',
                        'vendor_id',
                        'document_type',
                        'verification_status',
                        'file_path',
                    ])
                    ->orderByDesc('document_id'),
            ])
            ->whereBetween('created_at', [$from, $to]);

        if (filled($filters['vendor_status'] ?? null)) {
            $query->where('status', $filters['vendor_status']);
        }

        if (filled($filters['document_status'] ?? null)) {
            if ($filters['document_status'] === 'none') {
                $query->whereDoesntHave('documents');
            } else {
                $query->whereHas(
                    'documents',
                    fn (Builder $documents) => $documents->where(
                        'verification_status',
                        $filters['document_status']
                    )
                );
            }
        }

        if (filled($filters['staff_id'] ?? null)) {
            $query->where('staff_id', $filters['staff_id']);
        }

        if (filled($filters['search'] ?? null)) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery
                    ->where('first_name', 'like', $search)
                    ->orWhere('middle_name', 'like', $search)
                    ->orWhere('last_name', 'like', $search)
                    ->orWhere('business_name', 'like', $search);
            });
        }

        $direction = $filters['direction'] ?? 'asc';
        match ($filters['sort'] ?? 'registered_at') {
            'vendor_name' => $query
                ->orderBy('first_name', $direction)
                ->orderBy('last_name', $direction),
            'business_name' => $query->orderBy('business_name', $direction),
            'vendor_status' => $query->orderBy('status', $direction),
            default => $query->orderBy('created_at', $direction),
        };

        return $query->orderBy('vendor_id');
    }

    public function presentVendor(Vendor $vendor): array
    {
        $requiredTypes = config('vendor_documents.required', []);
        $missingDocuments = $vendor->missingRequiredDocuments();
        $reservation = $vendor->currentReservation;

        return [
            'vendor_id' => (int) $vendor->vendor_id,
            'code' => $vendor->code,
            'name' => $vendor->full_name,
            'business_name' => $vendor->business_name ?: 'Not recorded',
            'business_type' => $vendor->business_type ?: 'Not recorded',
            'registered_at' => $vendor->created_at?->format('M j, Y'),
            'status' => $vendor->status ?: 'Not recorded',
            'activation_status' => $vendor->account === null
                ? 'Not provisioned'
                : ($vendor->account->email_verified_at
                    ? 'Email verified'
                    : 'Awaiting email verification'),
            'document_progress' => count($requiredTypes) === 0
                ? 'No required types configured'
                : (count($requiredTypes) - count($missingDocuments))
                    .' of '.count($requiredTypes).' required documents verified',
            'document_status' => $missingDocuments === []
                ? 'Requirements verified'
                : 'Requirements incomplete',
            'assigned_staff' => $vendor->staff?->full_name ?: 'Unassigned',
            'reservation_summary' => $reservation
                ? $reservation->code.' — '.$reservation->reservation_status
                    .' — '.($reservation->stalls->pluck('stall_number')->implode(', ') ?: 'No stalls linked')
                : 'No current or pending reservation',
        ];
    }

    private function reviewActivity(
        CarbonImmutable $from,
        CarbonImmutable $to
    ): array {
        $query = AuditLog::query()
            ->where('module', 'Documents')
            ->where('action', 'document_verification_updated')
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('description', [
                self::VERIFIED_DESCRIPTION,
                self::REJECTED_DESCRIPTION,
            ]);

        $reviewers = [];
        $byType = [];
        $documentIds = [];
        $reviewEvents = 0;
        $approvedEvents = 0;
        $rejectedEvents = 0;

        (clone $query)
            ->select([
                'audit_id',
                'actor_type',
                'actor_id',
                'actor_name',
                'description',
                'affected_record_id',
            ])
            ->orderBy('audit_id')
            ->chunkById(500, function ($logs) use (
                &$reviewers,
                &$byType,
                &$documentIds,
                &$reviewEvents,
                &$approvedEvents,
                &$rejectedEvents
            ): void {
                $ids = $logs->pluck('affected_record_id')
                    ->filter(fn ($id): bool => is_string($id) && ctype_digit($id))
                    ->map(fn ($id): int => (int) $id)
                    ->unique()
                    ->values();
                $types = $ids->isEmpty()
                    ? collect()
                    : DB::table('vendor_document')
                        ->whereIn('document_id', $ids)
                        ->pluck('document_type', 'document_id');

                foreach ($logs as $log) {
                    $reviewEvents++;
                    $approved = $log->description === self::VERIFIED_DESCRIPTION;
                    $approved ? $approvedEvents++ : $rejectedEvents++;

                    if (is_string($log->affected_record_id) && ctype_digit($log->affected_record_id)) {
                        $documentIds[$log->affected_record_id] = true;
                    }

                    $actorType = $log->actor_type ?: 'unknown';
                    $actorId = $log->actor_id === null ? null : (int) $log->actor_id;
                    $actorName = trim((string) $log->actor_name);
                    $actorKey = $actorType.'|'.($actorId ?? mb_strtolower($actorName ?: 'unknown'));
                    $reviewers[$actorKey] ??= [
                        'name' => $actorName !== ''
                            ? $actorName
                            : ucfirst(str_replace('_', ' ', $actorType))
                                .($actorId === null ? '' : ' #'.$actorId),
                        'type' => $actorType,
                        'events' => 0,
                        'approved' => 0,
                        'rejected' => 0,
                    ];
                    $reviewers[$actorKey]['events']++;
                    $reviewers[$actorKey][$approved ? 'approved' : 'rejected']++;

                    $documentType = $types->get((int) $log->affected_record_id);
                    if ($documentType !== null) {
                        $byType[$documentType] ??= [
                            'approved' => 0,
                            'rejected' => 0,
                        ];
                        $byType[$documentType][$approved ? 'approved' : 'rejected']++;
                    }
                }
            }, 'audit_id', 'audit_id');

        return [
            'documents_reviewed' => count($documentIds),
            'review_events' => $reviewEvents,
            'approved_events' => $approvedEvents,
            'rejected_events' => $rejectedEvents,
            'reviewers' => collect($reviewers)
                ->sortByDesc('events')
                ->values()
                ->all(),
            'by_type' => $byType,
        ];
    }

    private function trends(
        CarbonImmutable $from,
        CarbonImmutable $to
    ): array {
        $unit = $from->diffInDays($to) > 93 ? 'month' : 'day';
        $buckets = [];
        $cursor = $unit === 'month' ? $from->startOfMonth() : $from->startOfDay();
        $lastBucket = $unit === 'month' ? $to->startOfMonth() : $to->startOfDay();

        while ($cursor->lessThanOrEqualTo($lastBucket)) {
            $key = $unit === 'month'
                ? $cursor->format('Y-m')
                : $cursor->format('Y-m-d');
            $buckets[$key] = [
                'period' => $unit === 'month'
                    ? $cursor->format('M Y')
                    : $cursor->format('M j, Y'),
                'vendor_records_created' => 0,
                'self_registration_requests' => 0,
                'staff_registration_requests' => 0,
                'document_submissions' => 0,
            ];
            $cursor = $unit === 'month'
                ? $cursor->addMonth()
                : $cursor->addDay();
        }

        $this->addTrendSeries(
            DB::table('vendor')
                ->whereBetween('created_at', [$from, $to])
                ->orderBy('created_at')
                ->cursor(),
            'created_at',
            'vendor_records_created',
            $unit,
            $buckets
        );
        $this->addTrendSeries(
            DB::table('vendor_self_registration_requests')
                ->whereBetween('submitted_at', [$from, $to])
                ->orderBy('submitted_at')
                ->cursor(),
            'submitted_at',
            'self_registration_requests',
            $unit,
            $buckets
        );
        $this->addTrendSeries(
            DB::table('vendor_approval_requests')
                ->where('request_type', 'registration')
                ->whereBetween('submitted_at', [$from, $to])
                ->orderBy('submitted_at')
                ->cursor(),
            'submitted_at',
            'staff_registration_requests',
            $unit,
            $buckets
        );
        $this->addTrendSeries(
            DB::table('vendor_document')
                ->whereBetween('submission_date', [
                    $from->toDateString(),
                    $to->toDateString(),
                ])
                ->orderBy('submission_date')
                ->cursor(),
            'submission_date',
            'document_submissions',
            $unit,
            $buckets
        );

        return [
            'unit' => $unit,
            'rows' => array_values($buckets),
        ];
    }

    private function addTrendSeries(
        iterable $rows,
        string $dateColumn,
        string $series,
        string $unit,
        array &$buckets
    ): void {
        $timezone = config('app.timezone', 'Asia/Manila');

        foreach ($rows as $row) {
            $dateValue = $row->{$dateColumn} ?? null;
            if (! is_string($dateValue) || $dateValue === '') {
                continue;
            }

            $date = CarbonImmutable::parse($dateValue, $timezone);
            $key = $unit === 'month'
                ? $date->format('Y-m')
                : $date->format('Y-m-d');

            if (isset($buckets[$key])) {
                $buckets[$key][$series]++;
            }
        }
    }

    private function countVendorsMissingRequiredDocuments(): int
    {
        if (config('vendor_documents.required', []) === []) {
            return 0;
        }

        $missingCount = 0;
        Vendor::query()
            ->with([
                'documents' => fn (Relation $documents) => $documents
                    ->select([
                        'document_id',
                        'vendor_id',
                        'document_type',
                        'verification_status',
                        'file_path',
                    ])
                    ->orderByDesc('document_id'),
            ])
            ->orderBy('vendor_id')
            ->chunkById(200, function ($vendors) use (&$missingCount): void {
                foreach ($vendors as $vendor) {
                    if ($vendor->missingRequiredDocuments() !== []) {
                        $missingCount++;
                    }
                }
            }, 'vendor_id');

        return $missingCount;
    }

    private function groupedCounts(
        string $table,
        string $column,
        ?string $filterColumn = null,
        ?string $filterValue = null
    ): array {
        $query = DB::table($table)
            ->select($column)
            ->selectRaw('COUNT(*) as total')
            ->groupBy($column);

        if ($filterColumn !== null) {
            $query->where($filterColumn, $filterValue);
        }

        return $query->get()
            ->map(fn ($row): array => [
                'label' => $row->{$column} ?: 'Not recorded',
                'total' => (int) $row->total,
            ])
            ->all();
    }

    private function statusBreakdown(array $rows, ?int $denominator = null): array
    {
        $denominator ??= array_sum(array_column($rows, 'total'));

        return collect($rows)
            ->map(fn (array $row): array => [
                'label' => $row['label'],
                'total' => (int) $row['total'],
                'percentage' => $denominator > 0
                    ? round($row['total'] / $denominator * 100, 1)
                    : 0.0,
            ])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    private function countForLabel(array $rows, string $label): int
    {
        foreach ($rows as $row) {
            if ($row['label'] === $label) {
                return (int) $row['total'];
            }
        }

        return 0;
    }
}
