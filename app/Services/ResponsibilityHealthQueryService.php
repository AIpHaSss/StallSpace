<?php

namespace App\Services;

use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResponsibilityHealthQueryService
{
    public const CATEGORIES = [
        'unassigned' => 'No responsible Staff',
        'inactive_staff' => 'Staff inactive',
        'activation_pending' => 'Staff activation pending',
        'other_staff_status' => 'Unrecognized Staff status',
        'owner_mismatch' => 'Assignment differs from current Stall owner',
        'orphan_staff' => 'Responsible Staff record unavailable',
        'orphan_stall' => 'Stall record unavailable',
        'missing_pivot' => 'Missing expected reservation-stall row',
        'unresolved_stall_source' => 'Reservation Stall source unavailable',
        'invalid_verification' => 'Inconsistent verification attribution',
        'verification_pending' => 'Staff verification pending',
        'verification_rejected' => 'Staff verification rejected',
        'request_integrity' => 'Request workflow inconsistency',
        'stale_dates' => 'Stale Dates — Needs Review',
        'closed_exception' => 'Closed Reservation Exception',
        'historical' => 'Finalized historical assignment',
    ];

    public const SCOPES = [
        'actionable' => 'Actionable assignments',
        'workflow' => 'Verification workflow',
        'stale_dates' => 'Stale Dates — Needs Review',
        'closed' => 'Closed Reservation Exceptions',
        'history' => 'Finalized history',
        'all' => 'All categories',
    ];

    public function __construct(
        private readonly RentalSummaryReviewService $rentalSummaryReview
    ) {}

    public function dashboard(array $filters): array
    {
        $countFilters = $filters;
        unset($countFilters['scope'], $countFilters['issue_category']);
        $counts = $this->dashboardCounts($countFilters);

        $issuesQuery = $this->applyFilters($this->issuesQuery(), $filters);
        $issuesQuery = $this->applyScope(
            $issuesQuery,
            $filters['scope'] ?? 'actionable'
        );
        if (filled($filters['issue_category'] ?? null)) {
            $issuesQuery = $this->applyCategory(
                $issuesQuery,
                $filters['issue_category']
            );
        }
        $issues = $issuesQuery
            ->orderByRaw('CASE WHEN row_scope = ? THEN 0 WHEN row_scope = ? THEN 1 ELSE 2 END', [
                'actionable',
                'closed',
            ])
            ->orderByDesc('is_integrity')
            ->orderBy('parent_id')
            ->orderBy('stall_id')
            ->paginate(25)
            ->withQueryString();

        $issues->getCollection()->transform(
            fn (object $issue): object => $this->decorateIssue($issue)
        );

        return [
            'filters' => $filters,
            'issues' => $issues,
            'counts' => $counts,
            'staffOverview' => $this->staffOverview(),
            'summaryIndicators' => $this->summaryIndicators(),
        ];
    }

    private function dashboardCounts(array $filters): array
    {
        $flagNames = [
            'unassigned' => 'is_unassigned',
            'inactive_staff' => 'is_inactive_staff',
            'activation_pending' => 'is_activation_pending',
            'other_staff_status' => 'is_other_staff_status',
            'owner_mismatch' => 'is_owner_mismatch',
            'orphan_staff' => 'is_orphan_staff',
            'orphan_stall' => 'is_orphan_stall',
            'missing_pivot' => 'is_missing_pivot',
            'invalid_verification' => 'is_invalid_verification',
        ];
        $groupedIssues = $this->applyFilters($this->issuesQuery(), $filters)
            ->selectRaw('source_type, parent_id, stall_id')
            ->selectRaw("MAX(CASE WHEN row_scope = 'actionable' AND is_integrity = 1 AND stall_id IS NOT NULL THEN 1 ELSE 0 END) as is_actionable_assignment")
            ->selectRaw("MAX(CASE WHEN row_scope = 'actionable' AND stall_id IS NULL THEN 1 ELSE 0 END) as is_actionable_parent")
            ->selectRaw("MAX(CASE WHEN row_scope = 'actionable' AND stall_id IS NULL AND issue_type IN ('pending_request_linked', 'empty_pending_request', 'unknown_request_status', 'unknown_request_source') THEN 1 ELSE 0 END) as is_request_integrity")
            ->selectRaw("MAX(CASE WHEN row_scope = 'closed' AND stall_id IS NOT NULL THEN 1 ELSE 0 END) as is_closed_assignment")
            ->selectRaw("MAX(CASE WHEN row_scope = 'history' AND stall_id IS NOT NULL THEN 1 ELSE 0 END) as is_historical_assignment")
            ->selectRaw("MAX(CASE WHEN row_scope = 'stale_dates' THEN 1 ELSE 0 END) as is_stale_request");

        foreach ($flagNames as $alias => $column) {
            $groupedIssues->selectRaw(
                "MAX(CASE WHEN row_scope = 'actionable' AND is_integrity = 1 AND stall_id IS NOT NULL THEN {$column} ELSE 0 END) as {$alias}"
            );
        }

        $groupedIssues->groupBy('source_type', 'parent_id', 'stall_id');
        $aggregate = DB::query()
            ->fromSub($groupedIssues, 'issue_keys')
            ->selectRaw('COALESCE(SUM(is_actionable_assignment), 0) as actionable_assignment_keys')
            ->selectRaw('COALESCE(SUM(is_actionable_parent), 0) as actionable_parent_issues')
            ->selectRaw('COALESCE(SUM(is_request_integrity), 0) as request_integrity')
            ->selectRaw('COALESCE(SUM(is_closed_assignment), 0) as closed_reservation_keys')
            ->selectRaw('COALESCE(SUM(is_historical_assignment), 0) as historical_assignment_keys')
            ->selectRaw('COALESCE(SUM(is_stale_request), 0) as stale_date_requests');

        foreach (array_keys($flagNames) as $alias) {
            $aggregate->selectRaw("COALESCE(SUM({$alias}), 0) as {$alias}");
        }

        $row = $aggregate->first();

        return [
            'actionable_assignment_keys' => (int) $row->actionable_assignment_keys,
            'actionable_parent_issues' => (int) $row->actionable_parent_issues,
            'request_integrity' => (int) $row->request_integrity,
            'unassigned' => (int) $row->unassigned,
            'inactive_staff' => (int) $row->inactive_staff,
            'activation_pending' => (int) $row->activation_pending,
            'other_staff_status' => (int) $row->other_staff_status,
            'owner_mismatch' => (int) $row->owner_mismatch,
            'orphan_staff' => (int) $row->orphan_staff,
            'orphan_stall' => (int) $row->orphan_stall,
            'missing_pivot' => (int) $row->missing_pivot,
            'invalid_verification' => (int) $row->invalid_verification,
            'closed_reservation_keys' => (int) $row->closed_reservation_keys,
            'historical_assignment_keys' => (int) $row->historical_assignment_keys,
            'stale_date_requests' => (int) $row->stale_date_requests,
        ];
    }

    private function issuesQuery(): Builder
    {
        $queries = [
            $this->requestAssignmentIssues(),
            ...$this->requestParentIssues(),
            $this->reservationAssignmentIssues(['Pending', 'Confirmed'], 'actionable'),
            $this->reservationAssignmentIssues(['Cancelled', 'Completed'], 'closed'),
            $this->missingReservationStallIssues(['Pending', 'Confirmed'], 'actionable'),
            $this->missingReservationStallIssues(['Cancelled', 'Completed'], 'closed'),
            $this->finalizedHistoryIssues(),
            $this->unknownReservationStatusIssues(),
            $this->unknownReservationStallSourceIssues(),
        ];

        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        return DB::query()->fromSub($union, 'health_issues');
    }

    private function requestAssignmentIssues(): Builder
    {
        $eligibleStaff = MarketStaff::query()
            ->eligibleForResponsibilities()
            ->select('staff_id');

        return DB::table('reservation_request_stall as request_stalls')
            ->join(
                'reservation_requests as requests',
                'requests.request_id',
                '=',
                'request_stalls.request_id'
            )
            ->leftJoin('stall as stalls', 'stalls.stall_id', '=', 'request_stalls.stall_id')
            ->leftJoin(
                'market_staff as responsible_staff',
                'responsible_staff.staff_id',
                '=',
                'request_stalls.responsible_staff_id'
            )
            ->leftJoinSub($eligibleStaff, 'eligible_staff', function ($join): void {
                $join->on('eligible_staff.staff_id', '=', 'request_stalls.responsible_staff_id');
            })
            ->leftJoin(
                'market_staff as owner_staff',
                'owner_staff.staff_id',
                '=',
                'stalls.staff_id'
            )
            ->selectRaw("'request' as source_type")
            ->selectRaw("'actionable' as row_scope")
            ->selectRaw('NULL as issue_type')
            ->addSelect([
                'requests.request_id as parent_id',
                'request_stalls.stall_id',
                'requests.request_source',
                'requests.request_status',
                DB::raw('NULL as reservation_status'),
                DB::raw('NULL as finalization_status'),
                'request_stalls.responsible_staff_id',
                'responsible_staff.first_name as responsible_first_name',
                'responsible_staff.last_name as responsible_last_name',
                'responsible_staff.status as responsible_staff_status',
                'responsible_staff.activation_required as responsible_activation_required',
                'stalls.stall_number',
                'stalls.staff_id as stall_owner_id',
                'owner_staff.first_name as owner_first_name',
                'owner_staff.last_name as owner_last_name',
                'owner_staff.status as stall_owner_status',
                'owner_staff.activation_required as stall_owner_activation_required',
                DB::raw('NULL as verification_status'),
                DB::raw('NULL as verified_by_id'),
                DB::raw('NULL as verified_by_name'),
                'requests.submitted_at',
            ])
            ->selectRaw('COALESCE(request_stalls.start_date, requests.start_date) as rental_start_date')
            ->selectRaw('COALESCE(request_stalls.end_date, requests.end_date) as rental_end_date')
            ->selectRaw('1 as is_integrity')
            ->selectRaw('CASE WHEN request_stalls.responsible_staff_id IS NULL THEN 1 ELSE 0 END as is_unassigned')
            ->selectRaw("CASE WHEN responsible_staff.status = 'Inactive' THEN 1 ELSE 0 END as is_inactive_staff")
            ->selectRaw("CASE WHEN responsible_staff.status = 'Active' AND (responsible_staff.activation_required IS NULL OR responsible_staff.activation_required <> 0) THEN 1 ELSE 0 END as is_activation_pending")
            ->selectRaw("CASE WHEN responsible_staff.staff_id IS NOT NULL AND (responsible_staff.status IS NULL OR responsible_staff.status NOT IN ('Active', 'Inactive')) THEN 1 ELSE 0 END as is_other_staff_status")
            ->selectRaw('CASE WHEN request_stalls.responsible_staff_id IS NOT NULL AND (stalls.staff_id IS NULL OR request_stalls.responsible_staff_id <> stalls.staff_id) THEN 1 ELSE 0 END as is_owner_mismatch')
            ->selectRaw('CASE WHEN request_stalls.responsible_staff_id IS NOT NULL AND responsible_staff.staff_id IS NULL THEN 1 ELSE 0 END as is_orphan_staff')
            ->selectRaw('CASE WHEN stalls.stall_id IS NULL THEN 1 ELSE 0 END as is_orphan_stall')
            ->selectRaw('0 as is_missing_pivot')
            ->selectRaw('0 as is_verification_pending')
            ->selectRaw('0 as is_verification_rejected')
            ->selectRaw('0 as is_invalid_verification')
            ->selectRaw('0 as from_approved_request')
            ->selectRaw('0 as from_additional_charge')
            ->selectRaw('0 as requires_manual_investigation')
            ->where('requests.request_status', ReservationRequest::STATUS_PENDING)
            ->where(function ($query): void {
                $query->whereNull('request_stalls.responsible_staff_id')
                    ->orWhereNull('stalls.stall_id')
                    ->orWhereNull('eligible_staff.staff_id')
                    ->orWhereNull('stalls.staff_id')
                    ->orWhereColumn(
                        'request_stalls.responsible_staff_id',
                        '!=',
                        'stalls.staff_id'
                    );
            });
    }

    /**
     * @return list<Builder>
     */
    private function requestParentIssues(): array
    {
        $issueTypes = [
            'pending_request_linked',
            'empty_pending_request',
            'unknown_request_status',
            'unknown_request_source',
            'stale_dates',
        ];
        $queries = [];

        foreach ($issueTypes as $issueType) {
            $query = DB::table('reservation_requests as requests')
                ->selectRaw("'request' as source_type")
                ->selectRaw(
                    $issueType === 'stale_dates'
                        ? "'stale_dates' as row_scope"
                        : "'actionable' as row_scope"
                )
                ->selectRaw('? as issue_type', [$issueType])
                ->addSelect([
                    'requests.request_id as parent_id',
                    DB::raw('NULL as stall_id'),
                    'requests.request_source',
                    'requests.request_status',
                    DB::raw('NULL as reservation_status'),
                    DB::raw('NULL as finalization_status'),
                    DB::raw('NULL as responsible_staff_id'),
                    DB::raw('NULL as responsible_first_name'),
                    DB::raw('NULL as responsible_last_name'),
                    DB::raw('NULL as responsible_staff_status'),
                    DB::raw('NULL as responsible_activation_required'),
                    DB::raw('NULL as stall_number'),
                    DB::raw('NULL as stall_owner_id'),
                    DB::raw('NULL as owner_first_name'),
                    DB::raw('NULL as owner_last_name'),
                    DB::raw('NULL as stall_owner_status'),
                    DB::raw('NULL as stall_owner_activation_required'),
                    DB::raw('NULL as verification_status'),
                    DB::raw('NULL as verified_by_id'),
                    DB::raw('NULL as verified_by_name'),
                    'requests.submitted_at',
                    'requests.start_date as rental_start_date',
                    'requests.end_date as rental_end_date',
                ])
                ->selectRaw($issueType === 'stale_dates' ? '0 as is_integrity' : '1 as is_integrity')
                ->selectRaw('0 as is_unassigned')
                ->selectRaw('0 as is_inactive_staff')
                ->selectRaw('0 as is_activation_pending')
                ->selectRaw('0 as is_other_staff_status')
                ->selectRaw('0 as is_owner_mismatch')
                ->selectRaw('0 as is_orphan_staff')
                ->selectRaw('0 as is_orphan_stall')
                ->selectRaw('0 as is_missing_pivot')
                ->selectRaw('0 as is_verification_pending')
                ->selectRaw('0 as is_verification_rejected')
                ->selectRaw('0 as is_invalid_verification')
                ->selectRaw('0 as from_approved_request')
                ->selectRaw('0 as from_additional_charge')
                ->selectRaw('0 as requires_manual_investigation');

            match ($issueType) {
                'pending_request_linked' => $query
                    ->where('requests.request_status', ReservationRequest::STATUS_PENDING)
                    ->whereNotNull('requests.reservation_id'),
                'empty_pending_request' => $query
                    ->where('requests.request_status', ReservationRequest::STATUS_PENDING)
                    ->whereNotExists(function ($subquery): void {
                        $subquery->selectRaw('1')
                            ->from('reservation_request_stall as request_stalls')
                            ->whereColumn('request_stalls.request_id', 'requests.request_id');
                    }),
                'unknown_request_status' => $query
                    ->where(function ($subquery): void {
                        $subquery->whereNull('requests.request_status')
                            ->orWhereNotIn(
                                'requests.request_status',
                                ReservationRequest::STATUSES
                            );
                    }),
                'unknown_request_source' => $query
                    ->where(function ($subquery): void {
                        $subquery->whereNull('requests.request_source')
                            ->orWhereNotIn('requests.request_source', [
                                ReservationRequest::SOURCE_STAFF,
                                ReservationRequest::SOURCE_VENDOR,
                            ]);
                    })
                    ->where(function ($subquery): void {
                        $subquery->where('requests.request_status', ReservationRequest::STATUS_PENDING)
                            ->orWhereNull('requests.request_status')
                            ->orWhereNotIn(
                                'requests.request_status',
                                ReservationRequest::STATUSES
                            );
                    }),
                'stale_dates' => $query
                    ->where('requests.request_status', ReservationRequest::STATUS_PENDING)
                    ->where(function ($subquery): void {
                        $subquery->where(function ($parentDate): void {
                            $parentDate->whereNotNull('requests.end_date')
                                ->whereDate('requests.end_date', '<', now()->toDateString());
                        })->orWhereExists(function ($stallDate): void {
                            $stallDate->selectRaw('1')
                                ->from('reservation_request_stall as request_stalls')
                                ->whereColumn('request_stalls.request_id', 'requests.request_id')
                                ->whereNotNull('request_stalls.end_date')
                                ->whereDate('request_stalls.end_date', '<', now()->toDateString());
                        });
                    }),
            };

            $queries[] = $query;
        }

        return $queries;
    }

    /**
     * @param  list<string>  $statuses
     */
    private function reservationAssignmentIssues(array $statuses, string $rowScope): Builder
    {
        $eligibleStaff = MarketStaff::query()
            ->eligibleForResponsibilities()
            ->select('staff_id');
        $invalidVerification = "((COALESCE(reservation_stalls.staff_verification_status, 'Pending') IN ('Verified', 'Rejected') AND (reservation_stalls.responsible_staff_id IS NULL OR reservation_stalls.staff_verified_by_id IS NULL OR reservation_stalls.staff_verified_by_id <> reservation_stalls.responsible_staff_id OR reservation_stalls.staff_verified_at IS NULL OR reservation_stalls.staff_verified_by_name IS NULL OR TRIM(reservation_stalls.staff_verified_by_name) = '')) OR (COALESCE(reservation_stalls.staff_verification_status, 'Pending') = 'Pending' AND (reservation_stalls.staff_verified_by_id IS NOT NULL OR reservation_stalls.staff_verified_at IS NOT NULL OR (reservation_stalls.staff_verified_by_name IS NOT NULL AND TRIM(reservation_stalls.staff_verified_by_name) <> ''))) OR (reservation_stalls.staff_verification_status IS NOT NULL AND reservation_stalls.staff_verification_status NOT IN ('Pending', 'Rejected', 'Verified')))";

        $query = DB::table('reservation_stall as reservation_stalls')
            ->join(
                'reservation as reservations',
                'reservations.reservation_id',
                '=',
                'reservation_stalls.reservation_id'
            )
            ->leftJoin('stall as stalls', 'stalls.stall_id', '=', 'reservation_stalls.stall_id')
            ->leftJoin(
                'market_staff as responsible_staff',
                'responsible_staff.staff_id',
                '=',
                'reservation_stalls.responsible_staff_id'
            )
            ->leftJoinSub($eligibleStaff, 'eligible_staff', function ($join): void {
                $join->on('eligible_staff.staff_id', '=', 'reservation_stalls.responsible_staff_id');
            })
            ->leftJoin(
                'market_staff as owner_staff',
                'owner_staff.staff_id',
                '=',
                'stalls.staff_id'
            )
            ->selectRaw("'reservation' as source_type")
            ->selectRaw('? as row_scope', [$rowScope])
            ->selectRaw('NULL as issue_type')
            ->addSelect([
                'reservations.reservation_id as parent_id',
                'reservation_stalls.stall_id',
                DB::raw('NULL as request_source'),
                DB::raw('NULL as request_status'),
                'reservations.reservation_status',
                'reservations.contract_finalization_status as finalization_status',
                'reservation_stalls.responsible_staff_id',
                'responsible_staff.first_name as responsible_first_name',
                'responsible_staff.last_name as responsible_last_name',
                'responsible_staff.status as responsible_staff_status',
                'responsible_staff.activation_required as responsible_activation_required',
                'stalls.stall_number',
                'stalls.staff_id as stall_owner_id',
                'owner_staff.first_name as owner_first_name',
                'owner_staff.last_name as owner_last_name',
                'owner_staff.status as stall_owner_status',
                'owner_staff.activation_required as stall_owner_activation_required',
                'reservation_stalls.staff_verification_status as verification_status',
                'reservation_stalls.staff_verified_by_id as verified_by_id',
                'reservation_stalls.staff_verified_by_name as verified_by_name',
                DB::raw('NULL as submitted_at'),
            ])
            ->selectRaw('COALESCE(reservation_stalls.start_date, reservations.start_date) as rental_start_date')
            ->selectRaw('COALESCE(reservation_stalls.end_date, reservations.end_date) as rental_end_date')
            ->selectRaw("CASE WHEN reservation_stalls.responsible_staff_id IS NULL OR stalls.stall_id IS NULL OR stalls.staff_id IS NULL OR eligible_staff.staff_id IS NULL OR reservation_stalls.responsible_staff_id <> stalls.staff_id OR {$invalidVerification} THEN 1 ELSE 0 END as is_integrity")
            ->selectRaw('CASE WHEN reservation_stalls.responsible_staff_id IS NULL THEN 1 ELSE 0 END as is_unassigned')
            ->selectRaw("CASE WHEN responsible_staff.status = 'Inactive' THEN 1 ELSE 0 END as is_inactive_staff")
            ->selectRaw("CASE WHEN responsible_staff.status = 'Active' AND (responsible_staff.activation_required IS NULL OR responsible_staff.activation_required <> 0) THEN 1 ELSE 0 END as is_activation_pending")
            ->selectRaw("CASE WHEN responsible_staff.staff_id IS NOT NULL AND (responsible_staff.status IS NULL OR responsible_staff.status NOT IN ('Active', 'Inactive')) THEN 1 ELSE 0 END as is_other_staff_status")
            ->selectRaw('CASE WHEN reservation_stalls.responsible_staff_id IS NOT NULL AND (stalls.staff_id IS NULL OR reservation_stalls.responsible_staff_id <> stalls.staff_id) THEN 1 ELSE 0 END as is_owner_mismatch')
            ->selectRaw('CASE WHEN reservation_stalls.responsible_staff_id IS NOT NULL AND responsible_staff.staff_id IS NULL THEN 1 ELSE 0 END as is_orphan_staff')
            ->selectRaw('CASE WHEN stalls.stall_id IS NULL THEN 1 ELSE 0 END as is_orphan_stall')
            ->selectRaw('0 as is_missing_pivot')
            ->selectRaw("CASE WHEN COALESCE(reservation_stalls.staff_verification_status, 'Pending') = 'Pending' AND reservation_stalls.responsible_staff_id IS NOT NULL THEN 1 ELSE 0 END as is_verification_pending")
            ->selectRaw("CASE WHEN reservation_stalls.staff_verification_status = 'Rejected' AND reservation_stalls.responsible_staff_id IS NOT NULL THEN 1 ELSE 0 END as is_verification_rejected")
            ->selectRaw("CASE WHEN {$invalidVerification} THEN 1 ELSE 0 END as is_invalid_verification")
            ->whereIn('reservations.reservation_status', $statuses)
            ->where(function ($subquery): void {
                $subquery->whereNull('reservations.contract_finalization_status')
                    ->orWhere(
                        'reservations.contract_finalization_status',
                        '!=',
                        Reservation::CONTRACT_FINALIZED
                    );
            });

        if ($rowScope === 'closed') {
            $query->where(function ($subquery) use ($invalidVerification): void {
                $subquery->whereNull('reservation_stalls.responsible_staff_id')
                    ->orWhereNull('stalls.stall_id')
                    ->orWhereNull('eligible_staff.staff_id')
                    ->orWhereNull('stalls.staff_id')
                    ->orWhereColumn(
                        'reservation_stalls.responsible_staff_id',
                        '!=',
                        'stalls.staff_id'
                    )
                    ->orWhereRaw($invalidVerification);
            });

            return $query->selectRaw('0 as from_approved_request')
                ->selectRaw('0 as from_additional_charge')
                ->selectRaw('0 as requires_manual_investigation');
        }

        $query->where(function ($subquery) use ($invalidVerification): void {
            $subquery->whereNull('reservation_stalls.responsible_staff_id')
                ->orWhereNull('stalls.stall_id')
                ->orWhereNull('eligible_staff.staff_id')
                ->orWhereNull('stalls.staff_id')
                ->orWhereColumn(
                    'reservation_stalls.responsible_staff_id',
                    '!=',
                    'stalls.staff_id'
                )
                ->orWhereRaw($invalidVerification)
                ->orWhereRaw("(reservation_stalls.responsible_staff_id IS NOT NULL AND COALESCE(reservation_stalls.staff_verification_status, 'Pending') IN ('Pending', 'Rejected'))");
        });

        return $query
            ->selectRaw('0 as from_approved_request')
            ->selectRaw('0 as from_additional_charge')
            ->selectRaw('0 as requires_manual_investigation');
    }

    private function unknownReservationStallSourceIssues(): Builder
    {
        $query = DB::table('reservation as reservations')
            ->whereIn('reservations.reservation_status', ['Pending', 'Confirmed'])
            ->where(function ($subquery): void {
                $subquery->whereNull('reservations.contract_finalization_status')
                    ->orWhere(
                        'reservations.contract_finalization_status',
                        '!=',
                        Reservation::CONTRACT_FINALIZED
                    );
            })
            ->whereNotExists(function ($subquery): void {
                $subquery->selectRaw('1')
                    ->from('reservation_stall as reservation_stalls')
                    ->whereColumn(
                        'reservation_stalls.reservation_id',
                        'reservations.reservation_id'
                    );
            })
            ->whereNotExists(function ($subquery): void {
                $subquery->selectRaw('1')
                    ->from('reservation_requests as requests')
                    ->join(
                        'reservation_request_stall as request_stalls',
                        'request_stalls.request_id',
                        '=',
                        'requests.request_id'
                    )
                    ->whereColumn('requests.reservation_id', 'reservations.reservation_id')
                    ->where('requests.request_status', ReservationRequest::STATUS_APPROVED);
            })
            ->whereNotExists(function ($subquery): void {
                $subquery->selectRaw('1')
                    ->from('additional_rental_charges as charges')
                    ->whereColumn('charges.reservation_id', 'reservations.reservation_id')
                    ->whereNotNull('charges.stall_id');
            });

        if (Schema::hasColumn('reservation', 'stall_id')) {
            $query->whereNull('reservations.stall_id');
        }

        return $query
            ->selectRaw("'reservation' as source_type")
            ->selectRaw("'actionable' as row_scope")
            ->selectRaw("'unknown_reservation_stall_source' as issue_type")
            ->addSelect([
                'reservations.reservation_id as parent_id',
                DB::raw('NULL as stall_id'),
                DB::raw('NULL as request_source'),
                DB::raw('NULL as request_status'),
                'reservations.reservation_status',
                'reservations.contract_finalization_status as finalization_status',
                DB::raw('NULL as responsible_staff_id'),
                DB::raw('NULL as responsible_first_name'),
                DB::raw('NULL as responsible_last_name'),
                DB::raw('NULL as responsible_staff_status'),
                DB::raw('NULL as responsible_activation_required'),
                DB::raw('NULL as stall_number'),
                DB::raw('NULL as stall_owner_id'),
                DB::raw('NULL as owner_first_name'),
                DB::raw('NULL as owner_last_name'),
                DB::raw('NULL as stall_owner_status'),
                DB::raw('NULL as stall_owner_activation_required'),
                DB::raw('NULL as verification_status'),
                DB::raw('NULL as verified_by_id'),
                DB::raw('NULL as verified_by_name'),
                DB::raw('NULL as submitted_at'),
                'reservations.start_date as rental_start_date',
                'reservations.end_date as rental_end_date',
            ])
            ->selectRaw('1 as is_integrity')
            ->selectRaw('0 as is_unassigned')
            ->selectRaw('0 as is_inactive_staff')
            ->selectRaw('0 as is_activation_pending')
            ->selectRaw('0 as is_other_staff_status')
            ->selectRaw('0 as is_owner_mismatch')
            ->selectRaw('0 as is_orphan_staff')
            ->selectRaw('0 as is_orphan_stall')
            ->selectRaw('0 as is_missing_pivot')
            ->selectRaw('0 as is_verification_pending')
            ->selectRaw('0 as is_verification_rejected')
            ->selectRaw('0 as is_invalid_verification')
            ->selectRaw('0 as from_approved_request')
            ->selectRaw('0 as from_additional_charge')
            ->selectRaw('1 as requires_manual_investigation');
    }

    /**
     * @param  list<string>  $statuses
     */
    private function missingReservationStallIssues(array $statuses, string $rowScope): Builder
    {
        $approvedRequestCounts = DB::table('reservation_requests')
            ->where('request_status', ReservationRequest::STATUS_APPROVED)
            ->whereNotNull('reservation_id')
            ->groupBy('reservation_id')
            ->select('reservation_id')
            ->selectRaw('COUNT(*) as approved_request_count');
        $requestExpected = DB::table('reservation_requests as requests')
            ->join(
                'reservation_request_stall as request_stalls',
                'request_stalls.request_id',
                '=',
                'requests.request_id'
            )
            ->leftJoinSub($approvedRequestCounts, 'approved_counts', function ($join): void {
                $join->on('approved_counts.reservation_id', '=', 'requests.reservation_id');
            })
            ->where('requests.request_status', ReservationRequest::STATUS_APPROVED)
            ->whereNotNull('requests.reservation_id')
            ->selectRaw('requests.reservation_id as parent_id')
            ->addSelect('request_stalls.stall_id')
            ->selectRaw('COALESCE(request_stalls.start_date, requests.start_date) as rental_start_date')
            ->selectRaw('COALESCE(request_stalls.end_date, requests.end_date) as rental_end_date')
            ->selectRaw('COALESCE(approved_counts.approved_request_count, 0) as approved_request_count')
            ->selectRaw('1 as from_approved_request')
            ->selectRaw('0 as from_additional_charge');

        $chargeExpected = DB::table('additional_rental_charges as charges')
            ->leftJoinSub($approvedRequestCounts, 'approved_counts', function ($join): void {
                $join->on('approved_counts.reservation_id', '=', 'charges.reservation_id');
            })
            ->whereNotNull('charges.stall_id')
            ->selectRaw('charges.reservation_id as parent_id')
            ->addSelect('charges.stall_id')
            ->selectRaw('charges.start_date as rental_start_date')
            ->selectRaw('charges.end_date as rental_end_date')
            ->selectRaw('COALESCE(approved_counts.approved_request_count, 0) as approved_request_count')
            ->selectRaw('0 as from_approved_request')
            ->selectRaw('1 as from_additional_charge');

        $expectedSources = (clone $requestExpected)->unionAll($chargeExpected);
        $expected = DB::query()
            ->fromSub($expectedSources, 'expected_sources')
            ->groupBy('parent_id', 'stall_id')
            ->select([
                'parent_id',
                'stall_id',
            ])
            ->selectRaw('MIN(rental_start_date) as rental_start_date')
            ->selectRaw('MAX(rental_end_date) as rental_end_date')
            ->selectRaw('MAX(approved_request_count) as approved_request_count')
            ->selectRaw('MAX(from_approved_request) as from_approved_request')
            ->selectRaw('MAX(from_additional_charge) as from_additional_charge');

        if (Schema::hasColumn('reservation', 'stall_id')) {
            $legacyExpected = DB::table('reservation')
                ->whereNotNull('reservation.stall_id')
                ->leftJoinSub($approvedRequestCounts, 'approved_counts', function ($join): void {
                    $join->on('approved_counts.reservation_id', '=', 'reservation.reservation_id');
                })
                ->selectRaw('reservation.reservation_id as parent_id')
                ->addSelect('reservation.stall_id')
                ->selectRaw('reservation.start_date as rental_start_date')
                ->selectRaw('reservation.end_date as rental_end_date')
                ->selectRaw('COALESCE(approved_counts.approved_request_count, 0) as approved_request_count')
                ->selectRaw('0 as from_approved_request')
                ->selectRaw('0 as from_additional_charge');

            $expected = DB::query()
                ->fromSub((clone $expectedSources)->unionAll($legacyExpected), 'expected_sources')
                ->groupBy('parent_id', 'stall_id')
                ->select(['parent_id', 'stall_id'])
                ->selectRaw('MIN(rental_start_date) as rental_start_date')
                ->selectRaw('MAX(rental_end_date) as rental_end_date')
                ->selectRaw('MAX(approved_request_count) as approved_request_count')
                ->selectRaw('MAX(from_approved_request) as from_approved_request')
                ->selectRaw('MAX(from_additional_charge) as from_additional_charge');
        }

        return DB::query()
            ->fromSub($expected, 'expected')
            ->join(
                'reservation as reservations',
                'reservations.reservation_id',
                '=',
                'expected.parent_id'
            )
            ->leftJoin(
                'reservation_stall as reservation_stalls',
                function ($join): void {
                    $join->on(
                        'reservation_stalls.reservation_id',
                        '=',
                        'expected.parent_id'
                    )->on('reservation_stalls.stall_id', '=', 'expected.stall_id');
                }
            )
            ->leftJoin('stall as stalls', 'stalls.stall_id', '=', 'expected.stall_id')
            ->leftJoin(
                'market_staff as owner_staff',
                'owner_staff.staff_id',
                '=',
                'stalls.staff_id'
            )
            ->whereNull('reservation_stalls.reservation_id')
            ->whereIn('reservations.reservation_status', $statuses)
            ->where(function ($query): void {
                $query->whereNull('reservations.contract_finalization_status')
                    ->orWhere(
                        'reservations.contract_finalization_status',
                        '!=',
                        Reservation::CONTRACT_FINALIZED
                    );
            })
            ->selectRaw("'reservation' as source_type")
            ->selectRaw('? as row_scope', [$rowScope])
            ->selectRaw("'missing_expected_reservation_stall' as issue_type")
            ->addSelect([
                'reservations.reservation_id as parent_id',
                'expected.stall_id',
                DB::raw('NULL as request_source'),
                DB::raw('NULL as request_status'),
                'reservations.reservation_status',
                'reservations.contract_finalization_status as finalization_status',
                DB::raw('NULL as responsible_staff_id'),
                DB::raw('NULL as responsible_first_name'),
                DB::raw('NULL as responsible_last_name'),
                DB::raw('NULL as responsible_staff_status'),
                DB::raw('NULL as responsible_activation_required'),
                'stalls.stall_number',
                'stalls.staff_id as stall_owner_id',
                'owner_staff.first_name as owner_first_name',
                'owner_staff.last_name as owner_last_name',
                'owner_staff.status as stall_owner_status',
                'owner_staff.activation_required as stall_owner_activation_required',
                DB::raw('NULL as verification_status'),
                DB::raw('NULL as verified_by_id'),
                DB::raw('NULL as verified_by_name'),
                DB::raw('NULL as submitted_at'),
                'expected.rental_start_date',
                'expected.rental_end_date',
            ])
            ->selectRaw('1 as is_integrity')
            ->selectRaw('0 as is_unassigned')
            ->selectRaw('0 as is_inactive_staff')
            ->selectRaw('0 as is_activation_pending')
            ->selectRaw('0 as is_other_staff_status')
            ->selectRaw('0 as is_owner_mismatch')
            ->selectRaw('0 as is_orphan_staff')
            ->selectRaw('CASE WHEN stalls.stall_id IS NULL THEN 1 ELSE 0 END as is_orphan_stall')
            ->selectRaw('1 as is_missing_pivot')
            ->selectRaw('0 as is_verification_pending')
            ->selectRaw('0 as is_verification_rejected')
            ->selectRaw('0 as is_invalid_verification')
            ->selectRaw('expected.from_approved_request')
            ->selectRaw('expected.from_additional_charge')
            ->selectRaw('CASE WHEN expected.approved_request_count > 1 OR (expected.from_additional_charge = 1 AND expected.from_approved_request = 0) THEN 1 ELSE 0 END as requires_manual_investigation');
    }

    private function finalizedHistoryIssues(): Builder
    {
        return DB::table('reservation_stall as reservation_stalls')
            ->join(
                'reservation as reservations',
                'reservations.reservation_id',
                '=',
                'reservation_stalls.reservation_id'
            )
            ->leftJoin('stall as stalls', 'stalls.stall_id', '=', 'reservation_stalls.stall_id')
            ->leftJoin(
                'market_staff as responsible_staff',
                'responsible_staff.staff_id',
                '=',
                'reservation_stalls.responsible_staff_id'
            )
            ->leftJoin(
                'market_staff as owner_staff',
                'owner_staff.staff_id',
                '=',
                'stalls.staff_id'
            )
            ->where(
                'reservations.contract_finalization_status',
                Reservation::CONTRACT_FINALIZED
            )
            ->selectRaw("'reservation' as source_type")
            ->selectRaw("'history' as row_scope")
            ->selectRaw("'historical_assignment' as issue_type")
            ->addSelect([
                'reservations.reservation_id as parent_id',
                'reservation_stalls.stall_id',
                DB::raw('NULL as request_source'),
                DB::raw('NULL as request_status'),
                'reservations.reservation_status',
                'reservations.contract_finalization_status as finalization_status',
                'reservation_stalls.responsible_staff_id',
                'responsible_staff.first_name as responsible_first_name',
                'responsible_staff.last_name as responsible_last_name',
                'responsible_staff.status as responsible_staff_status',
                'responsible_staff.activation_required as responsible_activation_required',
                'stalls.stall_number',
                'stalls.staff_id as stall_owner_id',
                'owner_staff.first_name as owner_first_name',
                'owner_staff.last_name as owner_last_name',
                'owner_staff.status as stall_owner_status',
                'owner_staff.activation_required as stall_owner_activation_required',
                'reservation_stalls.staff_verification_status as verification_status',
                'reservation_stalls.staff_verified_by_id as verified_by_id',
                'reservation_stalls.staff_verified_by_name as verified_by_name',
                DB::raw('NULL as submitted_at'),
                'reservation_stalls.start_date as rental_start_date',
                'reservation_stalls.end_date as rental_end_date',
            ])
            ->selectRaw('0 as is_integrity')
            ->selectRaw('CASE WHEN reservation_stalls.responsible_staff_id IS NULL THEN 1 ELSE 0 END as is_unassigned')
            ->selectRaw("CASE WHEN responsible_staff.status = 'Inactive' THEN 1 ELSE 0 END as is_inactive_staff")
            ->selectRaw("CASE WHEN responsible_staff.status = 'Active' AND (responsible_staff.activation_required IS NULL OR responsible_staff.activation_required <> 0) THEN 1 ELSE 0 END as is_activation_pending")
            ->selectRaw("CASE WHEN responsible_staff.staff_id IS NOT NULL AND (responsible_staff.status IS NULL OR responsible_staff.status NOT IN ('Active', 'Inactive')) THEN 1 ELSE 0 END as is_other_staff_status")
            ->selectRaw('CASE WHEN reservation_stalls.responsible_staff_id IS NOT NULL AND (stalls.staff_id IS NULL OR reservation_stalls.responsible_staff_id <> stalls.staff_id) THEN 1 ELSE 0 END as is_owner_mismatch')
            ->selectRaw('CASE WHEN reservation_stalls.responsible_staff_id IS NOT NULL AND responsible_staff.staff_id IS NULL THEN 1 ELSE 0 END as is_orphan_staff')
            ->selectRaw('CASE WHEN stalls.stall_id IS NULL THEN 1 ELSE 0 END as is_orphan_stall')
            ->selectRaw('0 as is_missing_pivot')
            ->selectRaw('0 as is_verification_pending')
            ->selectRaw('0 as is_verification_rejected')
            ->selectRaw('0 as is_invalid_verification')
            ->selectRaw('0 as from_approved_request')
            ->selectRaw('0 as from_additional_charge')
            ->selectRaw('0 as requires_manual_investigation');
    }

    private function unknownReservationStatusIssues(): Builder
    {
        $knownStatuses = Reservation::STATUSES;

        return DB::table('reservation as reservations')
            ->where(function ($query) use ($knownStatuses): void {
                $query->whereNull('reservations.reservation_status')
                    ->orWhereNotIn('reservations.reservation_status', $knownStatuses);
            })
            ->where(function ($query): void {
                $query->whereNull('reservations.contract_finalization_status')
                    ->orWhere(
                        'reservations.contract_finalization_status',
                        '!=',
                        Reservation::CONTRACT_FINALIZED
                    );
            })
            ->selectRaw("'reservation' as source_type")
            ->selectRaw("'actionable' as row_scope")
            ->selectRaw("'unknown_reservation_status' as issue_type")
            ->addSelect([
                'reservations.reservation_id as parent_id',
                DB::raw('NULL as stall_id'),
                DB::raw('NULL as request_source'),
                DB::raw('NULL as request_status'),
                'reservations.reservation_status',
                'reservations.contract_finalization_status as finalization_status',
                DB::raw('NULL as responsible_staff_id'),
                DB::raw('NULL as responsible_first_name'),
                DB::raw('NULL as responsible_last_name'),
                DB::raw('NULL as responsible_staff_status'),
                DB::raw('NULL as responsible_activation_required'),
                DB::raw('NULL as stall_number'),
                DB::raw('NULL as stall_owner_id'),
                DB::raw('NULL as owner_first_name'),
                DB::raw('NULL as owner_last_name'),
                DB::raw('NULL as stall_owner_status'),
                DB::raw('NULL as stall_owner_activation_required'),
                DB::raw('NULL as verification_status'),
                DB::raw('NULL as verified_by_id'),
                DB::raw('NULL as verified_by_name'),
                DB::raw('NULL as submitted_at'),
                'reservations.start_date as rental_start_date',
                'reservations.end_date as rental_end_date',
            ])
            ->selectRaw('1 as is_integrity')
            ->selectRaw('0 as is_unassigned')
            ->selectRaw('0 as is_inactive_staff')
            ->selectRaw('0 as is_activation_pending')
            ->selectRaw('0 as is_other_staff_status')
            ->selectRaw('0 as is_owner_mismatch')
            ->selectRaw('0 as is_orphan_staff')
            ->selectRaw('0 as is_orphan_stall')
            ->selectRaw('0 as is_missing_pivot')
            ->selectRaw('0 as is_verification_pending')
            ->selectRaw('0 as is_verification_rejected')
            ->selectRaw('0 as is_invalid_verification')
            ->selectRaw('0 as from_approved_request')
            ->selectRaw('0 as from_additional_charge')
            ->selectRaw('0 as requires_manual_investigation');
    }

    private function applyFilters(Builder $query, array $filters): Builder
    {
        if (filled($filters['staff_id'] ?? null)) {
            $staffId = (int) $filters['staff_id'];
            $query->where(function ($subquery) use ($staffId): void {
                $subquery->where('responsible_staff_id', $staffId)
                    ->orWhere('stall_owner_id', $staffId);
            });
        }

        if (filled($filters['stall_id'] ?? null)) {
            $query->where('stall_id', (int) $filters['stall_id']);
        }

        if (filled($filters['request_source'] ?? null)) {
            $query->where('source_type', 'request')
                ->where('request_source', $filters['request_source']);
        }

        if (filled($filters['request_status'] ?? null)) {
            $query->where('source_type', 'request');
            if ($filters['request_status'] === 'Unknown') {
                $query->where(function ($subquery): void {
                    $subquery->whereNull('request_status')
                        ->orWhereNotIn('request_status', ReservationRequest::STATUSES);
                });
            } else {
                $query->where('request_status', $filters['request_status']);
            }
        }

        if (filled($filters['reservation_status'] ?? null)) {
            $query->where('source_type', 'reservation');
            if ($filters['reservation_status'] === 'Unknown') {
                $query->where(function ($subquery): void {
                    $subquery->whereNull('reservation_status')
                        ->orWhereNotIn('reservation_status', Reservation::STATUSES);
                });
            } else {
                $query->where('reservation_status', $filters['reservation_status']);
            }
        }

        if (filled($filters['finalization_status'] ?? null)) {
            $query->where('source_type', 'reservation');
            if ($filters['finalization_status'] === 'finalized') {
                $query->where(
                    'finalization_status',
                    Reservation::CONTRACT_FINALIZED
                );
            } else {
                $query->where(function ($subquery): void {
                    $subquery->whereNull('finalization_status')
                        ->orWhere('finalization_status', '!=', Reservation::CONTRACT_FINALIZED);
                });
            }
        }

        foreach ([
            'submitted_from' => ['submitted_at', '>='],
            'submitted_to' => ['submitted_at', '<='],
        ] as $filter => [$column, $operator]) {
            if (filled($filters[$filter] ?? null)) {
                $query->where('source_type', 'request')
                    ->whereDate($column, $operator, $filters[$filter]);
            }
        }

        if (filled($filters['rental_from'] ?? null)) {
            $query->where(function ($subquery) use ($filters): void {
                $subquery->whereDate('rental_end_date', '>=', $filters['rental_from'])
                    ->orWhere(function ($openEnded): void {
                        $openEnded->whereNull('rental_end_date')
                            ->whereNotNull('rental_start_date');
                    });
            });
        }

        if (filled($filters['rental_to'] ?? null)) {
            $query->whereNotNull('rental_start_date')
                ->whereDate('rental_start_date', '<=', $filters['rental_to']);
        }

        return $query;
    }

    private function applyScope(Builder $query, string $scope): Builder
    {
        return match ($scope) {
            'actionable' => $query->where(function ($subquery): void {
                $subquery->where(function ($integrity): void {
                    $integrity->where('row_scope', 'actionable')
                        ->where('is_integrity', 1);
                })->orWhereIn('issue_type', [
                    'pending_request_linked',
                    'empty_pending_request',
                    'unknown_request_status',
                    'unknown_request_source',
                    'unknown_reservation_status',
                ]);
            }),
            'workflow' => $query->where(function ($subquery): void {
                $subquery->where('row_scope', 'stale_dates')
                    ->orWhere('is_verification_pending', 1)
                    ->orWhere('is_verification_rejected', 1);
            }),
            'stale_dates' => $query->where('issue_type', 'stale_dates'),
            'closed' => $query->where('row_scope', 'closed'),
            'history' => $query->where('row_scope', 'history'),
            default => $query,
        };
    }

    private function applyCategory(Builder $query, string $category): Builder
    {
        if (in_array($category, [
            'unassigned',
            'inactive_staff',
            'activation_pending',
            'other_staff_status',
            'owner_mismatch',
            'orphan_staff',
            'orphan_stall',
            'missing_pivot',
            'verification_pending',
            'verification_rejected',
            'invalid_verification',
        ], true)) {
            $column = match ($category) {
                'unassigned' => 'is_unassigned',
                'inactive_staff' => 'is_inactive_staff',
                'activation_pending' => 'is_activation_pending',
                'other_staff_status' => 'is_other_staff_status',
                'owner_mismatch' => 'is_owner_mismatch',
                'orphan_staff' => 'is_orphan_staff',
                'orphan_stall' => 'is_orphan_stall',
                'missing_pivot' => 'is_missing_pivot',
                'verification_pending' => 'is_verification_pending',
                'verification_rejected' => 'is_verification_rejected',
                default => 'is_invalid_verification',
            };

            return $query->where($column, 1);
        }

        return match ($category) {
            'request_integrity' => $query->whereIn('issue_type', [
                'pending_request_linked',
                'empty_pending_request',
                'unknown_request_status',
                'unknown_request_source',
            ]),
            'unresolved_stall_source' => $query->where(
                'issue_type',
                'unknown_reservation_stall_source'
            ),
            'stale_dates' => $query->where('issue_type', 'stale_dates'),
            'closed_exception' => $query->where('row_scope', 'closed'),
            'historical' => $query->where('row_scope', 'history'),
            default => $query,
        };
    }

    private function decorateIssue(object $issue): object
    {
        $labels = [];
        foreach ([
            'unassigned' => 'is_unassigned',
            'inactive_staff' => 'is_inactive_staff',
            'activation_pending' => 'is_activation_pending',
            'other_staff_status' => 'is_other_staff_status',
            'owner_mismatch' => 'is_owner_mismatch',
            'orphan_staff' => 'is_orphan_staff',
            'orphan_stall' => 'is_orphan_stall',
            'missing_pivot' => 'is_missing_pivot',
            'verification_pending' => 'is_verification_pending',
            'verification_rejected' => 'is_verification_rejected',
            'invalid_verification' => 'is_invalid_verification',
        ] as $category => $flag) {
            if ((int) ($issue->{$flag} ?? 0) === 1) {
                $labels[] = self::CATEGORIES[$category];
            }
        }

        if ($issue->issue_type !== null) {
            $labels[] = match ($issue->issue_type) {
                'pending_request_linked',
                'empty_pending_request',
                'unknown_request_status',
                'unknown_request_source',
                'unknown_reservation_status' => self::CATEGORIES['request_integrity'],
                'unknown_reservation_stall_source' => self::CATEGORIES['unresolved_stall_source'],
                'stale_dates' => self::CATEGORIES['stale_dates'],
                'missing_expected_reservation_stall' => self::CATEGORIES['missing_pivot'],
                'historical_assignment' => self::CATEGORIES['historical'],
                default => str_replace('_', ' ', ucfirst($issue->issue_type)),
            };
        }

        if ($issue->row_scope === 'closed') {
            $labels[] = self::CATEGORIES['closed_exception'];
        }

        $issue->issue_labels = array_values(array_unique($labels));
        $issue->manual_investigation = (int) ($issue->requires_manual_investigation ?? 0) === 1
            || in_array($issue->issue_type, [
                'pending_request_linked',
                'unknown_request_status',
                'unknown_request_source',
                'unknown_reservation_status',
                'unknown_reservation_stall_source',
            ], true);
        $issue->repair_source_reliable = (
            $issue->source_type === 'request'
            && $issue->row_scope === 'actionable'
            && $issue->request_status === ReservationRequest::STATUS_PENDING
            && $issue->stall_id !== null
        ) || (
            ! $issue->manual_investigation
            && (
                (int) ($issue->from_approved_request ?? 0) === 1
                || (
                    (int) ($issue->is_missing_pivot ?? 0) === 1
                    && (int) ($issue->from_additional_charge ?? 0) === 0
                    && (int) ($issue->from_approved_request ?? 0) === 0
                )
            )
        );

        return $issue;
    }

    private function staffOverview(): array
    {
        return [
            'active_activated' => MarketStaff::query()
                ->eligibleForResponsibilities()
                ->count(),
            'active_activation_pending' => MarketStaff::query()
                ->where('status', 'Active')
                ->where(function ($query): void {
                    $query->where('activation_required', true)
                        ->orWhereNull('activation_required');
                })
                ->count(),
            'inactive' => MarketStaff::query()
                ->where('status', 'Inactive')
                ->count(),
            'other_status' => MarketStaff::query()
                ->where(function ($query): void {
                    $query->whereNull('status')
                        ->orWhereNotIn('status', ['Active', 'Inactive']);
                })
                ->count(),
            'without_current_responsibilities' => $this->staffWithoutCurrentResponsibilitiesCount(),
        ];
    }

    private function staffWithoutCurrentResponsibilitiesCount(): int
    {
        return DB::table('market_staff as staff')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('stall as stalls')
                    ->whereColumn('stalls.staff_id', 'staff.staff_id');
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('reservation_request_stall as request_stalls')
                    ->join(
                        'reservation_requests as requests',
                        'requests.request_id',
                        '=',
                        'request_stalls.request_id'
                    )
                    ->whereColumn('request_stalls.responsible_staff_id', 'staff.staff_id')
                    ->where('requests.request_status', ReservationRequest::STATUS_PENDING);
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('reservation_stall as reservation_stalls')
                    ->join(
                        'reservation as reservations',
                        'reservations.reservation_id',
                        '=',
                        'reservation_stalls.reservation_id'
                    )
                    ->whereColumn(
                        'reservation_stalls.responsible_staff_id',
                        'staff.staff_id'
                    )
                    ->whereIn('reservations.reservation_status', ['Pending', 'Confirmed'])
                    ->where(function ($subquery): void {
                        $subquery->whereNull('reservations.contract_finalization_status')
                            ->orWhere(
                                'reservations.contract_finalization_status',
                                '!=',
                                Reservation::CONTRACT_FINALIZED
                            );
                    });
            })
            ->count();
    }

    private function summaryIndicators(): array
    {
        $indicators = [
            'pending_verification' => 0,
            'rejected_verification' => 0,
            'missing_endorsements' => 0,
            'awaiting_admin_review' => 0,
            'returned_for_correction' => 0,
            'approved_but_stale' => 0,
            'uninitialized_finalization_status' => 0,
        ];

        $indicators['uninitialized_finalization_status'] = DB::table('reservation')
            ->where('reservation_status', 'Confirmed')
            ->whereNull('contract_finalization_status')
            ->count();

        $verificationCounts = DB::table('reservation_stall as reservation_stalls')
            ->join(
                'reservation as reservations',
                'reservations.reservation_id',
                '=',
                'reservation_stalls.reservation_id'
            )
            ->where('reservations.reservation_status', 'Confirmed')
            ->whereNotNull('reservations.contract_finalization_status')
            ->where(
                'reservations.contract_finalization_status',
                '!=',
                Reservation::CONTRACT_FINALIZED
            )
            ->whereNotNull('reservation_stalls.responsible_staff_id')
            ->selectRaw("COALESCE(reservation_stalls.staff_verification_status, 'Pending') as verification_status")
            ->selectRaw('COUNT(*) as total')
            ->groupBy('verification_status')
            ->pluck('total', 'verification_status');

        $indicators['pending_verification'] = (int) ($verificationCounts->get('Pending') ?? 0);
        $indicators['rejected_verification'] = (int) ($verificationCounts->get('Rejected') ?? 0);

        Reservation::query()
            ->where('reservation_status', 'Confirmed')
            ->whereNotNull('contract_finalization_status')
            ->where(
                'contract_finalization_status',
                '!=',
                Reservation::CONTRACT_FINALIZED
            )
            ->select([
                'reservation_id',
                'start_date',
                'end_date',
                'rental_months',
                'total_amount',
                'reservation_status',
                'contract_finalization_status',
                'contract_finalized_at',
                'contract_finalized_by_name',
            ])
            ->orderBy('reservation_id')
            ->chunkById(100, function (Collection $reservations) use (&$indicators): void {
                $states = $this->rentalSummaryReview->statesFor($reservations);

                foreach ($states as $state) {
                    if ($state['status'] === 'Awaiting Staff Endorsements') {
                        $indicators['missing_endorsements']++;
                    } elseif ($state['status'] === 'Pending Admin Review') {
                        $indicators['awaiting_admin_review']++;
                    } elseif ($state['status'] === 'Returned for Correction') {
                        $indicators['returned_for_correction']++;
                    }

                    $currentCycle = collect($state['history'])->last();
                    if (
                        ($currentCycle['status'] ?? null) === 'Approved'
                        && $state['status'] !== 'Approved'
                    ) {
                        $indicators['approved_but_stale']++;
                    }
                }
            }, 'reservation_id');

        return $indicators;
    }
}
