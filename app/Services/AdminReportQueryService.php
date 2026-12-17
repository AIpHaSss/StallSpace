<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\InstallmentScheduleItem;
use App\Models\MarketStaff;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Stall;
use App\Models\Vendor;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

class AdminReportQueryService
{
    public function dateRange(
        string $period,
        ?string $date,
        ?string $dateFrom,
        ?string $dateTo
    ): array {
        $timezone = config('app.timezone', 'Asia/Manila');

        if ($period === 'custom') {
            $from = CarbonImmutable::parse($dateFrom, $timezone)->startOfDay();
            $to = CarbonImmutable::parse($dateTo, $timezone)->endOfDay();
        } else {
            $anchor = CarbonImmutable::parse(
                $date ?? now($timezone)->toDateString(),
                $timezone
            );

            [$from, $to] = match ($period) {
                'daily' => [$anchor->startOfDay(), $anchor->endOfDay()],
                'weekly' => [
                    $anchor->startOfWeek(CarbonImmutable::MONDAY),
                    $anchor->endOfWeek(CarbonImmutable::SUNDAY),
                ],
                'quarterly' => [$anchor->startOfQuarter(), $anchor->endOfQuarter()],
                'yearly' => [$anchor->startOfYear(), $anchor->endOfYear()],
                default => [$anchor->startOfMonth(), $anchor->endOfMonth()],
            };
        }

        return [
            'date' => $date ?? now($timezone)->toDateString(),
            'from' => $from,
            'to' => $to,
            'label' => $from->isSameDay($to)
                ? $from->format('F j, Y')
                : $from->format('M j, Y').' to '.$to->format('M j, Y'),
        ];
    }

    public function overview(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $reservationCounts = Reservation::query()
            ->whereBetween('reservation_date', [$fromDate, $toDate])
            ->selectRaw(
                'COUNT(*) as total, '
                .'COALESCE(SUM(CASE WHEN reservation_status = ? THEN 1 ELSE 0 END), 0) as confirmed, '
                .'COALESCE(SUM(CASE WHEN reservation_status = ? THEN 1 ELSE 0 END), 0) as pending, '
                .'COALESCE(SUM(CASE WHEN reservation_status = ? THEN 1 ELSE 0 END), 0) as cancelled, '
                .'COALESCE(SUM(CASE WHEN reservation_status = ? THEN 1 ELSE 0 END), 0) as completed',
                ['Confirmed', 'Pending', 'Cancelled', 'Completed']
            )
            ->first();

        $paymentTotals = Payment::query()
            ->whereIn('payment_status', ['Paid', 'Recorded'])
            ->whereBetween('payment_date', [$fromDate, $toDate])
            ->selectRaw(
                'COALESCE(SUM(amount), 0) as collected, '
                .'COUNT(*) as payment_count, '
                .'COALESCE(SUM(CASE WHEN payment_type = ? THEN 1 ELSE 0 END), 0) as partial_payment_count',
                ['Partial Payment']
            )
            ->first();

        $vendorCounts = Vendor::query()
            ->selectRaw(
                'COUNT(*) as total, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as active, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as pending, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as inactive',
                ['Active', 'Pending', 'Inactive']
            )
            ->first();

        $activeStalls = Stall::query()
            ->where(function ($query): void {
                $query->where('is_archived', false)->orWhereNull('is_archived');
            });

        $currentInstallmentOutstanding = InstallmentScheduleItem::query()
            ->whereHas(
                'schedule.reservation',
                fn (Builder $query) => $query->whereIn(
                    'reservation_status',
                    ['Confirmed', 'Completed']
                )
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN amount_due > amount_paid '
                .'THEN amount_due - amount_paid ELSE 0 END), 0) as outstanding'
            )
            ->value('outstanding');

        return [
            'reservations' => [
                'total' => (int) $reservationCounts->total,
                'confirmed' => (int) $reservationCounts->confirmed,
                'pending' => (int) $reservationCounts->pending,
                'cancelled' => (int) $reservationCounts->cancelled,
                'completed' => (int) $reservationCounts->completed,
            ],
            'collected' => (float) $paymentTotals->collected,
            'payment_count' => (int) $paymentTotals->payment_count,
            'partial_payment_count' => (int) $paymentTotals->partial_payment_count,
            'vendors' => [
                'total' => (int) $vendorCounts->total,
                'active' => (int) $vendorCounts->active,
                'pending' => (int) $vendorCounts->pending,
                'inactive' => (int) $vendorCounts->inactive,
            ],
            'active_stalls' => (clone $activeStalls)->count(),
            'occupied_stalls' => (clone $activeStalls)
                ->where('stall_status', 'Occupied')
                ->count(),
            'archived_stalls' => Stall::query()->where('is_archived', true)->count(),
            'assigned_stalls' => DB::table('reservation_stall')
                ->join(
                    'reservation',
                    'reservation_stall.reservation_id',
                    '=',
                    'reservation.reservation_id'
                )
                ->join('stall', 'reservation_stall.stall_id', '=', 'stall.stall_id')
                ->where('reservation.reservation_status', 'Confirmed')
                ->where('stall.is_archived', false)
                ->distinct()
                ->count('reservation_stall.stall_id'),
            'current_installment_outstanding' => (float) $currentInstallmentOutstanding,
        ];
    }

