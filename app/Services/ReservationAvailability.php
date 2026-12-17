<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\Stall;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReservationAvailability
{
    public function lockStalls(array $stallIds): Collection
    {
        $stallIds = array_values(array_unique(array_map('intval', $stallIds)));
        sort($stallIds, SORT_NUMERIC);

        if ($stallIds === []) {
            return new Collection;
        }

        $stalls = new Collection;

        foreach ($stallIds as $stallId) {
            $stall = Stall::query()
                ->whereKey($stallId)
                ->lockForUpdate()
                ->first();

            if ($stall) {
                $stalls->push($stall);
            }
        }

        return $stalls;
    }

    public function stallIdsForReservation(int $reservationId): array
    {
        return DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->orderBy('stall_id')
            ->pluck('stall_id')
            ->map(fn ($stallId): int => (int) $stallId)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function hasConflicts(
        array $stallIds,
        string $startDate,
        ?string $endDate,
        ?int $exceptReservationId = null,
        ?int $exceptRequestId = null
    ): bool {
        $stallIds = array_values(array_unique(array_map('intval', $stallIds)));

        if ($stallIds === []) {
            return false;
        }

        $reservations = DB::table('reservation_stall')
            ->join(
                'reservation',
                'reservation_stall.reservation_id',
                '=',
                'reservation.reservation_id'
            )
            ->whereIn('reservation_stall.stall_id', $stallIds)
            ->whereIn('reservation.reservation_status', ['Pending', 'Confirmed'])
            ->when(
                $exceptReservationId !== null,
                fn (Builder $query) => $query->where(
                    'reservation.reservation_id',
                    '!=',
                    $exceptReservationId
                )
            );

        $this->applyDateOverlap(
            $reservations,
            $startDate,
            $endDate,
            'reservation_stall.start_date',
            'reservation_stall.end_date',
            'reservation.start_date',
            'reservation.end_date'
        );

        if ($reservations->exists()) {
            return true;
        }

        $requests = DB::table('reservation_request_stall')
            ->join(
                'reservation_requests',
                'reservation_request_stall.request_id',
                '=',
                'reservation_requests.request_id'
            )
            ->whereIn('reservation_request_stall.stall_id', $stallIds)
            ->where('reservation_requests.request_status', ReservationRequest::STATUS_PENDING)
            ->when(
                $exceptRequestId !== null,
                fn (Builder $query) => $query->where(
                    'reservation_requests.request_id',
                    '!=',
                    $exceptRequestId
                )
            );

        $this->applyDateOverlap(
            $requests,
            $startDate,
            $endDate,
            'reservation_request_stall.start_date',
            'reservation_request_stall.end_date',
            'reservation_requests.start_date',
            'reservation_requests.end_date'
        );

        return $requests->exists();
    }

    public function countOverlappingVendorStalls(
        int $vendorId,
        string $startDate,
        ?string $endDate,
        ?int $exceptReservationId = null,
        ?int $exceptRequestId = null
    ): int {
        $reservations = DB::table('reservation_stall')
            ->join(
                'reservation',
                'reservation_stall.reservation_id',
                '=',
                'reservation.reservation_id'
            )
            ->where('reservation.vendor_id', $vendorId)
            ->whereIn('reservation.reservation_status', ['Pending', 'Confirmed'])
            ->when(
                $exceptReservationId !== null,
                fn (Builder $query) => $query->where(
                    'reservation.reservation_id',
                    '!=',
                    $exceptReservationId
                )
            );

        $this->applyDateOverlap(
            $reservations,
            $startDate,
            $endDate,
            'reservation_stall.start_date',
            'reservation_stall.end_date',
            'reservation.start_date',
            'reservation.end_date'
        );
        $reservationStalls = $reservations->select('reservation_stall.stall_id');

        $requests = DB::table('reservation_request_stall')
            ->join(
                'reservation_requests',
                'reservation_request_stall.request_id',
                '=',
                'reservation_requests.request_id'
            )
            ->where('reservation_requests.vendor_id', $vendorId)
            ->where('reservation_requests.request_status', ReservationRequest::STATUS_PENDING)
            ->when(
                $exceptRequestId !== null,
                fn (Builder $query) => $query->where(
                    'reservation_requests.request_id',
                    '!=',
                    $exceptRequestId
                )
            );

        $this->applyDateOverlap(
            $requests,
            $startDate,
            $endDate,
            'reservation_request_stall.start_date',
            'reservation_request_stall.end_date',
            'reservation_requests.start_date',
            'reservation_requests.end_date'
        );
        $requestStalls = $requests->select('reservation_request_stall.stall_id');

        return (int) DB::query()
            ->fromSub($reservationStalls->union($requestStalls), 'overlapping_stalls')
            ->distinct()
            ->count('stall_id');
    }

    public function vendorCommittedStallIds(int $vendorId): array
    {
        $today = now()->toDateString();
        $reservationStalls = DB::table('reservation_stall')
            ->join(
                'reservation',
                'reservation_stall.reservation_id',
                '=',
                'reservation.reservation_id'
            )
            ->where('reservation.vendor_id', $vendorId)
            ->where(function (Builder $query): void {
                $query->whereIn('reservation.reservation_status', ['Pending', 'Confirmed'])
                    ->orWhere(function (Builder $completed): void {
                        $completed->where('reservation.reservation_status', 'Completed')
                            ->where(
                                'reservation.contract_finalization_status',
                                Reservation::CONTRACT_FINALIZED
                            );
                    });
            })
            ->whereRaw(
                '(COALESCE(reservation_stall.end_date, reservation.end_date) IS NULL'
                .' OR COALESCE(reservation_stall.end_date, reservation.end_date) >= ?)',
                [$today]
            )
            ->select('reservation_stall.stall_id');

        $requestStalls = DB::table('reservation_request_stall')
            ->join(
                'reservation_requests',
                'reservation_request_stall.request_id',
                '=',
                'reservation_requests.request_id'
            )
            ->where('reservation_requests.vendor_id', $vendorId)
            ->where(function (Builder $query): void {
                $query->where(
                    'reservation_requests.request_status',
                    ReservationRequest::STATUS_PENDING
                )->orWhere(function (Builder $approved): void {
                    $approved->where(
                        'reservation_requests.request_status',
                        ReservationRequest::STATUS_APPROVED
                    )->whereNull('reservation_requests.reservation_id');
                });
            })
            ->select('reservation_request_stall.stall_id');

        return DB::query()
            ->fromSub($reservationStalls->union($requestStalls), 'committed_stalls')
            ->select('stall_id')
            ->distinct()
            ->orderBy('stall_id')
            ->pluck('stall_id')
            ->map(fn ($stallId): int => (int) $stallId)
            ->all();
    }

    public function hasCurrentOrUpcomingPendingRequest(int $stallId, string $today): bool
    {
        return DB::table('reservation_request_stall')
            ->join(
                'reservation_requests',
                'reservation_request_stall.request_id',
                '=',
                'reservation_requests.request_id'
            )
            ->where('reservation_request_stall.stall_id', $stallId)
            ->where('reservation_requests.request_status', ReservationRequest::STATUS_PENDING)
            ->whereRaw(
                '(COALESCE(reservation_request_stall.end_date, reservation_requests.end_date) IS NULL'
                .' OR COALESCE(reservation_request_stall.end_date, reservation_requests.end_date) >= ?)',
                [$today]
            )
            ->exists();
    }

    public function hasPendingRequestForStall(int $stallId): bool
    {
        return DB::table('reservation_request_stall')
            ->join(
                'reservation_requests',
                'reservation_request_stall.request_id',
                '=',
                'reservation_requests.request_id'
            )
            ->where('reservation_request_stall.stall_id', $stallId)
            ->where('reservation_requests.request_status', ReservationRequest::STATUS_PENDING)
            ->exists();
    }

    public function hasCurrentOrUpcomingReservation(int $stallId, string $today): bool
    {
        $reservations = $this->reservationQueryForStall(
            $stallId,
            ['Pending', 'Confirmed']
        );

        $this->applyDateOverlap(
            $reservations,
            $today,
            null,
            'reservation_stall.start_date',
            'reservation_stall.end_date',
            'reservation.start_date',
            'reservation.end_date'
        );

        return $reservations->exists();
    }

    public function hasOngoingFinalizedContract(int $stallId, string $today): bool
    {
        $reservations = $this->reservationQueryForStall(
            $stallId,
            ['Confirmed', 'Completed']
        )->where(
            'reservation.contract_finalization_status',
            Reservation::CONTRACT_FINALIZED
        );

        $this->applyDateOverlap(
            $reservations,
            $today,
            null,
            'reservation_stall.start_date',
            'reservation_stall.end_date',
            'reservation.start_date',
            'reservation.end_date'
        );

        return $reservations->exists();
    }

    private function reservationQueryForStall(int $stallId, array $statuses): Builder
    {
        return DB::table('reservation_stall')
            ->join(
                'reservation',
                'reservation_stall.reservation_id',
                '=',
                'reservation.reservation_id'
            )
            ->where('reservation_stall.stall_id', $stallId)
            ->whereIn('reservation.reservation_status', $statuses);
    }

    private function applyDateOverlap(
        Builder $query,
        string $startDate,
        ?string $endDate,
        string $recordStart,
        string $recordEnd,
        string $parentStart,
        string $parentEnd
    ): void {
        if ($endDate !== null) {
            $query->whereRaw(
                "COALESCE({$recordStart}, {$parentStart}) <= ?",
                [$endDate]
            );
        }

        $query->whereRaw(
            "(COALESCE({$recordEnd}, {$parentEnd}) IS NULL"
            ." OR COALESCE({$recordEnd}, {$parentEnd}) >= ?)",
            [$startDate]
        );
    }
}
