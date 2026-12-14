<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\Stall;
use App\Notifications\MarketStaffNotification;
use App\Services\ReservationAvailability;
use App\Support\AuditLogger;
use App\Support\MarketStaffAssignmentNotifier;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StallController extends Controller
{
    // APPROVED MONTHLY RENTAL PRICES
    private const CATEGORY_PRICES = [
        'GROCERY' => 7000.00,
        'TAILORING' => 5000.00,
        'FOOTWEAR' => 6000.00,
        'GLASSWARE' => 5500.00,
        'RICE' => 7000.00,
        'COMMERCIAL' => 8000.00,
        'RTW' => 6500.00,
        'NATIVE' => 5500.00,
        'NOVELTY' => 5000.00,
        'SCHOOL/OFFICE SUPPLIES' => 6000.00,
    ];

    public function index(Request $request)
    {
        // Refresh only active stalls.
        Stall::where('is_archived', false)
            ->chunkById(100, function ($stalls) {
                foreach ($stalls as $stall) {
                    $stall->refreshStatus();
                }
            }, 'stall_id');

        // Retrieve only active stalls.
        $query = Stall::where('is_archived', false)
            ->with('staff')
            ->withCount('reservations');

        // Count old single-stall reservations if the old column still exists.
        if (Schema::hasColumn('reservation', 'stall_id')) {
            $query->selectSub(
                DB::table('reservation')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('reservation.stall_id', 'stall.stall_id'),
                'legacy_reservations_count'
            );
        } else {
            $query->selectRaw('0 as legacy_reservations_count');
        }

        // Filter by stall status.
        if ($status = $request->input('status')) {
            $query->where('stall_status', $status);
        }

        // Filter by market section.
        if ($section = $request->input('stall_type')) {
            $query->where('stall_type', $section);
        }

        // Search stalls.
        if ($search = trim((string) $request->input('q'))) {
            $query->where(function ($w) use ($search) {
                $w->where('stall_number', 'like', "%{$search}%")
                    ->orWhere('stall_type', 'like', "%{$search}%")
                    ->orWhere('stall_location', 'like', "%{$search}%")
                    ->orWhere('map_id', 'like', "%{$search}%");
            });
        }

        return view('admin.stalls.index', [
            'stalls' => $query->orderBy('stall_number')
                ->paginate(10)
                ->withQueryString(),
            'sections' => array_keys(self::CATEGORY_PRICES),

            // Count only active stalls.
            'counts' => Stall::where('is_archived', false)
                ->selectRaw('stall_status, count(*) as total')
                ->groupBy('stall_status')
                ->pluck('total', 'stall_status'),

            'staff' => MarketStaff::orderBy('first_name')->get(),

            // Only allow editing active stalls.
            'editing' => $request->filled('edit')
                ? Stall::where('is_archived', false)
                    ->with('staff')
                    ->find($request->input('edit'))
                : null,
        ]);
    }

    public function archived(Request $request)
    {
        $query = Stall::query()
            ->where('is_archived', true)
            ->with('staff');

        if ($search = trim((string) $request->input('q'))) {
            $query->where(function ($builder) use ($search): void {
                $builder->where('stall_number', 'like', "%{$search}%")
                    ->orWhere('stall_type', 'like', "%{$search}%")
                    ->orWhere('stall_location', 'like', "%{$search}%")
                    ->orWhere('map_id', 'like', "%{$search}%");
            });
        }

        if ($section = $request->input('stall_type')) {
            $query->where('stall_type', $section);
        }

        $stalls = $query->orderBy('stall_number')
            ->paginate(10)
            ->withQueryString();

        $archiveEvents = $this->archiveEventsFor(
            $stalls->getCollection()->pluck('stall_id')->all()
        );

        $stalls->getCollection()->transform(function (Stall $stall) use ($archiveEvents): Stall {
            $event = $archiveEvents->get((string) $stall->stall_id);
            $stall->setAttribute('archived_at', $event?->created_at);
            $stall->setAttribute('archived_by', $event?->actor_name);

            return $stall;
        });

        return view('admin.stalls.archived', [
            'stalls' => $stalls,
            'sections' => array_keys(self::CATEGORY_PRICES),
        ]);
    }

    public function showArchived(Stall $stall)
    {
        abort_unless($stall->is_archived, 404);

        $stall->load('staff');
        $archiveEvent = $this->archiveEventsFor([(int) $stall->stall_id])
            ->get((string) $stall->stall_id);

        return view('admin.stalls.archived-show', [
            'stall' => $stall,
            'archiveEvent' => $archiveEvent,
        ]);
    }

    public function restore(Request $request, Stall $stall)
    {
        DB::transaction(function () use ($stall): void {
            $lockedStall = Stall::query()
                ->whereKey($stall->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedStall->is_archived) {
                throw ValidationException::withMessages([
                    'stall' => "Stall {$lockedStall->stall_number} is not archived.",
                ]);
            }

            $blockNumber = $this->blockNumberFromMapId(
                (string) $lockedStall->map_id,
                'stall'
            );
            $assignment = DB::table('market_staff_blocks')
                ->where('block_number', $blockNumber)
                ->lockForUpdate()
                ->first();

            if (! $assignment || (int) $assignment->staff_id !== (int) $lockedStall->staff_id) {
                throw ValidationException::withMessages([
                    'stall' => "Stall {$lockedStall->stall_number} cannot be restored because its block assignment no longer matches its assigned Market Staff member.",
                ]);
            }

            $staff = MarketStaff::query()
                ->eligibleForResponsibilities()
                ->whereKey((int) $lockedStall->staff_id)
                ->lockForUpdate()
                ->first();

            if (! $staff) {
                throw ValidationException::withMessages([
                    'stall' => "Stall {$lockedStall->stall_number} cannot be restored because its assigned Market Staff member is inactive or has not completed activation.",
                ]);
            }

            $lockedStall->is_archived = false;
            $lockedStall->saveQuietly();
        }, 3);

        AuditLogger::record(
            $request,
            'restored',
            'Stalls',
            'Restored an archived stall.',
            $stall->stall_id
        );

        return redirect()->route('admin.stalls.archived')
            ->with('success', "Stall {$stall->stall_number} restored successfully.");
    }

    // ADD STALL
    public function store(Request $request)
    {
        $data = $this->validated($request);
        $blockNumber = $this->blockNumberFromMapId($data['map_id']);
        $assignedStaffId = $this->assignedStaffId($data['map_id']);

        // Automatically assign the monthly rental price.
        $data['rental_price'] = self::CATEGORY_PRICES[$data['stall_type']];

        $stall = DB::transaction(function () use (
            $data,
            $assignedStaffId,
            $blockNumber
        ): Stall {
            $staff = MarketStaff::query()
                ->whereKey($assignedStaffId)
                ->lockForUpdate()
                ->firstOrFail();
            $assignment = DB::table('market_staff_blocks')
                ->where('block_number', $blockNumber)
                ->lockForUpdate()
                ->first();

            if (
                ! $staff->isEligibleForResponsibilities()
                || ! $assignment
                || (int) $assignment->staff_id !== $assignedStaffId
            ) {
                throw ValidationException::withMessages([
                    'map_id' => 'The block responsibility changed or its Market Staff member is inactive or has not completed account activation. Refresh and try again.',
                ]);
            }

            return Stall::query()->create([
                ...$data,
                'staff_id' => $assignedStaffId,
            ]);
        }, 3);

        AuditLogger::record(
            $request,
            'registered',
            'Stalls',
            'Registered a stall.',
            $stall->stall_id
        );

        return redirect()->route('admin.stalls.index')
            ->with('success', 'Stall added with its automatic rental price and Market Staff assignment.');
    }

    // UPDATE STALL

    public function update(
        Request $request,
        Stall $stall,
        MarketStaffAssignmentNotifier $assignmentNotifier
    ) {
        $data = $this->validated($request, $stall);
        $previousStaffId = (int) $stall->staff_id;

        $oldBlock = $this->blockNumberFromMapId($stall->map_id);
        $newBlock = $this->blockNumberFromMapId($data['map_id']);
        $oldMapId = $stall->map_id;
        $assignmentTopologyChanged = $oldMapId !== $data['map_id']
            || $oldBlock !== $newBlock;
        $assignedStaffId = $oldBlock === $newBlock
            ? $previousStaffId
            : $this->assignedStaffId($data['map_id']);
        $preflightRequests = DB::table('reservation_request_stall')
            ->join(
                'reservation_requests',
                'reservation_request_stall.request_id',
                '=',
                'reservation_requests.request_id'
            )
            ->where('reservation_request_stall.stall_id', $stall->stall_id)
            ->where('reservation_requests.request_status', ReservationRequest::STATUS_PENDING)
            ->orderBy('reservation_requests.request_id')
            ->get([
                'reservation_requests.request_id',
                'reservation_request_stall.responsible_staff_id',
            ]);
        $preflightReservations = DB::table('reservation_stall')
            ->join(
                'reservation',
                'reservation_stall.reservation_id',
                '=',
                'reservation.reservation_id'
            )
            ->where('reservation_stall.stall_id', $stall->stall_id)
            ->where(function ($query): void {
                $query->whereNull('reservation.contract_finalization_status')
                    ->orWhere(
                        'reservation.contract_finalization_status',
                        '!=',
                        Reservation::CONTRACT_FINALIZED
                    );
            })
            ->orderBy('reservation.reservation_id')
            ->get([
                'reservation.reservation_id',
                'reservation_stall.responsible_staff_id',
            ]);
        $staffIdsToLock = collect([
            $previousStaffId,
            $assignedStaffId,
        ])
            ->merge($preflightRequests->pluck('responsible_staff_id'))
            ->merge($preflightReservations->pluck('responsible_staff_id'))
            ->filter(fn ($staffId): bool => $staffId !== null)
            ->map(fn ($staffId): int => (int) $staffId)
            ->unique()
            ->sort()
            ->values();

        // Automatically update the price if the category changes.
        $data['rental_price'] = self::CATEGORY_PRICES[$data['stall_type']];

        [$stall, $previousStaffId, $oldMapId] = DB::transaction(function () use (
            $stall,
            $data,
            $previousStaffId,
            $assignedStaffId,
            $oldMapId,
            $newBlock,
            $assignmentTopologyChanged,
            $staffIdsToLock,
            $preflightRequests,
            $preflightReservations
        ): array {
            $lockedStaff = MarketStaff::query()
                ->whereIn('staff_id', $staffIdsToLock)
                ->orderBy('staff_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('staff_id');

            $assignment = DB::table('market_staff_blocks')
                ->where('block_number', $newBlock)
                ->lockForUpdate()
                ->first();
            $assignedStaff = $lockedStaff->get($assignedStaffId);

            if (
                ! $assignedStaff?->isEligibleForResponsibilities()
                || ! $assignment
                || (int) $assignment->staff_id !== $assignedStaffId
            ) {
                throw ValidationException::withMessages([
                    'map_id' => 'The block responsibility changed or its Market Staff member is inactive or has not completed account activation. Refresh and try again.',
                ]);
            }

            $currentRequests = DB::table('reservation_request_stall')
                ->join(
                    'reservation_requests',
                    'reservation_request_stall.request_id',
                    '=',
                    'reservation_requests.request_id'
                )
                ->where('reservation_request_stall.stall_id', $stall->stall_id)
                ->where('reservation_requests.request_status', ReservationRequest::STATUS_PENDING)
                ->orderBy('reservation_requests.request_id')
                ->get([
                    'reservation_requests.request_id',
                    'reservation_request_stall.responsible_staff_id',
                ]);
            $currentReservations = DB::table('reservation_stall')
                ->join(
                    'reservation',
                    'reservation_stall.reservation_id',
                    '=',
                    'reservation.reservation_id'
                )
                ->where('reservation_stall.stall_id', $stall->stall_id)
                ->where(function ($query): void {
                    $query->whereNull('reservation.contract_finalization_status')
                        ->orWhere(
                            'reservation.contract_finalization_status',
                            '!=',
                            Reservation::CONTRACT_FINALIZED
                        );
                })
                ->orderBy('reservation.reservation_id')
                ->get([
                    'reservation.reservation_id',
                    'reservation_stall.responsible_staff_id',
                ]);
            $assignmentSignature = static fn ($rows, string $parentKey): array => $rows
                ->map(fn ($row): array => [
                    (int) $row->{$parentKey},
                    $row->responsible_staff_id === null
                        ? null
                        : (int) $row->responsible_staff_id,
                ])
                ->all();

            if (
                $assignmentSignature($currentRequests, 'request_id')
                    !== $assignmentSignature($preflightRequests, 'request_id')
                || $assignmentSignature($currentReservations, 'reservation_id')
                    !== $assignmentSignature($preflightReservations, 'reservation_id')
            ) {
                throw ValidationException::withMessages([
                    'map_id' => 'Linked reservation responsibilities changed during the Stall update. Refresh and try again.',
                ]);
            }

            $requestIds = $currentRequests->pluck('request_id')->map(fn ($id): int => (int) $id);
            $reservationIds = $currentReservations->pluck('reservation_id')->map(fn ($id): int => (int) $id);
            ReservationRequest::query()
                ->whereIn('request_id', $requestIds)
                ->orderBy('request_id')
                ->lockForUpdate()
                ->get();
            $requestResponsibilities = DB::table('reservation_request_stall')
                ->whereIn('request_id', $requestIds)
                ->where('stall_id', $stall->stall_id)
                ->orderBy('request_id')
                ->lockForUpdate()
                ->get();
            Reservation::query()
                ->whereIn('reservation_id', $reservationIds)
                ->orderBy('reservation_id')
                ->lockForUpdate()
                ->get();
            $reservationResponsibilities = DB::table('reservation_stall')
                ->whereIn('reservation_id', $reservationIds)
                ->where('stall_id', $stall->stall_id)
                ->orderBy('reservation_id')
                ->lockForUpdate()
                ->get();
            $unexpectedStaffIds = $requestResponsibilities
                ->pluck('responsible_staff_id')
                ->merge($reservationResponsibilities->pluck('responsible_staff_id'))
                ->filter(fn ($staffId): bool => $staffId !== null)
                ->map(fn ($staffId): int => (int) $staffId)
                ->unique()
                ->reject(fn (int $staffId): bool => $lockedStaff->has($staffId));

            if ($unexpectedStaffIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'map_id' => 'A linked responsibility changed during the Stall update. Refresh and try again.',
                ]);
            }

            $mismatchedRequestIds = $requestResponsibilities
                ->filter(fn ($row): bool => (int) $row->responsible_staff_id !== $assignedStaffId)
                ->pluck('request_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $mismatchedReservationIds = $reservationResponsibilities
                ->filter(fn ($row): bool => (int) $row->responsible_staff_id !== $assignedStaffId)
                ->pluck('reservation_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if (
                $assignmentTopologyChanged
                && ($mismatchedRequestIds !== [] || $mismatchedReservationIds !== [])
            ) {
                $details = [];

                if ($mismatchedRequestIds !== []) {
                    $details[] = 'pending request(s) #'.implode(', #', $mismatchedRequestIds);
                }

                if ($mismatchedReservationIds !== []) {
                    $details[] = 'unfinalized reservation(s) #'.implode(', #', $mismatchedReservationIds);
                }

                throw ValidationException::withMessages([
                    'map_id' => 'This Stall cannot be reassigned because linked '.implode(' and ', $details).' have responsibilities that must be repaired first.',
                ]);
            }

            $lockedStall = Stall::query()
                ->whereKey($stall->stall_id)
                ->lockForUpdate()
                ->firstOrFail();
            $actualPreviousStaffId = (int) $lockedStall->staff_id;

            if ($actualPreviousStaffId !== $previousStaffId) {
                throw ValidationException::withMessages([
                    'map_id' => 'The stall responsibility changed before the update could be saved. Refresh and try again.',
                ]);
            }

            $lockedStall->update([
                ...$data,
                'staff_id' => $assignedStaffId,
            ]);

            return [$lockedStall, $actualPreviousStaffId, $oldMapId];
        }, 3);

        AuditLogger::record(
            $request,
            'updated',
            'Stalls',
            $previousStaffId !== $assignedStaffId || $oldMapId !== $stall->map_id
                ? "Updated stall assignment: Market Staff changed from ID #{$previousStaffId} to ID #{$assignedStaffId}; map changed from {$oldMapId} to {$stall->map_id}."
                : 'Updated a stall record.',
            $stall->stall_id
        );

        $newStaffId = $assignedStaffId;

        if ($previousStaffId !== $newStaffId) {
            $stallNumber = $data['stall_number'];
            $deliveries = [
                [
                    'staff_id' => $previousStaffId,
                    'notification' => new MarketStaffNotification(
                        eventType: 'stall.assignment.transferred_away',
                        title: 'Stall assignment transferred',
                        message: "Stall {$stallNumber} in Block {$newBlock} was reassigned from you to another Market Staff member by Market Administration.",
                        displayReference: "Stall {$stallNumber} | Block {$newBlock}",
                    ),
                ],
                [
                    'staff_id' => $newStaffId,
                    'notification' => new MarketStaffNotification(
                        eventType: 'stall.assignment.received',
                        title: 'Stall assignment received',
                        message: "Stall {$stallNumber} in Block {$newBlock} was assigned to you by Market Administration.",
                        displayReference: "Stall {$stallNumber} | Block {$newBlock}",
                    ),
                ],
            ];

            $assignmentNotifier->afterCommit($deliveries);
        }

        return redirect()->route('admin.stalls.index')
            ->with('success', "Stall {$stall->stall_number} updated successfully.");
    }

    // TEMPORARILY PLACE SELECTED STALLS UNDER MAINTENANCE
    public function setMaintenance(Request $request)
    {
        $data = $request->validate([
            'stall_ids' => ['required', 'array', 'min:1'],
            'stall_ids.*' => ['required', 'integer', 'distinct', 'exists:stall,stall_id'],
        ]);

        $today = now()->toDateString();

        try {
            DB::transaction(function () use ($data, $today) {
                $stalls = Stall::whereIn('stall_id', $data['stall_ids'])
                    ->where('is_archived', false)
                    ->lockForUpdate()
                    ->get();

                if ($stalls->count() !== count($data['stall_ids'])) {
                    throw ValidationException::withMessages([
                        'stall_ids' => 'One or more selected stalls are archived or unavailable.',
                    ]);
                }

                foreach ($stalls as $stall) {
                    $hasReservation = DB::table('reservation_stall')
                        ->join(
                            'reservation',
                            'reservation_stall.reservation_id',
                            '=',
                            'reservation.reservation_id'
                        )
                        ->where('reservation_stall.stall_id', $stall->stall_id)
                        ->whereIn('reservation.reservation_status', ['Pending', 'Confirmed'])
                        ->where(function ($query) use ($today) {
                            $query->whereNull('reservation_stall.end_date')
                                ->orWhereDate('reservation_stall.end_date', '>=', $today);
                        })
                        ->exists();

                    if (Schema::hasColumn('reservation', 'stall_id')) {
                        $hasLegacyReservation = DB::table('reservation')
                            ->where('stall_id', $stall->stall_id)
                            ->whereIn('reservation_status', ['Pending', 'Confirmed'])
                            ->where(function ($query) use ($today) {
                                $query->whereNull('end_date')
                                    ->orWhereDate('end_date', '>=', $today);
                            })
                            ->exists();

                        $hasReservation = $hasReservation || $hasLegacyReservation;
                    }

                    if ($hasReservation) {
                        throw ValidationException::withMessages([
                            'stall_ids' => "Cannot place {$stall->stall_number} under maintenance because it has a pending or confirmed active/upcoming reservation.",
                        ]);
                    }
                }

                foreach ($stalls as $stall) {
                    $stall->update([
                        'stall_status' => 'Under Maintenance',
                    ]);
                }
            });
        } catch (ValidationException $e) {
            throw $e;
        }

        foreach ($data['stall_ids'] as $stallId) {
            AuditLogger::record(
                $request,
                'maintenance_started',
                'Stalls',
                'Placed a stall under maintenance.',
                $stallId
            );
        }

        return redirect()->route('admin.stalls.index')
            ->with('success', 'Selected stalls have been placed under maintenance.');
    }

    // REACTIVATE SELECTED STALLS
    public function reactivate(Request $request)
    {
        $data = $request->validate([
            'stall_ids' => ['required', 'array', 'min:1'],
            'stall_ids.*' => ['required', 'integer', 'distinct', 'exists:stall,stall_id'],
        ]);

        $reactivatedStallIds = [];

        DB::transaction(function () use ($data, &$reactivatedStallIds) {
            $stalls = Stall::whereIn('stall_id', $data['stall_ids'])
                ->where('is_archived', false)
                ->lockForUpdate()
                ->get();

            if ($stalls->count() !== count($data['stall_ids'])) {
                throw ValidationException::withMessages([
                    'stall_ids' => 'One or more selected stalls are archived or unavailable.',
                ]);
            }

            foreach ($stalls as $stall) {
                if ($stall->stall_status !== 'Under Maintenance') {
                    continue;
                }

                // Clear maintenance, then recalculate the correct reservation status.
                $stall->stall_status = 'Available';
                $stall->saveQuietly();

                $stall->refreshStatus(true);
                $reactivatedStallIds[] = $stall->stall_id;
            }
        });

        foreach ($reactivatedStallIds as $stallId) {
            AuditLogger::record(
                $request,
                'reactivated',
                'Stalls',
                'Reactivated a stall and recalculated its reservation status.',
                $stallId
            );
        }

        return redirect()->route('admin.stalls.index')
            ->with('success', 'Selected stalls have been reactivated and their statuses recalculated.');
    }

    public function destroy(
        Request $request,
        Stall $stall,
        ReservationAvailability $availability
    ): RedirectResponse {
        $today = now()->toDateString();
        $stallNumber = $stall->stall_number;

        DB::transaction(function () use ($stall, $stallNumber, $today, $availability): void {
            $lockedStall = $availability
                ->lockStalls([(int) $stall->getKey()])
                ->first();

            if (! $lockedStall) {
                abort(404);
            }

            if ($lockedStall->is_archived) {
                throw ValidationException::withMessages([
                    'stall' => "Stall {$stallNumber} is already archived.",
                ]);
            }

            if ($availability->hasPendingRequestForStall((int) $lockedStall->stall_id)) {
                throw ValidationException::withMessages([
                    'stall' => "Cannot archive {$stallNumber}. It has a pending reservation request that must be resolved first.",
                ]);
            }

            if ($availability->hasOngoingFinalizedContract((int) $lockedStall->stall_id, $today)) {
                throw ValidationException::withMessages([
                    'stall' => "Cannot archive {$stallNumber}. It is linked to an ongoing finalized rental contract.",
                ]);
            }

            $hasActiveOrUpcomingReservations = $availability->hasCurrentOrUpcomingReservation(
                (int) $lockedStall->stall_id,
                $today
            );

            if (
                Schema::hasColumn('reservation', 'stall_id')
                && DB::table('reservation')
                    ->where('stall_id', $lockedStall->stall_id)
                    ->whereIn('reservation_status', ['Pending', 'Confirmed'])
                    ->where(function ($query) use ($today): void {
                        $query->whereNull('end_date')
                            ->orWhereDate('end_date', '>=', $today);
                    })
                    ->exists()
            ) {
                $hasActiveOrUpcomingReservations = true;
            }

            if (
                Schema::hasColumn('reservation', 'stall_id')
                && DB::table('reservation')
                    ->where('stall_id', $lockedStall->stall_id)
                    ->where('contract_finalization_status', Reservation::CONTRACT_FINALIZED)
                    ->whereIn('reservation_status', ['Confirmed', 'Completed'])
                    ->where(function ($query) use ($today): void {
                        $query->whereNull('end_date')
                            ->orWhereDate('end_date', '>=', $today);
                    })
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'stall' => "Cannot archive {$stallNumber}. It is linked to an ongoing finalized rental contract.",
                ]);
            }

            if ($hasActiveOrUpcomingReservations) {
                throw ValidationException::withMessages([
                    'stall' => "Cannot archive {$stallNumber}. It has an active or upcoming reservation.",
                ]);
            }

            $reservationIds = $this->reservationIdsForStall((int) $lockedStall->stall_id);

            if ($this->hasOutstandingInstallmentBalance($reservationIds)) {
                throw ValidationException::withMessages([
                    'stall' => "Cannot archive {$stallNumber}. It has outstanding installment balances.",
                ]);
            }

            if ($this->hasUnresolvedDelinquencyCase($reservationIds)) {
                throw ValidationException::withMessages([
                    'stall' => "Cannot archive {$stallNumber}. It has an unresolved delinquency case with an outstanding balance.",
                ]);
            }

            if ($this->hasOutstandingReservationBalance($reservationIds)) {
                throw ValidationException::withMessages([
                    'stall' => "Cannot archive {$stallNumber}. It has an outstanding rental balance.",
                ]);
            }

            $lockedStall->is_archived = true;
            $lockedStall->saveQuietly();
        }, 3);

        AuditLogger::record(
            $request,
            'archived',
            'Stalls',
            'Archived a stall.',
            $stall->stall_id
        );

        return redirect()->route('admin.stalls.index')
            ->with(
                'success',
                "Stall {$stallNumber} archived successfully."
            );
    }

    private function reservationIdsForStall(int $stallId): Collection
    {
        $reservationIds = DB::table('reservation_stall')
            ->where('stall_id', $stallId)
            ->pluck('reservation_id');

        if (Schema::hasColumn('reservation', 'stall_id')) {
            $reservationIds = $reservationIds->merge(
                DB::table('reservation')
                    ->where('stall_id', $stallId)
                    ->pluck('reservation_id')
            );
        }

        return $reservationIds->unique()->values();
    }

    private function hasOutstandingReservationBalance(Collection $reservationIds): bool
    {
        if ($reservationIds->isEmpty()) {
            return false;
        }

        return Reservation::query()
            ->whereIn('reservation_id', $reservationIds)
            ->orderBy('reservation_id')
            ->lockForUpdate()
            ->get()
            ->contains(fn (Reservation $reservation): bool => $reservation->balance > 0);
    }

    private function hasOutstandingInstallmentBalance(Collection $reservationIds): bool
    {
        if ($reservationIds->isEmpty()) {
            return false;
        }

        return DB::table('installment_schedule')
            ->join(
                'installment_schedule_items',
                'installment_schedule.schedule_id',
                '=',
                'installment_schedule_items.schedule_id'
            )
            ->whereIn('installment_schedule.reservation_id', $reservationIds)
            ->whereColumn(
                'installment_schedule_items.amount_paid',
                '<',
                'installment_schedule_items.amount_due'
            )
            ->exists();
    }

    private function hasUnresolvedDelinquencyCase(Collection $reservationIds): bool
    {
        if ($reservationIds->isEmpty()) {
            return false;
        }

        return DB::table('delinquency_cases')
            ->whereIn('reservation_id', $reservationIds)
            ->where('current_outstanding_balance', '>', 0)
            ->exists();
    }

    private function archiveEventsFor(array $stallIds): Collection
    {
        if ($stallIds === []) {
            return collect();
        }

        return AuditLog::query()
            ->where('module', 'Stalls')
            ->where('action', 'archived')
            ->whereIn('affected_record_id', array_map('strval', $stallIds))
            ->orderByDesc('created_at')
            ->get(['affected_record_id', 'actor_name', 'created_at'])
            ->groupBy('affected_record_id')
            ->map(fn ($events) => $events->first());
    }

    // GET STALL DETAILS USING ITS MAP ID
    public function mapDetails($mapId)
    {
        // Archived stalls retain their unique map position until restored.
        $stall = Stall::with('staff')
            ->where('map_id', $mapId)
            ->first();

        if ($stall) {
            $isArchived = (bool) $stall->is_archived;

            return response()->json([
                'registered' => true,
                'is_archived' => $isArchived,
                'stall_id' => $stall->stall_id,
                'stall_number' => $stall->stall_number,
                'map_id' => $stall->map_id,
                'stall_type' => $stall->stall_type,
                'stall_location' => $stall->stall_location,
                'stall_status' => $isArchived ? 'Archived' : $stall->stall_status,
                'rental_price' => $stall->rental_price,
                'staff_name' => $stall->staff
                    ? $stall->staff->first_name.' '.$stall->staff->last_name
                    : 'Not assigned',
                'message' => $isArchived
                    ? 'This map position belongs to an archived stall. Restore the existing stall before using this position.'
                    : 'Stall information loaded successfully.',
            ]);
        }

        // If not registered or archived, identify its block assignment.
        try {
            $staffId = $this->assignedStaffId($mapId);

            $staff = MarketStaff::find($staffId);

            return response()->json([
                'registered' => false,
                'stall_id' => null,
                'stall_number' => 'Not registered',
                'map_id' => $mapId,
                'stall_type' => null,
                'stall_location' => null,
                'stall_status' => 'Not registered',
                'rental_price' => null,
                'staff_name' => $staff
                    ? $staff->first_name.' '.$staff->last_name
                    : 'Not assigned',
                'message' => 'This map position has not been registered yet.',
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'registered' => false,
                'message' => $e->validator->errors()->first('map_id')
                    ?? 'Unable to identify the assigned Market Staff member.',
                'stall_status' => 'Not registered',
                'staff_name' => 'Not assigned',
            ]);
        }

    }

    // AUTOMATICALLY IDENTIFY THE MARKET STAFF ASSIGNED TO A MAP BLOCK

    private function blockNumberFromMapId(
        string $mapId,
        string $errorKey = 'map_id'
    ): int
    {
        if (! preg_match('/^GF-BLOCK-(\d+)-STALL-\d+$/', $mapId, $matches)) {
            throw ValidationException::withMessages([
                $errorKey => 'Please select a valid stall from the Ground Floor Market Map.',
            ]);
        }

        return (int) $matches[1];
    }

    private function assignedStaffId(string $mapId): int
    {
        $blockNumber = $this->blockNumberFromMapId($mapId);

        // Get the current staff assignment for this block.
        $assignment = DB::table('market_staff_blocks')
            ->where('block_number', $blockNumber)
            ->first();

        if (! $assignment) {
            throw ValidationException::withMessages([
                'map_id' => "Block {$blockNumber} has no assigned Market Staff member.",
            ]);
        }

        // Make sure the assigned staff member is eligible for responsibilities.
        $staff = MarketStaff::query()
            ->eligibleForResponsibilities()
            ->where('staff_id', $assignment->staff_id)
            ->first();

        if (! $staff) {
            throw ValidationException::withMessages([
                'map_id' => "The Market Staff assigned to Block {$blockNumber} is inactive or has not completed account activation. Please resolve the block assignment first.",
            ]);
        }

        return (int) $staff->staff_id;
    }

    // VALIDATE STALL INFORMATION
    private function validated(Request $request, ?Stall $stall = null): array
    {
        return $request->validate([
            'stall_number' => [
                'required',
                'string',
                'max:20',
                Rule::unique('stall', 'stall_number')
                    ->ignore($stall?->stall_id, 'stall_id'),
            ],

            'map_id' => [
                'required',
                'string',
                'max:100',
                Rule::unique('stall', 'map_id')
                    ->ignore($stall?->stall_id, 'stall_id'),
            ],

            'stall_location' => ['nullable', 'string', 'max:100'],

            'stall_type' => [
                'required',
                'string',
                Rule::in(array_keys(self::CATEGORY_PRICES)),
            ],

            'stall_status' => [
                'required',
                Rule::in(Stall::STATUSES),
            ],

            'description' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