    public function reservationQuery(
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $filters
    ): Builder {
        $query = Reservation::query()
            ->with([
                'vendor:vendor_id,first_name,last_name',
                'stalls:stall_id,stall_number',
            ])
            ->whereBetween('reservation_date', [
                $from->toDateString(),
                $to->toDateString(),
            ]);

        if (filled($filters['search'] ?? null)) {
            $searchTerm = trim((string) $filters['search']);
            $search = '%'.$searchTerm.'%';
            $reservationSearchId = null;

            if (ctype_digit($searchTerm)) {
                $reservationSearchId = (int) $searchTerm;
            } elseif (
                preg_match('/^RES-(\d+)$/i', $searchTerm, $matches)
                && (int) $matches[1] >= 1000
            ) {
                $reservationSearchId = (int) $matches[1] - 1000;
            }

            $query->where(function (Builder $reservationQuery) use (
                $search,
                $reservationSearchId
            ): void {
                $vendorSearch = fn (Builder $vendorQuery) => $vendorQuery
                    ->where('first_name', 'like', $search)
                    ->orWhere('last_name', 'like', $search)
                    ->orWhere('business_name', 'like', $search);

                if ($reservationSearchId !== null) {
                    $reservationQuery
                        ->where('reservation_id', $reservationSearchId)
                        ->orWhereHas('vendor', $vendorSearch);
                } else {
                    $reservationQuery->whereHas('vendor', $vendorSearch);
                }
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('reservation_status', $filters['status']);
        }

        if (filled($filters['vendor_id'] ?? null)) {
            $query->where('vendor_id', $filters['vendor_id']);
        }

        $sort = $filters['sort'] ?? 'reservation_date';
        $direction = $filters['direction'] ?? 'asc';

        return $query
            ->orderBy($sort, $direction)
            ->when(
                $sort !== 'reservation_id',
                fn (Builder $builder) => $builder->orderBy('reservation_id')
            );
    }

    public function marketSummary(string $today): array
    {
        $metrics = [
            'total_stalls' => 0,
            'active_stalls' => 0,
            'archived_stalls' => 0,
            'available_stalls' => 0,
            'occupied_stalls' => 0,
            'other_active_stalls' => 0,
        ];
        $sectionGroups = [];
        $blockGroups = [];
        $sections = [];
        $blocks = [];
        $occupiedStallIds = $this->currentOccupiedStallIds($today);

        Stall::query()
            ->select([
                'stall_id',
                'staff_id',
                'stall_location',
                'stall_status',
                'map_id',
                'is_archived',
            ])
            ->orderBy('stall_id')
            ->cursor()
            ->each(function (Stall $stall) use (
                &$metrics,
                &$sectionGroups,
                &$blockGroups,
                &$sections,
                &$blocks,
                $occupiedStallIds
            ): void {
                $metrics['total_stalls']++;
                $section = $stall->section ?: 'Unspecified section';
                $sections[$section] = true;

                $block = $stall->block_number;
                if ($block !== null) {
                    $blocks[$block] = true;
                }

                if ($stall->is_archived) {
                    $metrics['archived_stalls']++;

                    return;
                }

                $metrics['active_stalls']++;

                $isOccupied = isset($occupiedStallIds[(int) $stall->stall_id]);
                if ($isOccupied) {
                    $metrics['occupied_stalls']++;
                } elseif ($stall->stall_status === 'Available') {
                    $metrics['available_stalls']++;
                } else {
                    $metrics['other_active_stalls']++;
                }

                $this->incrementOccupancyGroup(
                    $sectionGroups,
                    $section,
                    $stall,
                    $isOccupied
                );

                if ($block !== null) {
                    $this->incrementOccupancyGroup(
                        $blockGroups,
                        'Block '.$block,
                        $stall,
                        $isOccupied
                    );
                }
            });

        $metrics['occupancy_rate'] = $metrics['active_stalls'] > 0
            ? round($metrics['occupied_stalls'] / $metrics['active_stalls'] * 100, 1)
            : 0.0;
        $metrics['available_rate'] = $metrics['active_stalls'] > 0
            ? round($metrics['available_stalls'] / $metrics['active_stalls'] * 100, 1)
            : 0.0;

        return [
            'metrics' => $metrics,
            'sections' => collect(array_keys($sections))
                ->sort(SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all(),
            'blocks' => collect(array_keys($blocks))
                ->sort(SORT_NUMERIC)
                ->map(fn (int $block): string => (string) $block)
                ->values()
                ->all(),
            'staff' => MarketStaff::query()
                ->select(['staff_id', 'first_name', 'last_name'])
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(),
            'by_section' => $this->finishOccupancyGroups(
                $sectionGroups,
                $metrics['active_stalls']
            ),
            'by_block' => $this->finishOccupancyGroups(
                $blockGroups,
                $metrics['active_stalls']
            ),
        ];
    }

    public function marketActivity(
        CarbonImmutable $from,
        CarbonImmutable $to
    ): array {
        $events = AuditLog::query()
            ->whereBetween('created_at', [$from, $to]);

        return [
            'archived' => (clone $events)
                ->where('module', 'Stalls')
                ->where('action', 'archived')
                ->whereNotNull('affected_record_id')
                ->distinct()
                ->count('affected_record_id'),
            'restored' => (clone $events)
                ->where('module', 'Stalls')
                ->where('action', 'restored')
                ->whereNotNull('affected_record_id')
                ->distinct()
                ->count('affected_record_id'),
            'confirmed_status_updates' => (clone $events)
                ->where('module', 'Reservations')
                ->where('action', 'status_updated')
                ->where('description', 'Changed reservation status to Confirmed.')
                ->count(),
            'cancelled_status_updates' => (clone $events)
                ->where('module', 'Reservations')
                ->where('action', 'status_updated')
                ->where('description', 'Changed reservation status to Cancelled.')
                ->count(),
            'completed_status_updates' => (clone $events)
                ->where('module', 'Reservations')
                ->where('action', 'status_updated')
                ->where('description', 'Changed reservation status to Completed.')
                ->count(),
        ];
    }

    public function marketStallDirectoryQuery(
        array $filters,
        string $today
    ): Builder {
        $query = Stall::query()
            ->select([
                'stall_id',
                'staff_id',
                'stall_number',
                'stall_location',
                'stall_status',
                'map_id',
                'is_archived',
            ])
            ->with([
                'staff:staff_id,first_name,last_name',
                'reservations' => function (Relation $reservationQuery) use ($today): void {
                    $this->applyCurrentOrUpcomingReservationFilter(
                        $reservationQuery,
                        $today
                    );
                    $reservationQuery
                        ->select([
                            'reservation.reservation_id',
                            'reservation.vendor_id',
                            'reservation.reservation_status',
                            'reservation.contract_finalization_status',
                            'reservation.start_date',
                            'reservation.end_date',
                        ])
                        ->with([
                            'vendor:vendor_id,first_name,last_name,business_name',
                            'stallResponsibilities' => fn (Relation $responsibilities) => $responsibilities
                                ->select([
                                    'reservation_id',
                                    'stall_id',
                                    'responsible_staff_id',
                                ])
                                ->with('responsibleStaff:staff_id,first_name,last_name'),
                        ]);
                },
            ]);

        if (filled($filters['section'] ?? null)) {
            $this->applySectionFilter($query, $filters['section']);
        }

        if (filled($filters['block'] ?? null)) {
            $query->where(
                'map_id',
                'like',
                'GF-BLOCK-'.$filters['block'].'-STALL-%'
            );
        }

        if (filled($filters['stall_status'] ?? null)) {
            if ($filters['stall_status'] === 'Archived') {
                $query->where('is_archived', true);
            } else {
                $this->whereNonArchived($query);
                $query->where('stall_status', $filters['stall_status']);
            }
        }

        if (filled($filters['occupancy_status'] ?? null)) {
            $this->applyOccupancyFilter(
                $query,
                $filters['occupancy_status'],
                $today
            );
        }

        if (filled($filters['staff_id'] ?? null)) {
            $staffId = (int) $filters['staff_id'];
            $query->where(function (Builder $staffQuery) use ($staffId, $today): void {
                $staffQuery->where('staff_id', $staffId)
                    ->orWhereExists(function ($responsibilityQuery) use (
                        $staffId,
                        $today
                    ): void {
                        $responsibilityQuery
                            ->selectRaw('1')
                            ->from('reservation_stall')
                            ->join(
                                'reservation',
                                'reservation.reservation_id',
                                '=',
                                'reservation_stall.reservation_id'
                            )
                            ->whereColumn(
                                'reservation_stall.stall_id',
                                'stall.stall_id'
                            )
                            ->where(
                                'reservation_stall.responsible_staff_id',
                                $staffId
                            )
                            ->whereIn('reservation.reservation_status', ['Pending', 'Confirmed'])
                            ->whereRaw(
                                '(COALESCE(reservation_stall.end_date, reservation.end_date) IS NULL'
                                .' OR COALESCE(reservation_stall.end_date, reservation.end_date) >= ?)',
                                [$today]
                            );
                    });
            });
        }

        if (filled($filters['search'] ?? null)) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function (Builder $searchQuery) use (
                $search,
                $today
            ): void {
                $searchQuery
                    ->where('stall_number', 'like', $search)
                    ->orWhere('map_id', 'like', $search)
                    ->orWhereHas('reservations', function (Builder $reservationQuery) use (
                        $search,
                        $today
                    ): void {
                        $this->applyCurrentOrUpcomingReservationFilter(
                            $reservationQuery,
                            $today
                        );
                        $reservationQuery->whereHas(
                            'vendor',
                            fn (Builder $vendorQuery) => $vendorQuery
                                ->where('first_name', 'like', $search)
                                ->orWhere('last_name', 'like', $search)
                                ->orWhere('business_name', 'like', $search)
                        );
                    });
            });
        }

        $sort = $filters['sort'] ?? 'stall_number';
        $direction = $filters['direction'] ?? 'asc';

        if ($sort === 'section') {
            $query->orderBy('stall_location', $direction);
        } elseif ($sort === 'occupancy_status') {
            $query->orderByRaw(
                "CASE WHEN is_archived = 1 THEN 3 "
                ."WHEN EXISTS ("
                ."SELECT 1 FROM reservation_stall AS current_stalls "
                ."INNER JOIN reservation AS current_reservations "
                ."ON current_reservations.reservation_id = current_stalls.reservation_id "
                ."WHERE current_stalls.stall_id = stall.stall_id "
                ."AND current_reservations.reservation_status = ? "
                ."AND COALESCE(current_stalls.start_date, current_reservations.start_date) <= ? "
                ."AND (COALESCE(current_stalls.end_date, current_reservations.end_date) IS NULL "
                ."OR COALESCE(current_stalls.end_date, current_reservations.end_date) >= ?)"
                .") THEN 0 WHEN stall_status = ? THEN 1 ELSE 2 END {$direction}",
                ['Confirmed', $today, $today, 'Available']
            );
        } else {
            $query->orderBy($sort, $direction);
        }

        return $query->orderBy('stall_id');
    }

    public function presentStall(Stall $stall, string $today): array
    {
        $currentReservations = $stall->reservations;
        $vendors = $currentReservations
            ->map(fn (Reservation $reservation): ?string =>
                $reservation->vendor?->business_name
                    ?: $reservation->vendor?->full_name
            )
            ->filter()
            ->unique()
            ->values()
            ->all();

        $responsibleStaff = collect();
        if ($stall->staff) {
            $responsibleStaff->push('Stall assignment: '.$stall->staff->full_name);
        }

        $hasCurrentConfirmedReservation = false;
        $reservationStatuses = $currentReservations->map(function (
            Reservation $reservation
        ) use ($stall, $responsibleStaff, $today, &$hasCurrentConfirmedReservation): string {
            $responsibility = $reservation->stallResponsibilities->first(
                fn ($assignment): bool => (int) $assignment->stall_id
                    === (int) $stall->stall_id
            );

            if ($responsibility?->responsibleStaff) {
                $responsibleStaff->push(
                    'Reservation: '.$responsibility->responsibleStaff->full_name
                );
            }

            $startDate = $this->dateString(
                $reservation->pivot?->start_date ?: $reservation->start_date
            );
            $endDate = $this->dateString(
                $reservation->pivot?->end_date ?: $reservation->end_date
            );
            if (
                $reservation->reservation_status === 'Confirmed'
                && $startDate !== null
                && (string) $startDate <= $today
                && ($endDate === null || (string) $endDate >= $today)
            ) {
                $hasCurrentConfirmedReservation = true;
            }

            $contractStatus = $reservation->contract_finalization_status
                ?: 'Not recorded';

            return $reservation->code.' — '.$reservation->reservation_status
                .' ('.$contractStatus.')';
        })->all();

        $occupancyStatus = $stall->is_archived
            ? 'Archived'
            : ($hasCurrentConfirmedReservation
                ? 'Occupied'
                : ($stall->stall_status === 'Available'
                    ? 'Available'
                    : ($stall->stall_status === 'Occupied'
                        ? 'Other (saved status: Occupied)'
                        : ($stall->stall_status ?: 'Not recorded'))));

        return [
            'stall_id' => (int) $stall->stall_id,
            'stall_number' => $stall->stall_number,
            'map_id' => $stall->map_id ?: 'Not recorded',
            'section' => $stall->section ?: 'Unspecified section',
            'block' => $stall->block_number === null
                ? 'Not mapped to a block'
                : 'Block '.$stall->block_number,
            'stall_status' => $stall->is_archived
                ? 'Archived'
                : ($stall->stall_status ?: 'Not recorded'),
            'occupancy_status' => $occupancyStatus,
            'vendors' => $vendors,
            'responsible_staff' => $responsibleStaff->unique()->values()->all(),
            'reservation_statuses' => $reservationStatuses,
        ];
    }

    private function incrementOccupancyGroup(
        array &$groups,
        string $label,
        Stall $stall,
        bool $isOccupied
    ): void {
        $groups[$label] ??= [
            'label' => $label,
            'total' => 0,
            'occupied' => 0,
            'available' => 0,
            'other' => 0,
        ];
        $groups[$label]['total']++;

        if ($isOccupied) {
            $groups[$label]['occupied']++;
        } elseif ($stall->stall_status === 'Available') {
            $groups[$label]['available']++;
        } else {
            $groups[$label]['other']++;
        }
    }

    private function finishOccupancyGroups(array $groups, int $activeStalls): array
    {
        foreach ($groups as &$group) {
            $group['occupancy_rate'] = $group['total'] > 0
                ? round($group['occupied'] / $group['total'] * 100, 1)
                : 0.0;
            $group['inventory_share'] = $activeStalls > 0
                ? round($group['total'] / $activeStalls * 100, 1)
                : 0.0;
        }
        unset($group);

        return collect($groups)
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    private function applyCurrentOrUpcomingReservationFilter(
        Builder|Relation $query,
        string $today
    ): void {
        $query
            ->whereIn('reservation_status', ['Pending', 'Confirmed'])
            ->whereRaw(
                '(COALESCE(reservation_stall.end_date, reservation.end_date) IS NULL'
                .' OR COALESCE(reservation_stall.end_date, reservation.end_date) >= ?)',
                [$today]
            );
    }

    private function applySectionFilter(Builder $query, string $section): void
    {
        if ($section === 'Ground Floor') {
            $query->where(function (Builder $sectionQuery): void {
                $sectionQuery->where('stall_location', 'Ground Floor')
                    ->orWhere(function (Builder $fallbackQuery): void {
                        $fallbackQuery
                            ->where(function (Builder $locationQuery): void {
                                $locationQuery->whereNull('stall_location')
                                    ->orWhere('stall_location', '');
                            })
                            ->where('map_id', 'like', 'GF-%');
                    });
            });

            return;
        }

        if ($section === 'Unspecified section') {
            $query->where(function (Builder $sectionQuery): void {
                $sectionQuery
                    ->where(function (Builder $locationQuery): void {
                        $locationQuery->whereNull('stall_location')
                            ->orWhere('stall_location', '');
                    })
                    ->where(function (Builder $mapQuery): void {
                        $mapQuery->whereNull('map_id')
                            ->orWhere('map_id', 'not like', 'GF-%');
                    });
            });

            return;
        }

        $query->where('stall_location', $section);
    }

    private function applyOccupancyFilter(
        Builder $query,
        string $occupancy,
        string $today
    ): void
    {
        if ($occupancy === 'archived') {
            $query->where('is_archived', true);

            return;
        }

        $this->whereNonArchived($query);

        if ($occupancy === 'occupied') {
            $this->whereCurrentConfirmedReservation($query, $today);
        } elseif ($occupancy === 'available') {
            $query->whereDoesntHave('reservations', function (Builder $reservationQuery) use (
                $today
            ): void {
                $this->applyCurrentConfirmedReservationFilter(
                    $reservationQuery,
                    $today
                );
            });
            $query->where('stall_status', 'Available');
        } else {
            $query->whereDoesntHave('reservations', function (Builder $reservationQuery) use (
                $today
            ): void {
                $this->applyCurrentConfirmedReservationFilter(
                    $reservationQuery,
                    $today
                );
            });
            $query->where(function (Builder $statusQuery): void {
                $statusQuery->whereNotIn('stall_status', ['Available'])
                    ->orWhereNull('stall_status');
            });
        }
    }

    private function whereCurrentConfirmedReservation(
        Builder $query,
        string $today
    ): void {
        $query->whereHas('reservations', function (Builder $reservationQuery) use (
            $today
        ): void {
            $this->applyCurrentConfirmedReservationFilter(
                $reservationQuery,
                $today
            );
        });
    }

    private function applyCurrentConfirmedReservationFilter(
        Builder $query,
        string $today
    ): void {
        $query
            ->where('reservation_status', 'Confirmed')
            ->whereRaw(
                'COALESCE(reservation_stall.start_date, reservation.start_date) <= ?',
                [$today]
            )
            ->whereRaw(
                '(COALESCE(reservation_stall.end_date, reservation.end_date) IS NULL'
                .' OR COALESCE(reservation_stall.end_date, reservation.end_date) >= ?)',
                [$today]
            );
    }

    private function currentOccupiedStallIds(string $today): array
    {
        return DB::table('reservation_stall')
            ->join(
                'reservation',
                'reservation.reservation_id',
                '=',
                'reservation_stall.reservation_id'
            )
            ->where('reservation.reservation_status', 'Confirmed')
            ->whereRaw(
                'COALESCE(reservation_stall.start_date, reservation.start_date) <= ?',
                [$today]
            )
            ->whereRaw(
                '(COALESCE(reservation_stall.end_date, reservation.end_date) IS NULL'
                .' OR COALESCE(reservation_stall.end_date, reservation.end_date) >= ?)',
                [$today]
            )
            ->distinct()
            ->pluck('reservation_stall.stall_id')
            ->mapWithKeys(fn ($stallId): array => [(int) $stallId => true])
            ->all();
    }

    private function dateString(mixed $date): ?string
    {
        if ($date === null) {
            return null;
        }

        return $date instanceof DateTimeInterface
            ? $date->format('Y-m-d')
            : substr((string) $date, 0, 10);
    }

    private function whereNonArchived(Builder $query): void
    {
        $query->where(function (Builder $archiveQuery): void {
            $archiveQuery->where('is_archived', false)
                ->orWhereNull('is_archived');
        });
    }
}
