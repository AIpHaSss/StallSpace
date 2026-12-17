<?php

namespace App\Services;

use App\Models\MarketStaff;
use App\Models\RentalContractRequirement;
use App\Models\RentalSummaryReviewCycle;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\ReservationStall;
use App\Models\Stall;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AdminReservationContractsReportService
{
    private const COMPLETED_REQUIREMENT_STATUSES = [
        RentalContractRequirement::STATUS_COMPLETED,
        RentalContractRequirement::LEGACY_STATUS_COMPLETE,
    ];

    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $requestStatuses = $this->countsByLabel(
            DB::table('reservation_requests')
                ->select('request_status as label')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('request_status')
                ->get()
        );
        $reservationStatuses = $this->countsByLabel(
            DB::table('reservation')
                ->selectRaw("COALESCE(reservation_status, 'Not recorded') as label")
                ->selectRaw('COUNT(*) as total')
                ->groupBy('reservation_status')
                ->get()
        );
        $contractStatuses = $this->countsByLabel(
            DB::table('reservation')
                ->selectRaw("COALESCE(contract_finalization_status, 'Not initialized') as label")
                ->selectRaw('COUNT(*) as total')
                ->groupBy('contract_finalization_status')
                ->get()
        );
        $verification = $this->currentVerificationCounts();
        $cycleStatuses = $this->latestReviewCycleCounts();
        $trendBuckets = $this->emptyTrendBuckets($from, $to);
        $requestActivity = $this->requestActivity($from, $to);
        $reservationActivity = $this->reservationActivity(
            $from,
            $to,
            $trendBuckets['unit'],
            $trendBuckets['rows']
        );
        $verificationActivity = $this->verificationActivity(
            $from,
            $to,
            $trendBuckets['unit'],
            $trendBuckets['rows']
        );
        $endorsementActivity = $this->endorsementActivity(
            $from,
            $to,
            $trendBuckets['unit'],
            $trendBuckets['rows']
        );
        $reviewActivity = $this->adminReviewActivity(
            $from,
            $to,
            $trendBuckets['unit'],
            $trendBuckets['rows']
        );
        $trends = $this->trends(
            $from,
            $to,
            $trendBuckets['unit'],
            $trendBuckets['rows']
        );
        $totalRequests = array_sum($requestStatuses);
        $totalReservations = array_sum($reservationStatuses);
        $currentContracts = $totalReservations
            - ($contractStatuses['Not initialized'] ?? 0);

        return [
            'metrics' => [
                'total_requests' => $totalRequests,
                'pending_requests' => $requestStatuses[ReservationRequest::STATUS_PENDING] ?? 0,
                'approved_requests' => $requestStatuses[ReservationRequest::STATUS_APPROVED] ?? 0,
                'rejected_requests' => $requestStatuses[ReservationRequest::STATUS_REJECTED] ?? 0,
                'requests_submitted_in_period' => $requestActivity['submitted'],
                'requests_approved_in_period' => $requestActivity['approved'],
                'requests_rejected_in_period' => $requestActivity['rejected'],
                'pending_requests_missing_responsibility' => $this->pendingRequestsMissingResponsibility(),
                'total_reservations' => $totalReservations,
                'reservations_by_date_in_period' => Reservation::query()
                    ->whereBetween('reservation_date', [
                        $from->toDateString(),
                        $to->toDateString(),
                    ])
                    ->count(),
                'confirmations_in_period' => $reservationActivity['confirmed'],
                'cancellations_in_period' => $reservationActivity['cancelled'],
                'completions_in_period' => $reservationActivity['completed'],
                'multi_stall_reservations' => $this->multiStallReservationCount(),
                'total_contracts' => $currentContracts,
                'finalized_contracts' => $contractStatuses[Reservation::CONTRACT_FINALIZED] ?? 0,
                'contracts_finalized_in_period' => Reservation::query()
                    ->whereNotNull('contract_finalized_at')
                    ->whereBetween('contract_finalized_at', [$from, $to])
                    ->count(),
                'awaiting_office_finalization' => $contractStatuses[
                    Reservation::CONTRACT_AWAITING_FINALIZATION
                ] ?? 0,
                'awaiting_signed_contract' => $this->reservationsAwaitingSignedContract(),
                'requirements_complete' => $this->reservationsWithCompleteRequirements(),
                'requirements_outstanding' => $this->reservationsWithOutstandingRequirements(),
                'verified_stall_responsibilities' => $verification['verified'],
                'pending_stall_verifications' => $verification['pending'],
                'rejected_stall_verifications' => $verification['rejected'],
                'unassigned_stall_responsibilities' => $verification['unassigned'],
                'verification_events' => $verificationActivity['total'],
                'verified_events' => $verificationActivity['verified'],
                'rejected_verification_events' => $verificationActivity['rejected'],
                'staff_endorsements' => $endorsementActivity['total'],
                'admin_summary_approvals' => $reviewActivity['approved'],
                'admin_summary_returns' => $reviewActivity['returned'],
            ],
            'request_statuses' => $this->breakdown(
                $requestStatuses,
                $totalRequests,
                ReservationRequest::STATUSES
            ),
            'reservation_statuses' => $this->breakdown(
                $reservationStatuses,
                $totalReservations,
                Reservation::STATUSES
            ),
            'contract_statuses' => $this->breakdown(
                $contractStatuses,
                $totalReservations,
                [
                    'Not initialized',
                    Reservation::CONTRACT_AWAITING_FINALIZATION,
                    Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
                    Reservation::CONTRACT_UNDER_VERIFICATION,
                    Reservation::CONTRACT_REQUIREMENTS_INCOMPLETE,
                    Reservation::CONTRACT_FINALIZED,
                ]
            ),
            'verification_statuses' => $this->breakdown(
                [
                    'Verified' => $verification['verified'],
                    'Pending' => $verification['pending'],
                    'Rejected' => $verification['rejected'],
                    'Unassigned' => $verification['unassigned'],
                    'Attribution needs review' => $verification['needs_review'],
                ],
                $verification['total'],
                ['Verified', 'Pending', 'Rejected', 'Unassigned', 'Attribution needs review']
            ),
            'latest_review_cycle_statuses' => $this->breakdown(
                $cycleStatuses,
                array_sum($cycleStatuses),
                [
                    RentalSummaryReviewCycle::STATUS_AWAITING_STAFF_ENDORSEMENTS,
                    RentalSummaryReviewCycle::STATUS_PENDING_ADMIN_REVIEW,
                    RentalSummaryReviewCycle::STATUS_APPROVED,
                    RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION,
                ]
            ),
            'requirement_types' => $this->requirementTypeBreakdown(),
            'verification_activity_by_staff' => $verificationActivity['staff'],
            'staff_endorsements_by_staff' => $endorsementActivity['staff'],
            'admin_review_activity_by_admin' => $reviewActivity['admins'],
            'trends' => $trends,
            'sections' => $this->sectionOptions(),
            'staff' => MarketStaff::query()
                ->select(['staff_id', 'first_name', 'last_name'])
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(),
            'request_staff_verification_supported' => false,
        ];
    }

    public function reservationDirectoryQuery(
        array $filters,
        CarbonImmutable $from,
        CarbonImmutable $to
    ): Builder {
        $query = Reservation::query()
            ->whereBetween('reservation_date', [
                $from->toDateString(),
                $to->toDateString(),
            ])
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'stalls:stall_id,stall_number,stall_location,map_id',
                'stallResponsibilities' => fn (Relation $responsibilities) => $responsibilities
                    ->select([
                        'reservation_id',
                        'stall_id',
                        'responsible_staff_id',
                        'staff_verification_status',
                        'staff_verified_by_id',
                        'staff_verified_by_name',
                        'staff_verified_at',
                    ])
                    ->with([
                        'responsibleStaff:staff_id,first_name,last_name',
                        'stall:stall_id,stall_number',
                    ]),
                'contractRequirements' => fn (Relation $requirements) => $requirements
                    ->select([
                        'id',
                        'reservation_id',
                        'requirement_type',
                        'status',
                        'verified_by_type',
                        'verified_at',
                    ]),
            ]);

        $this->applyReservationFilters($query, $filters);
        $this->applyReservationSearch($query, $filters['search'] ?? null);

        $sort = $filters['sort'] ?? 'reservation_date';
        $direction = $filters['direction'] ?? 'desc';

        if ($sort === 'stall_count') {
            $query->withCount('stalls')->orderBy('stalls_count', $direction);
        } else {
            $query->orderBy($sort, $direction);
        }

        return $query->orderBy('reservation_id');
    }

    public function requestDirectoryQuery(
        array $filters,
        CarbonImmutable $from,
        CarbonImmutable $to
    ): Builder {
        $query = ReservationRequest::query()
            ->whereBetween('submitted_at', [$from, $to])
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'staff:staff_id,first_name,last_name',
                'reviewer:admin_id,first_name,last_name',
                'reservation:reservation_id,reservation_status,contract_finalization_status',
                'stalls:stall_id,stall_number,stall_location,map_id',
                'stallResponsibilities' => fn (Relation $responsibilities) => $responsibilities
                    ->select([
                        'request_id',
                        'stall_id',
                        'responsible_staff_id',
                        'monthly_rental_rate',
                        'rental_amount',
                    ])
                    ->with([
                        'stall:stall_id,stall_number,stall_location,map_id',
                        'responsibleStaff:staff_id,first_name,last_name',
                    ]),
            ]);

        $this->applyRequestFilters($query, $filters);
        $this->applyRequestSearch($query, $filters['search'] ?? null);

        $sort = $filters['request_sort'] ?? 'submitted_at';
        $direction = $filters['direction'] ?? 'desc';

        return $query
            ->orderBy($sort, $direction)
            ->orderBy('request_id');
    }

    public function presentReservation(
        Reservation $reservation,
        ?ReservationRequest $request,
        ?string $latestReviewCycleStatus
    ): array {
        $responsibilities = $reservation->stallResponsibilities;
        $verified = $responsibilities
            ->filter(fn (ReservationStall $responsibility): bool => $responsibility->isVerified())
            ->count();
        $requirementCount = $reservation->contractRequirements->count();
        $completedRequirements = $reservation->contractRequirements
            ->filter(fn (RentalContractRequirement $requirement): bool => $requirement->isCompleted())
            ->count();
        $signedContract = $reservation->contractRequirements
            ->firstWhere('requirement_type', 'Signed Rental Contract');
        $stallNames = $reservation->stalls
            ->sortBy('stall_number')
            ->map(fn (Stall $stall): string => (string) $stall->stall_number)
            ->values()
            ->all();
        $sections = $reservation->stalls
            ->map(fn (Stall $stall): ?string => $stall->section)
            ->filter()
            ->unique()
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
        $responsibilityRows = $responsibilities
            ->sortBy('stall_id')
            ->map(fn (ReservationStall $responsibility): array => [
                'stall' => $responsibility->stall?->stall_number
                    ?? 'Stall #'.$responsibility->stall_id,
                'responsible_staff' => $responsibility->responsibleStaff?->full_name
                    ?? 'Unassigned',
                'verification' => $responsibility->isVerified()
                    ? 'Verified by '.$responsibility->staff_verified_by_name
                    : ($responsibility->staff_verification_status ?: 'Pending'),
            ])
            ->values()
            ->all();
        $rates = $responsibilities
            ->sortBy('stall_id')
            ->map(fn (ReservationStall $responsibility): string =>
                ($responsibility->stall?->stall_number ?? 'Stall #'.$responsibility->stall_id)
                .': '.$this->formatSavedRate($responsibility->monthly_rental_rate)
            )
            ->values()
            ->all();

        return [
            'reservation_id' => (int) $reservation->reservation_id,
            'reference' => $reservation->code,
            'vendor' => $reservation->vendor?->business_name
                ?: $reservation->vendor?->full_name
                ?: 'Vendor not recorded',
            'business_name' => $reservation->vendor?->business_name ?: 'Not recorded',
            'stall_count' => count($stallNames),
            'stalls' => $stallNames,
            'sections' => $sections,
            'reservation_date' => $reservation->reservation_date?->format('M j, Y'),
            'request_submitted_at' => $request?->submitted_at?->format('M j, Y g:i A'),
            'reservation_status' => $reservation->reservation_status ?: 'Not recorded',
            'request_status' => $request?->request_status ?? 'No linked request',
            'verification_progress' => $responsibilities->isEmpty()
                ? 'No stall verification rows'
                : $verified.' of '.$responsibilities->count().' stalls verified',
            'verification_rows' => $responsibilityRows,
            'contract_status' => $reservation->contract_finalization_status
                ?: 'Not initialized',
            'review_cycle_status' => $latestReviewCycleStatus ?: 'No review cycle',
            'requirements_progress' => $requirementCount === 0
                ? 'No checklist recorded'
                : $completedRequirements.' of '.$requirementCount.' complete',
            'signed_contract_status' => $signedContract
                ? $signedContract->displayStatus()
                : 'Requirement not recorded',
            'total_amount' => (float) $reservation->total_amount,
            'saved_monthly_rates' => $rates,
            'contract_finalized_at' => $reservation->contract_finalized_at?->format('M j, Y g:i A'),
        ];
    }

    public function presentRequest(ReservationRequest $request): array
    {
        $responsibilities = $request->stallResponsibilities;
        $stallRows = $responsibilities
            ->sortBy('stall_id')
            ->map(fn ($responsibility): array => [
                'stall' => $responsibility->stall?->stall_number
                    ?? 'Stall #'.$responsibility->stall_id,
                'responsible_staff' => $responsibility->responsibleStaff?->full_name
                    ?? 'Unassigned',
                'saved_rate' => $this->formatSavedRate($responsibility->monthly_rental_rate),
            ])
            ->values()
            ->all();

        return [
            'request_id' => (int) $request->request_id,
            'reference' => 'Request #'.$request->request_id,
            'vendor' => $request->vendor?->business_name
                ?: $request->vendor?->full_name
                ?: 'Vendor not recorded',
            'source' => $request->request_source ?: ReservationRequest::SOURCE_STAFF,
            'coordinator' => $request->staff?->full_name ?: 'Not recorded',
            'stall_count' => $responsibilities->count(),
            'stall_rows' => $stallRows,
            'reservation_date' => $request->reservation_date?->format('M j, Y'),
            'submitted_at' => $request->submitted_at?->format('M j, Y g:i A'),
            'reviewed_at' => $request->reviewed_at?->format('M j, Y g:i A'),
            'request_status' => $request->request_status ?: 'Not recorded',
            'reviewer' => $request->reviewer?->full_name ?: 'Not reviewed',
            'reservation_reference' => $request->reservation?->code
                ?? ($request->reservation_id === null
                    ? 'No reservation created'
                    : 'Reservation #'.$request->reservation_id),
        ];
    }

    /**
     * @return array{request: Collection, cycles: Collection}
     */
    public function relatedReservationData(Collection $reservations): array
    {
        $ids = $reservations
            ->pluck('reservation_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return ['request' => collect(), 'cycles' => collect()];
        }

        $requests = ReservationRequest::query()
            ->select([
                'request_id',
                'reservation_id',
                'request_status',
                'request_source',
                'submitted_at',
                'reviewed_at',
            ])
            ->whereIn('reservation_id', $ids)
            ->get()
            ->keyBy('reservation_id');

        $cycles = DB::table('rental_summary_review_cycles as cycles')
            ->joinSub(
                DB::table('rental_summary_review_cycles')
                    ->select('reservation_id')
                    ->selectRaw('MAX(cycle_number) as latest_cycle_number')
                    ->whereIn('reservation_id', $ids)
                    ->groupBy('reservation_id'),
                'latest',
                function ($join): void {
                    $join->on('latest.reservation_id', '=', 'cycles.reservation_id')
                        ->on('latest.latest_cycle_number', '=', 'cycles.cycle_number');
                }
            )
            ->get([
                'cycles.reservation_id',
                'cycles.status',
            ])
            ->pluck('status', 'reservation_id');

        return ['request' => $requests, 'cycles' => $cycles];
    }

    private function requestActivity(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $base = DB::table('reservation_requests')
            ->whereNotNull('reviewed_at')
            ->whereBetween('reviewed_at', [$from, $to]);

        return [
            'submitted' => DB::table('reservation_requests')
                ->whereBetween('submitted_at', [$from, $to])
                ->count(),
            'approved' => (clone $base)
                ->where('request_status', ReservationRequest::STATUS_APPROVED)
                ->count(),
            'rejected' => (clone $base)
                ->where('request_status', ReservationRequest::STATUS_REJECTED)
                ->count(),
        ];
    }

    private function pendingRequestsMissingResponsibility(): int
    {
        return DB::table('reservation_requests as requests')
            ->where('requests.request_status', ReservationRequest::STATUS_PENDING)
            ->where(function ($query): void {
                $query->whereNotExists(function ($subquery): void {
                    $subquery->selectRaw('1')
                        ->from('reservation_request_stall as request_stalls')
                        ->whereColumn('request_stalls.request_id', 'requests.request_id');
                })->orWhereExists(function ($subquery): void {
                    $subquery->selectRaw('1')
                        ->from('reservation_request_stall as request_stalls')
                        ->whereColumn('request_stalls.request_id', 'requests.request_id')
                        ->whereNull('request_stalls.responsible_staff_id');
                });
            })
            ->count();
    }

    private function multiStallReservationCount(): int
    {
        $multiStallReservations = DB::table('reservation_stall')
            ->select('reservation_id')
            ->groupBy('reservation_id')
            ->havingRaw('COUNT(*) > 1');

        return DB::query()
            ->fromSub($multiStallReservations, 'multi_stall_reservations')
            ->count();
    }

    private function reservationsAwaitingSignedContract(): int
    {
        return DB::table('reservation as reservations')
            ->where('reservations.reservation_status', 'Confirmed')
            ->whereNotNull('reservations.contract_finalization_status')
            ->where(
                'reservations.contract_finalization_status',
                '<>',
                Reservation::CONTRACT_FINALIZED
            )
            ->where(function ($query): void {
                $query->whereNotExists(function ($missing): void {
                    $missing->selectRaw('1')
                        ->from('rental_contract_requirements as requirements')
                        ->whereColumn(
                            'requirements.reservation_id',
                            'reservations.reservation_id'
                        )
                        ->where('requirements.requirement_type', 'Signed Rental Contract');
                })->orWhereExists(function ($incomplete): void {
                    $incomplete->selectRaw('1')
                        ->from('rental_contract_requirements as requirements')
                        ->whereColumn(
                            'requirements.reservation_id',
                            'reservations.reservation_id'
                        )
                        ->where('requirements.requirement_type', 'Signed Rental Contract');
                    $this->whereRequirementIncomplete($incomplete, 'requirements');
                });
            })
            ->count();
    }

    private function reservationsWithCompleteRequirements(): int
    {
        return DB::table('reservation as reservations')
            ->whereNotNull('reservations.contract_finalization_status')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('rental_contract_requirements as requirements')
                    ->whereColumn(
                        'requirements.reservation_id',
                        'reservations.reservation_id'
                    );
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('rental_contract_requirements as requirements')
                    ->whereColumn(
                        'requirements.reservation_id',
                        'reservations.reservation_id'
                    );
                $this->whereRequirementIncomplete($query, 'requirements');
            })
            ->count();
    }

    private function reservationsWithOutstandingRequirements(): int
    {
        return DB::table('reservation as reservations')
            ->where('reservations.reservation_status', 'Confirmed')
            ->whereNotNull('reservations.contract_finalization_status')
            ->where(
                'reservations.contract_finalization_status',
                '<>',
                Reservation::CONTRACT_FINALIZED
            )
            ->where(function ($query): void {
                $query->whereNotExists(function ($requirements): void {
                    $requirements->selectRaw('1')
                        ->from('rental_contract_requirements as items')
                        ->whereColumn(
                            'items.reservation_id',
                            'reservations.reservation_id'
                        );
                })->orWhereExists(function ($requirements): void {
                    $requirements->selectRaw('1')
                        ->from('rental_contract_requirements as items')
                        ->whereColumn(
                            'items.reservation_id',
                            'reservations.reservation_id'
                        );
                    $this->whereRequirementIncomplete($requirements, 'items');
                });
            })
            ->count();
    }

    private function whereRequirementIncomplete($query, string $table): void
    {
        $query->where(function ($incomplete) use ($table): void {
            $incomplete
                ->whereNull($table.'.status')
                ->orWhereNotIn($table.'.status', self::COMPLETED_REQUIREMENT_STATUSES)
                ->orWhereNull($table.'.verified_at')
                ->orWhereNull($table.'.verified_by_type');
        });
    }

    private function currentVerificationCounts(): array
    {
        $counts = [
            'total' => 0,
            'verified' => 0,
            'pending' => 0,
            'rejected' => 0,
            'unassigned' => 0,
            'needs_review' => 0,
        ];
        DB::table('reservation_stall as assignments')
            ->join(
                'reservation as reservations',
                'reservations.reservation_id',
                '=',
                'assignments.reservation_id'
            )
            ->where('reservations.reservation_status', 'Confirmed')
            ->select([
                'assignments.responsible_staff_id',
                'assignments.staff_verification_status',
                'assignments.staff_verified_by_id',
                'assignments.staff_verified_by_name',
                'assignments.staff_verified_at',
            ])
            ->orderBy('reservations.reservation_id')
            ->orderBy('assignments.stall_id')
            ->cursor()
            ->each(function (object $row) use (&$counts): void {
                $counts['total']++;
                if ($row->responsible_staff_id === null) {
                    $counts['unassigned']++;

                    return;
                }

                $sameVerifier = $row->staff_verified_by_id !== null
                    && (int) $row->staff_verified_by_id
                        === (int) $row->responsible_staff_id;
                $hasVerificationSnapshot = $sameVerifier
                    && $row->staff_verified_at !== null
                    && filled($row->staff_verified_by_name);

                if (
                    $row->staff_verification_status === ReservationStall::VERIFICATION_VERIFIED
                    && $hasVerificationSnapshot
                ) {
                    $counts['verified']++;
                } elseif (
                    $row->staff_verification_status === ReservationStall::VERIFICATION_REJECTED
                    && $hasVerificationSnapshot
                ) {
                    $counts['rejected']++;
                } elseif (
                    $row->staff_verification_status === null
                    || $row->staff_verification_status === ReservationStall::VERIFICATION_PENDING
                ) {
                    $counts['pending']++;
                } else {
                    $counts['needs_review']++;
                }
            });

        return $counts;
    }

    private function latestReviewCycleCounts(): array
    {
        $latest = DB::table('rental_summary_review_cycles')
            ->select('reservation_id')
            ->selectRaw('MAX(cycle_number) as latest_cycle_number')
            ->groupBy('reservation_id');

        return $this->countsByLabel(
            DB::table('rental_summary_review_cycles as cycles')
                ->joinSub(
                    $latest,
                    'latest',
                    fn ($join) => $join
                        ->on('latest.reservation_id', '=', 'cycles.reservation_id')
                        ->on('latest.latest_cycle_number', '=', 'cycles.cycle_number')
                )
                ->select('cycles.status as label')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('cycles.status')
                ->get()
        );
    }

    private function requirementTypeBreakdown(): array
    {
        return DB::table('rental_contract_requirements')
            ->select('requirement_type')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw(
                'SUM(CASE WHEN status IN (?, ?) AND verified_at IS NOT NULL '
                .'AND verified_by_type IS NOT NULL THEN 1 ELSE 0 END) as completed',
                self::COMPLETED_REQUIREMENT_STATUSES
            )
            ->groupBy('requirement_type')
            ->orderBy('requirement_type')
            ->get()
            ->map(fn ($row): array => [
                'type' => $row->requirement_type,
                'total' => (int) $row->total,
                'completed' => (int) $row->completed,
                'outstanding' => (int) $row->total - (int) $row->completed,
            ])
            ->all();
    }

    private function reservationActivity(
        CarbonImmutable $from,
        CarbonImmutable $to,
        string $unit,
        array &$buckets
    ): array
    {
        $events = [
            'Confirmed' => 0,
            'Cancelled' => 0,
            'Completed' => 0,
        ];
        DB::table('audit_logs')
            ->where('module', 'Reservations')
            ->where('action', 'status_updated')
            ->whereBetween('created_at', [$from, $to])
            ->where(function ($query): void {
                $query->where('description', 'Changed reservation status to Confirmed.')
                    ->orWhere('description', 'Changed reservation status to Cancelled.')
                    ->orWhere('description', 'Changed reservation status to Completed.');
            })
            ->select(['description', 'created_at'])
            ->orderBy('audit_id')
            ->cursor()
            ->each(function (object $row) use (&$events, &$buckets, $unit): void {
                if (preg_match('/^Changed reservation status to (Confirmed|Cancelled|Completed)\.$/', $row->description, $matches)) {
                    $events[$matches[1]]++;
                    $series = match ($matches[1]) {
                        'Confirmed' => 'reservations_confirmed',
                        'Cancelled' => 'reservations_cancelled',
                        'Completed' => 'reservations_completed',
                    };
                    $this->incrementTrend($buckets, $row->created_at, $series, $unit);
                }
            });

        return [
            'confirmed' => $events['Confirmed'],
            'cancelled' => $events['Cancelled'],
            'completed' => $events['Completed'],
        ];
    }

    private function verificationActivity(
        CarbonImmutable $from,
        CarbonImmutable $to,
        string $unit,
        array &$buckets
    ): array
    {
        $counts = ['total' => 0, 'verified' => 0, 'rejected' => 0];
        $staff = [];

        DB::table('audit_logs')
            ->where('module', 'Rental Stall Verification')
            ->where('action', 'reservation_stall_verification_updated')
            ->whereBetween('created_at', [$from, $to])
            ->select(['actor_type', 'actor_id', 'actor_name', 'description', 'created_at'])
            ->orderBy('audit_id')
            ->cursor()
            ->each(function (object $row) use (&$counts, &$staff, &$buckets, $unit): void {
                if (! preg_match(
                    '/status changed from .* to (Verified|Rejected)\./',
                    (string) $row->description,
                    $matches
                )) {
                    return;
                }

                $status = $matches[1];
                $counts['total']++;
                $counts[$status === 'Verified' ? 'verified' : 'rejected']++;
                $actorType = $row->actor_type ?: 'unknown';
                $actorName = trim((string) $row->actor_name);
                $actorId = $row->actor_id === null ? null : (int) $row->actor_id;
                $key = $actorType.'|'.($actorId ?? mb_strtolower($actorName ?: 'unknown'));
                $staff[$key] ??= [
                    'name' => $actorName !== ''
                        ? $actorName
                        : ucfirst(str_replace('_', ' ', $actorType))
                            .($actorId === null ? '' : ' #'.$actorId),
                    'type' => $actorType,
                    'verified' => 0,
                    'rejected' => 0,
                    'events' => 0,
                ];
                $staff[$key][$status === 'Verified' ? 'verified' : 'rejected']++;
                $staff[$key]['events']++;
                $this->incrementTrend(
                    $buckets,
                    $row->created_at,
                    'staff_verification_events',
                    $unit
                );
            });

        return [
            ...$counts,
            'staff' => collect($staff)->sortByDesc('events')->values()->all(),
        ];
    }

    private function endorsementActivity(
        CarbonImmutable $from,
        CarbonImmutable $to,
        string $unit,
        array &$buckets
    ): array
    {
        $staff = [];
        $total = 0;
        DB::table('rental_summary_staff_endorsements')
            ->whereBetween('submitted_at', [$from, $to])
            ->select(['staff_id', 'staff_name', 'submitted_at'])
            ->orderBy('endorsement_id')
            ->cursor()
            ->each(function (object $row) use (&$staff, &$total, &$buckets, $unit): void {
                $total++;
                $key = (int) $row->staff_id;
                $staff[$key] ??= [
                    'staff_id' => $key,
                    'name' => $row->staff_name,
                    'endorsements' => 0,
                ];
                $staff[$key]['endorsements']++;
                $this->incrementTrend(
                    $buckets,
                    $row->submitted_at,
                    'staff_endorsements',
                    $unit
                );
            });

        return [
            'total' => $total,
            'staff' => collect($staff)->sortByDesc('endorsements')->values()->all(),
        ];
    }

    private function adminReviewActivity(
        CarbonImmutable $from,
        CarbonImmutable $to,
        string $unit,
        array &$buckets
    ): array
    {
        $counts = ['approved' => 0, 'returned' => 0];
        $admins = [];
        DB::table('rental_summary_review_cycles')
            ->whereNotNull('decided_at')
            ->whereBetween('decided_at', [$from, $to])
            ->whereIn('status', [
                RentalSummaryReviewCycle::STATUS_APPROVED,
                RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION,
            ])
            ->select(['status', 'decided_at', 'admin_id', 'admin_name'])
            ->orderBy('cycle_id')
            ->cursor()
            ->each(function (object $row) use (&$counts, &$admins, &$buckets, $unit): void {
                $approved = $row->status === RentalSummaryReviewCycle::STATUS_APPROVED;
                $outcome = $approved ? 'approved' : 'returned';
                $counts[$outcome]++;
                $key = $row->admin_id === null
                    ? 'unknown|'.mb_strtolower((string) $row->admin_name)
                    : (string) $row->admin_id;
                $admins[$key] ??= [
                    'name' => filled($row->admin_name)
                        ? $row->admin_name
                        : ($row->admin_id === null
                            ? 'Reviewer not recorded'
                            : 'Admin #'.$row->admin_id),
                    'decisions' => 0,
                    'approved' => 0,
                    'returned' => 0,
                ];
                $admins[$key]['decisions']++;
                $admins[$key][$outcome]++;
                $this->incrementTrend(
                    $buckets,
                    $row->decided_at,
                    $approved ? 'admin_summary_approvals' : 'admin_summary_returns',
                    $unit
                );
            });

        return [
            ...$counts,
            'admins' => collect($admins)->sortByDesc('decisions')->values()->all(),
        ];
    }

    private function emptyTrendBuckets(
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
                'period' => $unit === 'month' ? $cursor->format('M Y') : $cursor->format('M j, Y'),
                'requests_submitted' => 0,
                'requests_approved' => 0,
                'requests_rejected' => 0,
                'reservations_confirmed' => 0,
                'reservations_cancelled' => 0,
                'reservations_completed' => 0,
                'staff_verification_events' => 0,
                'staff_endorsements' => 0,
                'admin_summary_approvals' => 0,
                'admin_summary_returns' => 0,
                'contracts_finalized' => 0,
            ];
            $cursor = $unit === 'month' ? $cursor->addMonth() : $cursor->addDay();
        }

        return ['unit' => $unit, 'rows' => $buckets];
    }

    private function trends(
        CarbonImmutable $from,
        CarbonImmutable $to,
        string $unit,
        array &$buckets
    ): array {
        $this->addTrendDates(
            DB::table('reservation_requests')
                ->whereBetween('submitted_at', [$from, $to])
                ->select('submitted_at as event_at')
                ->cursor(),
            'requests_submitted',
            $unit,
            $buckets
        );
        foreach ([
            ReservationRequest::STATUS_APPROVED => 'requests_approved',
            ReservationRequest::STATUS_REJECTED => 'requests_rejected',
        ] as $status => $series) {
            $this->addTrendDates(
                DB::table('reservation_requests')
                    ->where('request_status', $status)
                    ->whereBetween('reviewed_at', [$from, $to])
                    ->select('reviewed_at as event_at')
                    ->cursor(),
                $series,
                $unit,
                $buckets
            );
        }

        $this->addTrendDates(
            Reservation::query()
                ->whereNotNull('contract_finalized_at')
                ->whereBetween('contract_finalized_at', [$from, $to])
                ->select('contract_finalized_at as event_at')
                ->cursor(),
            'contracts_finalized',
            $unit,
            $buckets
        );

        return ['unit' => $unit, 'rows' => array_values($buckets)];
    }

    private function addTrendDates(
        iterable $rows,
        string $series,
        string $unit,
        array &$buckets
    ): void {
        foreach ($rows as $row) {
            $this->incrementTrend($buckets, $row->event_at, $series, $unit);
        }
    }

    private function incrementTrend(
        array &$buckets,
        mixed $dateValue,
        string $series,
        string $unit
    ): void {
        if (! is_string($dateValue) || $dateValue === '') {
            return;
        }

        $date = CarbonImmutable::parse($dateValue, config('app.timezone', 'Asia/Manila'));
        $key = $unit === 'month' ? $date->format('Y-m') : $date->format('Y-m-d');

        if (isset($buckets[$key])) {
            $buckets[$key][$series]++;
        }
    }

    private function applyReservationFilters(Builder $query, array $filters): void
    {
        if (filled($filters['reservation_status'] ?? null)) {
            $query->where('reservation_status', $filters['reservation_status']);
        }

        if (filled($filters['request_status'] ?? null)) {
            $query->whereExists(function ($subquery) use ($filters): void {
                $subquery->selectRaw('1')
                    ->from('reservation_requests')
                    ->whereColumn(
                        'reservation_requests.reservation_id',
                        'reservation.reservation_id'
                    )
                    ->where('reservation_requests.request_status', $filters['request_status']);
            });
        }

        if (filled($filters['section'] ?? null)) {
            $this->whereSection($query, $filters['section']);
        }

        if (filled($filters['staff_id'] ?? null)) {
            $query->whereHas(
                'stallResponsibilities',
                fn (Builder $assignments) => $assignments->where(
                    'responsible_staff_id',
                    $filters['staff_id']
                )
            );
        }

        if (filled($filters['contract_status'] ?? null)) {
            if ($filters['contract_status'] === 'not-initialized') {
                $query->whereNull('contract_finalization_status');
            } else {
                $query->where(
                    'contract_finalization_status',
                    $filters['contract_status']
                );
            }
        }

        if (filled($filters['multi_stall'] ?? null)) {
            $filters['multi_stall'] === 'yes'
                ? $query->has('stalls', '>', 1)
                : $query->has('stalls', '<=', 1);
        }
    }

    private function applyReservationSearch(Builder $query, mixed $searchValue): void
    {
        if (! filled($searchValue)) {
            return;
        }

        $search = '%'.trim((string) $searchValue).'%';
        $id = null;
        if (preg_match('/^RES-(\d+)$/i', trim((string) $searchValue), $matches)) {
            $id = (int) $matches[1] - 1000;
        } elseif (ctype_digit(trim((string) $searchValue))) {
            $id = (int) $searchValue;
        }

        $query->where(function (Builder $searchQuery) use ($search, $id): void {
            $searchQuery->whereHas('vendor', function (Builder $vendorQuery) use ($search): void {
                $vendorQuery->where('first_name', 'like', $search)
                    ->orWhere('middle_name', 'like', $search)
                    ->orWhere('last_name', 'like', $search)
                    ->orWhere('business_name', 'like', $search);
            });
            if ($id !== null && $id > 0) {
                $searchQuery->orWhere('reservation_id', $id);
            }
            $searchQuery->orWhereHas(
                'stalls',
                fn (Builder $stalls) => $stalls->where('stall_number', 'like', $search)
            );
        });
    }

    private function applyRequestFilters(Builder $query, array $filters): void
    {
        if (filled($filters['request_status'] ?? null)) {
            $query->where('request_status', $filters['request_status']);
        }

        if (filled($filters['reservation_status'] ?? null)) {
            $query->whereHas(
                'reservation',
                fn (Builder $reservation) => $reservation->where(
                    'reservation_status',
                    $filters['reservation_status']
                )
            );
        }

        if (filled($filters['section'] ?? null)) {
            $this->whereSection($query, $filters['section'], 'stalls');
        }

        if (filled($filters['staff_id'] ?? null)) {
            $query->whereHas(
                'stallResponsibilities',
                fn (Builder $assignments) => $assignments->where(
                    'responsible_staff_id',
                    $filters['staff_id']
                )
            );
        }

        if (filled($filters['contract_status'] ?? null)) {
            $query->whereHas('reservation', function (Builder $reservation) use ($filters): void {
                if ($filters['contract_status'] === 'not-initialized') {
                    $reservation->whereNull('contract_finalization_status');
                } else {
                    $reservation->where(
                        'contract_finalization_status',
                        $filters['contract_status']
                    );
                }
            });
        }

        if (filled($filters['multi_stall'] ?? null)) {
            $filters['multi_stall'] === 'yes'
                ? $query->has('stalls', '>', 1)
                : $query->has('stalls', '<=', 1);
        }
    }

    private function applyRequestSearch(Builder $query, mixed $searchValue): void
    {
        if (! filled($searchValue)) {
            return;
        }

        $search = '%'.trim((string) $searchValue).'%';
        $query->where(function (Builder $searchQuery) use ($search, $searchValue): void {
            $searchQuery->whereHas('vendor', function (Builder $vendorQuery) use ($search): void {
                $vendorQuery->where('first_name', 'like', $search)
                    ->orWhere('middle_name', 'like', $search)
                    ->orWhere('last_name', 'like', $search)
                    ->orWhere('business_name', 'like', $search);
            });
            if (ctype_digit(trim((string) $searchValue))) {
                $searchQuery->orWhere('request_id', (int) $searchValue);
            }
            $searchQuery->orWhereHas(
                'stalls',
                fn (Builder $stalls) => $stalls->where('stall_number', 'like', $search)
            );
        });
    }

    private function whereSection(
        Builder $query,
        string $section,
        string $relation = 'stalls'
    ): void {
        $query->whereHas($relation, function (Builder $stalls) use ($section): void {
            if ($section === 'Ground Floor') {
                $stalls->where(function (Builder $groundFloor): void {
                    $groundFloor->where('stall_location', 'Ground Floor')
                        ->orWhere(function (Builder $mapped): void {
                            $mapped->whereNull('stall_location')
                                ->where('map_id', 'like', 'GF-%');
                        });
                });

                return;
            }

            if ($section === 'Unspecified section') {
                $stalls->where(function (Builder $unspecified): void {
                    $unspecified->whereNull('stall_location')
                        ->where(function (Builder $notGroundFloor): void {
                            $notGroundFloor->whereNull('map_id')
                                ->orWhere('map_id', 'not like', 'GF-%');
                        });
                });

                return;
            }

            $stalls->where('stall_location', $section);
        });
    }

    private function sectionOptions(): array
    {
        return DB::table('stall')
            ->distinct()
            ->select(['stall_location', 'map_id'])
            ->orderBy('stall_location')
            ->orderBy('map_id')
            ->get()
            ->map(fn (object $stall): string => filled($stall->stall_location)
                ? (string) $stall->stall_location
                : (str_starts_with((string) $stall->map_id, 'GF-')
                    ? 'Ground Floor'
                    : 'Unspecified section'))
            ->unique()
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    private function countsByLabel(Collection $rows): array
    {
        return $rows->mapWithKeys(fn ($row): array => [
            ($row->label ?: 'Not recorded') => (int) $row->total,
        ])->all();
    }

    private function breakdown(array $counts, int $denominator, array $knownLabels): array
    {
        $labels = array_values(array_unique(array_merge($knownLabels, array_keys($counts))));

        return collect($labels)
            ->map(fn (string $label): array => [
                'label' => $label,
                'total' => (int) ($counts[$label] ?? 0),
                'percentage' => $denominator > 0
                    ? round(($counts[$label] ?? 0) / $denominator * 100, 1)
                    : 0.0,
            ])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    private function formatSavedRate(mixed $rate): string
    {
        return $rate === null
            ? 'Monthly rate not recorded'
            : '₱'.number_format((float) $rate, 2).' / month';
    }
}
