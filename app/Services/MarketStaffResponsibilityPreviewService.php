<?php

namespace App\Services;

use App\Models\DelinquencyCase;
use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\ReservationRequestStall;
use App\Models\ReservationStall;
use App\Models\VendorApprovalRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class MarketStaffResponsibilityPreviewService
{
    public function __construct(
        private readonly RentalSummaryReviewService $rentalSummaryReviews
    ) {}

    public function preview(MarketStaff $staff, bool $lock = false): array
    {
        $staffId = (int) $staff->staff_id;
        $vendorsQuery = $staff->vendors()->orderBy('vendor_id');
        $stallsQuery = $staff->stalls()->orderBy('stall_id');
        if ($lock) {
            $vendorsQuery->lockForUpdate();
            $stallsQuery->lockForUpdate();
        }
        $vendors = $vendorsQuery->get();
        $stalls = $stallsQuery->get();

        $blocksQuery = DB::table('market_staff_blocks')
            ->where('staff_id', $staffId)
            ->orderBy('block_number');
        if ($lock) {
            $blocksQuery->lockForUpdate();
        }
        $blocks = $blocksQuery->get();

        $requestQuery = ReservationRequestStall::query()
            ->with(['request', 'stall'])
            ->whereHas(
                'request',
                fn (Builder $query): Builder => $query
                    ->where('request_status', ReservationRequest::STATUS_PENDING)
            )
            ->where(function (Builder $query) use ($staffId): void {
                $query->where('responsible_staff_id', $staffId)
                    ->orWhereHas(
                        'stall',
                        fn (Builder $stall): Builder => $stall->where('staff_id', $staffId)
                    );
            })
            ->orderBy('request_id')
            ->orderBy('stall_id');
        if ($lock) {
            $requestQuery->lockForUpdate();
        }
        $requestResponsibilities = $requestQuery->get();

        $reservationQuery = ReservationStall::query()
            ->with(['reservation', 'stall'])
            ->where(function (Builder $query) use ($staffId): void {
                $query->where('responsible_staff_id', $staffId)
                    ->orWhereHas(
                        'stall',
                        fn (Builder $stall): Builder => $stall->where('staff_id', $staffId)
                    );
            })
            ->whereHas('reservation', function (Builder $query): void {
                $query->where(function (Builder $status): void {
                    $status->whereNull('contract_finalization_status')
                        ->orWhere(
                            'contract_finalization_status',
                            '!=',
                            Reservation::CONTRACT_FINALIZED
                        );
                });
            })
            ->orderBy('reservation_id')
            ->orderBy('stall_id');
        if ($lock) {
            $reservationQuery->lockForUpdate();
        }
        $unfinalizedResponsibilities = $reservationQuery->get();

        $pendingVendorRequestsQuery = VendorApprovalRequest::query()
            ->with('vendor')
            ->where('staff_id', $staffId)
            ->where('status', 'Pending')
            ->orderBy('request_id');
        if ($lock) {
            $pendingVendorRequestsQuery->lockForUpdate();
        }
        $pendingVendorRequests = $pendingVendorRequestsQuery->get();

        $reviewReservationIds = $unfinalizedResponsibilities
            ->filter(fn (ReservationStall $row): bool => $row->reservation !== null)
            ->pluck('reservation_id')
            ->unique()
            ->values();
        $reviewReservations = $reviewReservationIds->isEmpty()
            ? collect()
            : Reservation::query()
                ->whereIn('reservation_id', $reviewReservationIds)
                ->where('reservation_status', 'Confirmed')
                ->whereHas('rentalSummaryReviewCycles')
                ->with('rentalSummaryReviewCycles')
                ->orderBy('reservation_id')
                ->get();
        $reviewStates = $this->rentalSummaryReviews->statesFor($reviewReservations);
        $rentalSummaryReviews = $reviewReservations
            ->map(function (Reservation $reservation) use ($reviewStates): array {
                $state = $reviewStates[$reservation->reservation_id] ?? [];
                $currentCycle = collect($state['history'] ?? [])->last();
                $outstanding = collect($state['staff_progress'] ?? [])
                    ->filter(fn (array $progress): bool => $progress['status'] !== 'Submitted')
                    ->values();

                return [
                    'reservation_id' => (int) $reservation->reservation_id,
                    'cycle_number' => $state['cycle_number'] ?? null,
                    'cycle_status' => $currentCycle['status'] ?? null,
                    'status' => $state['status'] ?? null,
                    'staff_progress' => $state['staff_progress'] ?? [],
                    'outstanding' => $outstanding,
                ];
            })
            ->values();

        $delinquencyQuery = DelinquencyCase::query()
            ->with([
                'vendor',
                'reservation.stallResponsibilities.stall',
                'operationalStaff',
            ])
            ->where('case_status', '!=', 'Resolved')
            ->where(function (Builder $query) use ($staffId): void {
                $query->where('operational_staff_id', $staffId)
                    ->orWhere(function (Builder $legacy) use ($staffId): void {
                        $legacy->whereNull('operational_staff_id')
                            ->whereHas(
                                'reservation.stallResponsibilities',
                                fn (Builder $rows): Builder => $rows->where(
                                    'responsible_staff_id',
                                    $staffId
                                )
                            );
                    });
            })
            ->orderBy('case_id');
        if ($lock) {
            $delinquencyQuery->lockForUpdate();
        }
        $delinquencyCases = $delinquencyQuery->get();

        $historicalQuery = ReservationStall::query()
            ->with(['reservation', 'stall'])
            ->where('responsible_staff_id', $staffId)
            ->whereHas(
                'reservation',
                fn (Builder $query): Builder => $query->where(
                    'contract_finalization_status',
                    Reservation::CONTRACT_FINALIZED
                )
            )
            ->orderBy('reservation_id')
            ->orderBy('stall_id');
        if ($lock) {
            $historicalQuery->lockForUpdate();
        }
        $historicalResponsibilities = $historicalQuery->get();

        $conflicts = collect();
        foreach ($requestResponsibilities as $row) {
            if ($row->responsible_staff_id === null || ! $row->stall) {
                $conflicts->push([
                    'type' => 'pending_request',
                    'record_id' => (int) $row->request_id,
                    'stall_id' => (int) $row->stall_id,
                    'reason' => $row->stall
                        ? 'Pending request stall responsibility is unassigned.'
                        : 'Pending request references a missing stall.',
                ]);
            } elseif ((int) $row->stall->staff_id !== $staffId) {
                $conflicts->push([
                    'type' => 'pending_request',
                    'record_id' => (int) $row->request_id,
                    'stall_id' => (int) $row->stall_id,
                    'reason' => 'Pending request responsibility conflicts with the current stall assignee.',
                ]);
            }
        }
        foreach ($unfinalizedResponsibilities as $row) {
            if ($row->responsible_staff_id === null || ! $row->stall) {
                $conflicts->push([
                    'type' => 'reservation',
                    'record_id' => (int) $row->reservation_id,
                    'stall_id' => (int) $row->stall_id,
                    'reason' => $row->stall
                        ? 'Unfinalized reservation responsibility is unassigned.'
                        : 'Unfinalized reservation references a missing stall.',
                ]);
            } elseif ((int) $row->stall->staff_id !== $staffId) {
                $conflicts->push([
                    'type' => 'reservation',
                    'record_id' => (int) $row->reservation_id,
                    'stall_id' => (int) $row->stall_id,
                    'reason' => 'Reservation responsibility conflicts with the current stall assignee.',
                ]);
            }
        }

        $directBlockers = [];
        foreach ([
            ['code' => 'vendors', 'count' => $vendors->count(), 'label' => 'assigned vendors'],
            ['code' => 'stalls', 'count' => $stalls->count(), 'label' => 'registered stalls'],
            ['code' => 'blocks', 'count' => $blocks->count(), 'label' => 'market blocks'],
            [
                'code' => 'pending_requests',
                'count' => $requestResponsibilities
                    ->filter(fn (ReservationRequestStall $row): bool => $row->responsible_staff_id !== null)
                    ->count(),
                'label' => 'pending reservation-request responsibilities',
            ],
            [
                'code' => 'unfinalized_reservations',
                'count' => $unfinalizedResponsibilities
                    ->filter(fn (ReservationStall $row): bool => $row->responsible_staff_id !== null)
                    ->count(),
                'label' => 'unfinalized reservation responsibilities',
            ],
            [
                'code' => 'pending_vendor_approvals',
                'count' => $pendingVendorRequests->count(),
                'label' => 'pending vendor approval requests',
            ],
            [
                'code' => 'delinquency_cases',
                'count' => $delinquencyCases->count(),
                'label' => 'unresolved delinquency cases',
            ],
            [
                'code' => 'assignment_conflicts',
                'count' => $conflicts->count(),
                'label' => 'conflicting or unassigned records',
            ],
        ] as $item) {
            if ($item['count'] > 0) {
                $directBlockers[] = $item;
            }
        }

        return [
            'vendors' => $vendors,
            'stalls' => $stalls,
            'blocks' => $blocks,
            'pending_request_responsibilities' => $requestResponsibilities,
            'unfinalized_reservation_responsibilities' => $unfinalizedResponsibilities,
            'pending_vendor_approval_requests' => $pendingVendorRequests,
            'rental_summary_reviews' => $rentalSummaryReviews,
            'unresolved_delinquency_cases' => $delinquencyCases,
            'historical_reservation_responsibilities' => $historicalResponsibilities,
            'conflicts' => $conflicts,
            'direct_deactivation_blockers' => $directBlockers,
            'can_deactivate_directly' => $directBlockers === [],
            'counts' => [
                'vendors' => $vendors->count(),
                'stalls' => $stalls->count(),
                'blocks' => $blocks->count(),
                'pending_request_responsibilities' => $requestResponsibilities
                    ->filter(fn (ReservationRequestStall $row): bool => $row->responsible_staff_id !== null)
                    ->count(),
                'unfinalized_reservation_responsibilities' => $unfinalizedResponsibilities
                    ->filter(fn (ReservationStall $row): bool => $row->responsible_staff_id !== null)
                    ->count(),
                'pending_vendor_approval_requests' => $pendingVendorRequests->count(),
                'rental_summary_reviews' => $rentalSummaryReviews->count(),
                'unresolved_delinquency_cases' => $delinquencyCases->count(),
                'historical_reservation_responsibilities' => $historicalResponsibilities->count(),
                'conflicts' => $conflicts->count(),
            ],
        ];
    }

    public function deactivationBlockerMessage(array $preview): string
    {
        $labels = collect($preview['direct_deactivation_blockers'])
            ->map(fn (array $blocker): string => "{$blocker['count']} {$blocker['label']}")
            ->all();

        return $labels === []
            ? ''
            : 'Resolve or transfer these responsibilities before deactivation: '
                .implode('; ', $labels).'.';
    }
}
