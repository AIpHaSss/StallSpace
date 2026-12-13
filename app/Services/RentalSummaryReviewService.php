<?php

namespace App\Services;

use App\Models\AdditionalRentalCharge;
use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\Payment;
use App\Models\RentalSummaryEndorsementStall;
use App\Models\RentalSummaryReviewCycle;
use App\Models\RentalSummaryStaffEndorsement;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\ReservationStall;
use App\Models\Stall;
use App\Models\Vendor;
use App\Support\AuditLogger;
use App\Support\PortalNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class RentalSummaryReviewService
{
    public function __construct(
        private readonly PortalNotificationService $notifications
    ) {}

    public function state(Reservation $reservation, ?int $visibleStaffId = null): array
    {
        $responsibilities = $this->responsibilities((int) $reservation->reservation_id);
        $charges = $this->chargeSnapshots((int) $reservation->reservation_id);
        $cycles = $this->cycles((int) $reservation->reservation_id);

        return $this->buildState(
            $reservation,
            $responsibilities,
            $charges,
            $cycles,
            $visibleStaffId
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function statesFor(Collection $reservations): array
    {
        $reservationIds = $reservations
            ->pluck('reservation_id')
            ->map(fn ($reservationId): int => (int) $reservationId)
            ->unique()
            ->values()
            ->all();

        if ($reservationIds === []) {
            return [];
        }

        $responsibilitiesByReservation = ReservationStall::query()
            ->whereIn('reservation_id', $reservationIds)
            ->with(['stall', 'responsibleStaff'])
            ->orderBy('reservation_id')
            ->orderBy('stall_id')
            ->get()
            ->groupBy('reservation_id');

        $chargesByReservation = AdditionalRentalCharge::query()
            ->whereIn('reservation_id', $reservationIds)
            ->with('stall')
            ->orderBy('reservation_id')
            ->orderBy('additional_charge_id')
            ->get()
            ->groupBy('reservation_id');

        $cyclesByReservation = RentalSummaryReviewCycle::query()
            ->whereIn('reservation_id', $reservationIds)
            ->orderBy('reservation_id')
            ->orderBy('cycle_number')
            ->with(['endorsements.stallScopes'])
            ->get()
            ->groupBy('reservation_id');

        $paidTotals = Payment::query()
            ->whereIn('reservation_id', $reservationIds)
            ->whereIn('payment_status', ['Paid', 'Recorded'])
            ->groupBy('reservation_id')
            ->selectRaw('reservation_id, COALESCE(SUM(amount), 0) as paid_total')
            ->pluck('paid_total', 'reservation_id');

        $missingStallsByReservation = $this->missingResponsibilityStallsForMany(
            $reservationIds,
            $responsibilitiesByReservation,
            $chargesByReservation
        );

        $states = [];
        foreach ($reservations as $reservation) {
            $reservationId = (int) $reservation->reservation_id;
            $states[$reservationId] = $this->buildState(
                $reservation,
                $responsibilitiesByReservation->get($reservationId, collect()),
                $chargesByReservation->get($reservationId, collect()),
                $cyclesByReservation->get($reservationId, collect()),
                null,
                $missingStallsByReservation[$reservationId] ?? [],
                (float) ($paidTotals->get($reservationId) ?? 0)
            );
        }

        return $states;
    }

    public function assertApprovedAndCurrentForFinalization(Reservation $reservation): void
    {
        $reservationId = (int) $reservation->reservation_id;
        $responsibilities = $this->responsibilities($reservationId, true);
        $ineligibleStaffStalls = $responsibilities
            ->filter(fn (ReservationStall $responsibility): bool => ! $responsibility->responsibleStaff
                || ! $responsibility->responsibleStaff->isEligibleForResponsibilities())
            ->map(fn (ReservationStall $responsibility): string => (string) (
                $responsibility->stall?->stall_number ?? 'Stall #'.$responsibility->stall_id
            ))
            ->values()
            ->all();

        if ($ineligibleStaffStalls !== []) {
            throw ValidationException::withMessages([
                'contract_finalization' => 'The responsible Market Staff account must be Active and activated for: '
                    .implode(', ', $ineligibleStaffStalls).'.',
            ]);
        }

        $staleAssignmentStalls = $responsibilities
            ->filter(fn (ReservationStall $responsibility): bool => ! $responsibility->stall
                || (int) $responsibility->responsible_staff_id
                    !== (int) $responsibility->stall->staff_id)
            ->map(fn (ReservationStall $responsibility): string => (string) (
                $responsibility->stall?->stall_number ?? 'Stall #'.$responsibility->stall_id
            ))
            ->values()
            ->all();

        if ($staleAssignmentStalls !== []) {
            throw ValidationException::withMessages([
                'contract_finalization' => 'The responsible Market Staff assignment no longer matches the current Stall owner for: '
                    .implode(', ', $staleAssignmentStalls).'. Repair these responsibilities before finalization.',
            ]);
        }

        $charges = $this->chargeSnapshots($reservationId, true);
        $missingStalls = $this->missingResponsibilityStalls(
            $reservationId,
            $responsibilities,
            $charges
        );

        if ($missingStalls !== []) {
            throw ValidationException::withMessages([
                'contract_finalization' => 'Reservation stall responsibility rows are missing or ambiguous: '
                    .implode(', ', $missingStalls).'. Repair them or request manual Admin investigation before finalization.',
            ]);
        }

        $stallIds = $responsibilities
            ->pluck('stall_id')
            ->merge($charges->pluck('stall_id'))
            ->map(fn ($stallId): int => (int) $stallId)
            ->unique()
            ->sort()
            ->values();
        $stalls = Stall::query()
            ->whereIn('stall_id', $stallIds)
            ->orderBy('stall_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('stall_id');

        foreach ($responsibilities as $responsibility) {
            $responsibility->setRelation(
                'stall',
                $stalls->get((int) $responsibility->stall_id)
            );
        }

        foreach ($charges as $charge) {
            $charge->setRelation(
                'stall',
                $stalls->get((int) $charge->stall_id)
            );
        }

        $cycles = $this->cycles($reservationId, true);
        $latestCycle = $cycles->last();

        if (! $latestCycle) {
            throw ValidationException::withMessages([
                'contract_finalization' => 'The Rental Summary must be approved by the Admin before contract finalization.',
            ]);
        }

        if ($latestCycle->status !== RentalSummaryReviewCycle::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'contract_finalization' => 'All required Staff endorsements and Admin approval must be completed before contract finalization.',
            ]);
        }

        $state = $this->buildState(
            $reservation,
            $responsibilities,
            $charges,
            $cycles
        );

        if ($state['status'] !== RentalSummaryReviewCycle::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'contract_finalization' => 'The approved Rental Summary is no longer current. Please complete the required re-endorsement and Admin review before finalizing the contract.',
            ]);
        }
    }

    public function endorse(
        Request $request,
        Reservation $reservation,
        MarketStaff $staff,
        string $remarks
    ): void {
        if (trim($remarks) === '') {
            throw ValidationException::withMessages([
                'remarks' => 'Endorsement remarks are required.',
            ]);
        }

        DB::transaction(function () use ($request, $reservation, $staff, $remarks): void {
            $lockedStaff = MarketStaff::query()
                ->whereKey($staff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedStaff->isEligibleForResponsibilities()) {
                throw ValidationException::withMessages([
                    'remarks' => 'Only Active, activated Market Staff can endorse a Rental Summary.',
                ]);
            }

            $lockedReservation = Reservation::query()
                ->whereKey($reservation->reservation_id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertReviewable($lockedReservation);

            $responsibilities = $this->responsibilities(
                (int) $lockedReservation->reservation_id,
                true
            );
            $staffResponsibilities = $responsibilities
                ->where('responsible_staff_id', $lockedStaff->staff_id)
                ->values();

            abort_if($staffResponsibilities->isEmpty(), 404);

            $charges = $this->chargeSnapshots(
                (int) $lockedReservation->reservation_id,
                true
            );
            $cycles = $this->cycles(
                (int) $lockedReservation->reservation_id,
                true
            );
            $state = $this->buildState(
                $lockedReservation,
                $responsibilities,
                $charges,
                $cycles
            );
            $cycle = $cycles->last();

            if (
                $cycle
                && (
                    $cycle->status === RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION
                    || (
                        $cycle->status === RentalSummaryReviewCycle::STATUS_APPROVED
                        && $state['status'] !== RentalSummaryReviewCycle::STATUS_APPROVED
                    )
                )
            ) {
                $cycle = RentalSummaryReviewCycle::query()->create([
                    'reservation_id' => $lockedReservation->reservation_id,
                    'cycle_number' => (int) $cycle->cycle_number + 1,
                    'status' => RentalSummaryReviewCycle::STATUS_AWAITING_STAFF_ENDORSEMENTS,
                ]);
                $cycles = $this->cycles((int) $lockedReservation->reservation_id, true);
            } elseif (
                $cycle
                && $cycle->status === RentalSummaryReviewCycle::STATUS_APPROVED
            ) {
                throw ValidationException::withMessages([
                    'endorsement' => 'This rental summary has already been approved.',
                ]);
            }

            if (! $cycle) {
                $cycle = RentalSummaryReviewCycle::query()->create([
                    'reservation_id' => $lockedReservation->reservation_id,
                    'cycle_number' => 1,
                    'status' => RentalSummaryReviewCycle::STATUS_AWAITING_STAFF_ENDORSEMENTS,
                ]);
                $cycles = $this->cycles((int) $lockedReservation->reservation_id, true);
            }

            $cycleEndorsements = $cycle->endorsements;
            $latestEndorsement = $cycleEndorsements
                ->where('staff_id', $staff->staff_id)
                ->sortByDesc('version')
                ->first();
            $scopeSnapshot = $this->scopeSnapshot(
                $lockedReservation,
                $staffResponsibilities,
                $charges
            );

            if (
                $latestEndorsement
                && $this->snapshotsMatch(
                    $latestEndorsement->scope_snapshot,
                    $scopeSnapshot
                )
            ) {
                throw ValidationException::withMessages([
                    'endorsement' => 'Your current assigned stalls have already been endorsed for this review cycle.',
                ]);
            }

            $version = $latestEndorsement
                ? (int) $latestEndorsement->version + 1
                : 1;
            $endorsement = RentalSummaryStaffEndorsement::query()->create([
                'cycle_id' => $cycle->cycle_id,
                'staff_id' => $staff->staff_id,
                'staff_name' => $staff->full_name,
                'version' => $version,
                'remarks' => trim($remarks),
                'scope_snapshot' => $scopeSnapshot,
                'submitted_at' => now(),
            ]);

            foreach ($staffResponsibilities as $responsibility) {
                RentalSummaryEndorsementStall::query()->create([
                    'endorsement_id' => $endorsement->endorsement_id,
                    'stall_id' => $responsibility->stall_id,
                    'stall_number' => $responsibility->stall?->stall_number ?? 'Unknown',
                    'map_id' => $responsibility->stall?->map_id,
                ]);
            }

            $cycles = $this->cycles((int) $lockedReservation->reservation_id, true);
            $state = $this->buildState(
                $lockedReservation,
                $responsibilities,
                $charges,
                $cycles
            );
            $cycle->update([
                'status' => $state['status'] === RentalSummaryReviewCycle::STATUS_PENDING_ADMIN_REVIEW
                    ? RentalSummaryReviewCycle::STATUS_PENDING_ADMIN_REVIEW
                    : RentalSummaryReviewCycle::STATUS_AWAITING_STAFF_ENDORSEMENTS,
            ]);

            $request->attributes->set('audit_actor_type', 'market_staff');
            AuditLogger::record(
                $request,
                'rental_summary_staff_endorsed',
                'Rental Summary Review',
                "Staff member {$staff->full_name} endorsed reservation #{$lockedReservation->reservation_id}, cycle {$cycle->cycle_number}, for stall(s) "
                    .$staffResponsibilities
                        ->map(fn (ReservationStall $responsibility): string => (string) ($responsibility->stall?->stall_number ?? $responsibility->stall_id))
                        ->implode(', ')
                    .". Remarks: {$remarks}",
                $cycle->cycle_id
            );
        });
    }

    public function decide(
        Request $request,
        Reservation $reservation,
        Administrator $administrator,
        string $decision,
        ?string $remarks
    ): void {
        $decisionStatus = match ($decision) {
            'approve' => RentalSummaryReviewCycle::STATUS_APPROVED,
            'return' => RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION,
            default => throw new \InvalidArgumentException('Unsupported rental summary decision.'),
        };
        $normalizedRemarks = trim((string) $remarks);

        if ($decision === 'return' && $normalizedRemarks === '') {
            throw ValidationException::withMessages([
                'remarks' => 'Admin remarks are required when returning a Rental Summary for correction.',
            ]);
        }

        DB::transaction(function () use (
            $request,
            $reservation,
            $administrator,
            $decision,
            $decisionStatus,
            $normalizedRemarks
        ): void {
            $lockedReservation = Reservation::query()
                ->whereKey($reservation->reservation_id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertReviewable($lockedReservation);

            $responsibilities = $this->responsibilities(
                (int) $lockedReservation->reservation_id,
                true
            );
            $charges = $this->chargeSnapshots(
                (int) $lockedReservation->reservation_id,
                true
            );
            $cycles = $this->cycles(
                (int) $lockedReservation->reservation_id,
                true
            );
            $state = $this->buildState(
                $lockedReservation,
                $responsibilities,
                $charges,
                $cycles
            );
            $cycle = $cycles->last();

            if (
                $cycle
                && $state['status'] !== $cycle->status
                && in_array(
                    $state['status'],
                    [
                        RentalSummaryReviewCycle::STATUS_AWAITING_STAFF_ENDORSEMENTS,
                        RentalSummaryReviewCycle::STATUS_PENDING_ADMIN_REVIEW,
                    ],
                    true
                )
            ) {
                $cycle->update(['status' => $state['status']]);
            }

            if (
                ! $cycle
                || $state['status'] !== RentalSummaryReviewCycle::STATUS_PENDING_ADMIN_REVIEW
            ) {
                throw ValidationException::withMessages([
                    'review' => 'The Rental Summary is not ready for Admin review. All currently responsible Staff members must endorse their assigned stall details first.',
                ]);
            }

            $cycle->update([
                'status' => $decisionStatus,
                'admin_id' => $administrator->admin_id,
                'admin_name' => trim($administrator->first_name.' '.$administrator->last_name),
                'admin_remarks' => $normalizedRemarks !== '' ? $normalizedRemarks : null,
                'decided_at' => now(),
                'vendor_notification_status' => 'Pending',
                'vendor_notification_attempted_at' => now(),
                'vendor_notification_sent_at' => null,
                'vendor_notification_error' => null,
            ]);

            $request->attributes->set('audit_actor_type', 'admin');
            AuditLogger::record(
                $request,
                $decision === 'approve'
                    ? 'rental_summary_approved'
                    : 'rental_summary_returned_for_correction',
                'Rental Summary Review',
                "Reservation #{$lockedReservation->reservation_id}, review cycle {$cycle->cycle_number}: {$decisionStatus} by {$cycle->admin_name}."
                    .($normalizedRemarks !== '' ? " Remarks: {$normalizedRemarks}" : ''),
                $cycle->cycle_id
            );

            $cycleId = (int) $cycle->cycle_id;
            DB::afterCommit(function () use ($cycleId): void {
                $this->deliverVendorDecisionNotification($cycleId);
            });
        });
    }

    public function recoverPendingVendorNotifications(): array
    {
        $attempted = 0;
        $sent = 0;
        $failed = 0;

        $cycleIds = RentalSummaryReviewCycle::query()
            ->whereIn('vendor_notification_status', ['Pending', 'Failed'])
            ->whereIn('status', [
                RentalSummaryReviewCycle::STATUS_APPROVED,
                RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION,
            ])
            ->whereNotNull('admin_id')
            ->orderBy('cycle_id')
            ->pluck('cycle_id');

        foreach ($cycleIds as $cycleId) {
            $attempted++;
            $result = $this->deliverVendorDecisionNotification((int) $cycleId);

            if ($result === 'sent') {
                $sent++;
            } elseif ($result === 'failed') {
                $failed++;
            }
        }

        return [
            'attempted' => $attempted,
            'sent' => $sent,
            'failed' => $failed,
        ];
    }

    private function deliverVendorDecisionNotification(int $cycleId): string
    {
        try {
            return DB::transaction(function () use ($cycleId): string {
                $cycle = RentalSummaryReviewCycle::query()
                    ->whereKey($cycleId)
                    ->lockForUpdate()
                    ->first();

                if (! $cycle) {
                    return 'skipped';
                }

                if ($cycle->vendor_notification_status === 'Sent') {
                    return 'sent';
                }

                if (
                    ! in_array($cycle->vendor_notification_status, ['Pending', 'Failed'], true)
                    || ! in_array($cycle->status, [
                        RentalSummaryReviewCycle::STATUS_APPROVED,
                        RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION,
                    ], true)
                    || $cycle->admin_id === null
                ) {
                    return 'skipped';
                }

                $reservation = $cycle->reservation()->first();
                $vendor = $reservation?->vendor()->first();

                if (! $reservation || ! $vendor instanceof Vendor) {
                    throw new RuntimeException('The Rental Summary decision Vendor could not be loaded.');
                }

                if ($this->decisionNotificationExists($vendor, $cycle)) {
                    $this->markDecisionNotificationSent($cycle);

                    return 'sent';
                }

                $isApproved = $cycle->status === RentalSummaryReviewCycle::STATUS_APPROVED;
                $remarks = trim((string) $cycle->admin_remarks);
                $message = $isApproved
                    ? "The Rental Summary for reservation {$reservation->code} has been approved by Market Admin. This decision does not finalize the rental contract."
                    : "The Rental Summary for reservation {$reservation->code} was returned for correction by Market Admin. Please coordinate with your assigned Market Staff."
                        .($remarks !== '' ? " Admin remarks: {$remarks}" : '');

                if ($isApproved && $remarks !== '') {
                    $message .= ' Admin remarks: '.$remarks;
                }

                $this->notifications->send(
                    $vendor,
                    category: $isApproved
                        ? 'rental_summary.approved'
                        : 'rental_summary.returned_for_correction',
                    title: $isApproved
                        ? 'Rental Summary approved'
                        : 'Rental Summary returned for correction',
                    message: $message,
                    relatedRecordType: 'rental_summary_review_cycle',
                    relatedRecordId: (int) $cycle->cycle_id,
                    destinationRoute: 'vendor.payments.index',
                    displayReference: $reservation->code
                );
                $this->markDecisionNotificationSent($cycle);

                return 'sent';
            });
        } catch (Throwable $exception) {
            try {
                DB::transaction(function () use ($cycleId, $exception): void {
                    $cycle = RentalSummaryReviewCycle::query()
                        ->whereKey($cycleId)
                        ->lockForUpdate()
                        ->first();

                    if (! $cycle || $cycle->vendor_notification_status === 'Sent') {
                        return;
                    }

                    $reservation = $cycle->reservation()->first();
                    $vendor = $reservation?->vendor()->first();

                    if ($vendor instanceof Vendor && $this->decisionNotificationExists($vendor, $cycle)) {
                        $this->markDecisionNotificationSent($cycle);

                        return;
                    }

                    if (in_array($cycle->status, [
                        RentalSummaryReviewCycle::STATUS_APPROVED,
                        RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION,
                    ], true)) {
                        $cycle->update([
                            'vendor_notification_status' => 'Failed',
                            'vendor_notification_attempted_at' => now(),
                            'vendor_notification_error' => mb_substr($exception->getMessage(), 0, 1000),
                        ]);
                    }
                });
            } catch (Throwable $recordingException) {
                report($recordingException);
            }

            report($exception);

            return 'failed';
        }
    }

    private function markDecisionNotificationSent(RentalSummaryReviewCycle $cycle): void
    {
        $cycle->update([
            'vendor_notification_status' => 'Sent',
            'vendor_notification_attempted_at' => now(),
            'vendor_notification_sent_at' => now(),
            'vendor_notification_error' => null,
        ]);
    }

    private function decisionNotificationExists(
        Vendor $vendor,
        RentalSummaryReviewCycle $cycle
    ): bool {
        return $vendor->notifications()
            ->where('data->related_record_type', 'rental_summary_review_cycle')
            ->where('data->related_record_id', (int) $cycle->cycle_id)
            ->whereIn('data->event_type', [
                'rental_summary.approved',
                'rental_summary.returned_for_correction',
            ])
            ->exists();
    }

    private function assertReviewable(Reservation $reservation): void
    {
        if ($reservation->contract_finalization_status === Reservation::CONTRACT_FINALIZED) {
            throw ValidationException::withMessages([
                'review' => 'The rental contract has already been finalized. The Rental Summary is read-only.',
            ]);
        }

        if (
            $reservation->reservation_status !== 'Confirmed'
            || $reservation->contract_finalization_status === null
        ) {
            throw ValidationException::withMessages([
                'review' => 'Only confirmed reservations in the contract workflow can be endorsed or reviewed.',
            ]);
        }
    }

    private function responsibilities(int $reservationId, bool $lock = false): Collection
    {
        $query = ReservationStall::query()
            ->where('reservation_id', $reservationId)
            ->with(['stall', 'responsibleStaff'])
            ->orderBy('stall_id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function chargeSnapshots(int $reservationId, bool $lock = false): Collection
    {
        $query = AdditionalRentalCharge::query()
            ->where('reservation_id', $reservationId)
            ->with(['stall', 'payments'])
            ->orderBy('additional_charge_id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function cycles(int $reservationId, bool $lock = false): Collection
    {
        $query = RentalSummaryReviewCycle::query()
            ->where('reservation_id', $reservationId)
            ->orderBy('cycle_number')
            ->with(['endorsements.stallScopes']);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function buildState(
        Reservation $reservation,
        Collection $responsibilities,
        Collection $charges,
        Collection $cycles,
        ?int $visibleStaffId = null,
        ?array $precomputedMissingStalls = null,
        ?float $precomputedPaidTotal = null
    ): array {
        $assignedResponsibilities = $responsibilities
            ->filter(fn (ReservationStall $responsibility): bool => $responsibility->responsible_staff_id !== null)
            ->groupBy(fn (ReservationStall $responsibility): int => (int) $responsibility->responsible_staff_id);
        $unassignedStalls = $responsibilities
            ->filter(fn (ReservationStall $responsibility): bool => $responsibility->responsible_staff_id === null)
            ->map(fn (ReservationStall $responsibility): string => (string) ($responsibility->stall?->stall_number ?? 'Stall #'.$responsibility->stall_id))
            ->values()
            ->all();
        $staleAssignmentStalls = $responsibilities
            ->filter(fn (ReservationStall $responsibility): bool => $responsibility->responsible_staff_id !== null
                && (
                    ! $responsibility->stall
                    || (int) $responsibility->responsible_staff_id
                        !== (int) $responsibility->stall->staff_id
                ))
            ->map(fn (ReservationStall $responsibility): string => (string) (
                $responsibility->stall?->stall_number ?? 'Stall #'.$responsibility->stall_id
            ))
            ->values()
            ->all();
        $unassignedStalls = array_values(array_unique(array_merge(
            $unassignedStalls,
            $staleAssignmentStalls,
            $precomputedMissingStalls
                ?? $this->missingResponsibilityStalls(
                    (int) $reservation->reservation_id,
                    $responsibilities,
                    $charges
                )
        )));
        $currentCycle = $cycles->last();
        $currentEndorsements = $currentCycle?->endorsements ?? collect();
        $latestByStaff = $currentEndorsements
            ->groupBy(fn (RentalSummaryStaffEndorsement $endorsement): int => (int) $endorsement->staff_id)
            ->map(fn (Collection $versions): RentalSummaryStaffEndorsement => $versions
                ->sortByDesc('version')
                ->first());
        $allProgress = [];

        foreach ($assignedResponsibilities as $staffId => $staffResponsibilities) {
            $responsibleStaff = $staffResponsibilities->first()?->responsibleStaff;
            $staffIsEligible = $responsibleStaff?->isEligibleForResponsibilities() ?? false;
            $scopeSnapshot = $this->scopeSnapshot(
                $reservation,
                $staffResponsibilities,
                $charges,
                $precomputedPaidTotal
            );
            $latest = $latestByStaff->get((int) $staffId);
            $scopeMatches = $latest
                && $this->snapshotsMatch($latest->scope_snapshot, $scopeSnapshot);

            if (! $staffIsEligible) {
                $endorsementStatus = 'Staff account is inactive or awaiting activation';
            } elseif ($currentCycle?->status === RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION) {
                $endorsementStatus = 'Requires resubmission';
            } elseif ($scopeMatches) {
                $endorsementStatus = 'Submitted';
            } elseif ($latest) {
                $endorsementStatus = 'Requires re-endorsement';
            } else {
                $endorsementStatus = 'Outstanding';
            }

            $firstResponsibility = $staffResponsibilities->first();
            $allProgress[] = [
                'staff_id' => (int) $staffId,
                'staff_name' => $responsibleStaff?->full_name
                    ?? $latest?->staff_name
                    ?? 'Staff #'.$staffId,
                'staff_is_eligible' => $staffIsEligible,
                'staff_status' => $responsibleStaff?->status,
                'activation_required' => $responsibleStaff?->activation_required,
                'stall_numbers' => $staffResponsibilities
                    ->map(fn (ReservationStall $responsibility): string => (string) ($responsibility->stall?->stall_number ?? 'Stall #'.$responsibility->stall_id))
                    ->values()
                    ->all(),
                'stall_ids' => $staffResponsibilities
                    ->pluck('stall_id')
                    ->map(fn ($stallId): int => (int) $stallId)
                    ->values()
                    ->all(),
                'status' => $endorsementStatus,
                'remarks' => $latest?->remarks,
                'submitted_at' => $latest?->submitted_at,
                'latest_endorsement_id' => $latest?->endorsement_id,
                'latest_version' => $latest?->version,
            ];
        }

        $isComplete = $allProgress !== []
            && $unassignedStalls === []
            && collect($allProgress)->every(
                fn (array $progress): bool => $progress['status'] === 'Submitted'
            );

        if ($currentCycle?->status === RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION) {
            $status = RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION;
        } elseif ($currentCycle?->status === RentalSummaryReviewCycle::STATUS_APPROVED) {
            $status = $isComplete
                ? RentalSummaryReviewCycle::STATUS_APPROVED
                : RentalSummaryReviewCycle::STATUS_AWAITING_STAFF_ENDORSEMENTS;
        } else {
            $status = $isComplete
                ? RentalSummaryReviewCycle::STATUS_PENDING_ADMIN_REVIEW
                : RentalSummaryReviewCycle::STATUS_AWAITING_STAFF_ENDORSEMENTS;
        }

        $visibleProgress = $visibleStaffId === null
            ? $allProgress
            : array_values(array_filter(
                $allProgress,
                fn (array $progress): bool => $progress['staff_id'] === $visibleStaffId
            ));

        $history = $cycles->map(function (RentalSummaryReviewCycle $cycle) use ($visibleStaffId): array {
            $endorsements = $cycle->endorsements;
            $latestVersions = $endorsements
                ->groupBy(fn (RentalSummaryStaffEndorsement $endorsement): int => (int) $endorsement->staff_id)
                ->map(fn (Collection $versions): int => (int) $versions->max('version'));

            if ($visibleStaffId !== null) {
                $endorsements = $endorsements
                    ->where('staff_id', $visibleStaffId)
                    ->values();
            }

            return [
                'cycle_id' => (int) $cycle->cycle_id,
                'cycle_number' => (int) $cycle->cycle_number,
                'status' => $cycle->status,
                'admin_id' => $cycle->admin_id,
                'admin_name' => $cycle->admin_name,
                'admin_remarks' => $cycle->admin_remarks,
                'decided_at' => $cycle->decided_at,
                'endorsements' => $endorsements
                    ->sortBy(['staff_id', 'version'])
                    ->map(fn (RentalSummaryStaffEndorsement $endorsement): array => [
                        'staff_id' => (int) $endorsement->staff_id,
                        'staff_name' => $endorsement->staff_name,
                        'version' => (int) $endorsement->version,
                        'remarks' => $endorsement->remarks,
                        'submitted_at' => $endorsement->submitted_at,
                        'stall_numbers' => $endorsement->stallScopes
                            ->pluck('stall_number')
                            ->values()
                            ->all(),
                        'is_latest' => (int) $endorsement->version === $latestVersions->get(
                            (int) $endorsement->staff_id
                        ),
                    ])
                    ->values()
                    ->all(),
            ];
        })->values()->all();

        $ownProgress = $visibleStaffId === null
            ? null
            : collect($visibleProgress)->first();
        $isReadOnly = $reservation->contract_finalization_status
            === Reservation::CONTRACT_FINALIZED;
        $canEndorse = ! $isReadOnly
            && $visibleStaffId !== null
            && $ownProgress !== null
            && ($ownProgress['staff_is_eligible'] ?? false)
            && $status !== RentalSummaryReviewCycle::STATUS_APPROVED
            && $ownProgress['status'] !== 'Submitted';

        return [
            'status' => $status,
            'is_read_only' => $isReadOnly,
            'cycle_number' => $currentCycle
                ? (int) $currentCycle->cycle_number
                : 1,
            'current_cycle_id' => $currentCycle?->cycle_id,
            'staff_progress' => $visibleProgress,
            'history' => $history,
            'unassigned_stalls' => $unassignedStalls,
            'can_endorse' => $canEndorse,
            'can_approve' => ! $isReadOnly
                && $visibleStaffId === null
                && $status === RentalSummaryReviewCycle::STATUS_PENDING_ADMIN_REVIEW,
            'own_status' => $ownProgress['status'] ?? 'Not assigned',
        ];
    }

    private function scopeSnapshot(
        Reservation $reservation,
        Collection $responsibilities,
        Collection $charges,
        ?float $precomputedPaidTotal = null
    ): array {
        $stallIds = $responsibilities
            ->pluck('stall_id')
            ->map(fn ($stallId): int => (int) $stallId)
            ->sort()
            ->values();

        $stalls = $responsibilities
            ->sortBy('stall_id')
            ->map(fn (ReservationStall $responsibility): array => [
                'stall_id' => (int) $responsibility->stall_id,
                'stall_number' => (string) ($responsibility->stall?->stall_number ?? ''),
                'map_id' => $responsibility->stall?->map_id,
                'section' => $responsibility->stall?->section,
                'block_number' => $responsibility->stall?->block_number,
                'stall_location' => $responsibility->stall?->stall_location,
                'stall_type' => $responsibility->stall?->stall_type,
                'start_date' => $responsibility->start_date?->toDateString(),
                'end_date' => $responsibility->end_date?->toDateString(),
                'rental_months' => $responsibility->rental_months === null
                    ? null
                    : (int) $responsibility->rental_months,
                'monthly_rental_rate' => $responsibility->monthly_rental_rate === null
                    ? null
                    : number_format((float) $responsibility->monthly_rental_rate, 2, '.', ''),
                'rental_amount' => number_format((float) $responsibility->rental_amount, 2, '.', ''),
                'verification_status' => $responsibility->staff_verification_status
                    ?: ReservationStall::VERIFICATION_PENDING,
                'verification_remarks' => $responsibility->staff_verification_remarks,
                'verified_at' => $responsibility->staff_verified_at?->toISOString(),
                'verified_by_id' => $responsibility->staff_verified_by_id === null
                    ? null
                    : (int) $responsibility->staff_verified_by_id,
                'verified_by_name' => $responsibility->staff_verified_by_name,
            ])
            ->values()
            ->all();
        $additionalCharges = $charges
            ->filter(fn (AdditionalRentalCharge $charge): bool => $stallIds->contains((int) $charge->stall_id))
            ->sortBy('additional_charge_id')
            ->map(fn (AdditionalRentalCharge $charge): array => [
                'additional_charge_id' => (int) $charge->additional_charge_id,
                'stall_id' => (int) $charge->stall_id,
                'stall_number' => $charge->stall?->stall_number,
                'map_id' => $charge->stall?->map_id,
                'section' => $charge->stall?->section,
                'block_number' => $charge->stall?->block_number,
                'stall_location' => $charge->stall?->stall_location,
                'start_date' => $charge->start_date?->toDateString(),
                'end_date' => $charge->end_date?->toDateString(),
                'rental_months' => $charge->rental_months === null
                    ? null
                    : (int) $charge->rental_months,
                'rental_amount' => number_format((float) $charge->rental_amount, 2, '.', ''),
                'amount_paid' => number_format((float) $charge->amount_paid, 2, '.', ''),
                'payment_status' => $charge->payment_status,
                'outstanding_balance' => number_format((float) $charge->balance, 2, '.', ''),
            ])
            ->values()
            ->all();

        $amountPaid = $precomputedPaidTotal ?? $reservation->paid_total;
        $baseRentalTotal = (float) $reservation->total_amount;
        $outstandingBalance = max(0, $baseRentalTotal - $amountPaid);
        $paymentStatus = $baseRentalTotal <= 0 || $amountPaid >= $baseRentalTotal
            ? 'Up-to-Date'
            : ($amountPaid > 0 ? 'Partial' : 'Unpaid');

        return [
            'reservation' => [
                'reservation_id' => (int) $reservation->reservation_id,
                'reservation_status' => $reservation->reservation_status,
                'start_date' => $reservation->start_date?->toDateString(),
                'end_date' => $reservation->end_date?->toDateString(),
                'rental_months' => (int) $reservation->rental_months,
                'base_rental_total' => number_format((float) $reservation->total_amount, 2, '.', ''),
                'amount_paid' => number_format($amountPaid, 2, '.', ''),
                'outstanding_balance' => number_format($outstandingBalance, 2, '.', ''),
                'payment_status' => $paymentStatus,
                'contract_status' => $reservation->contract_finalization_status,
                'contract_finalized_at' => $reservation->contract_finalized_at?->toISOString(),
                'contract_finalized_by_name' => $reservation->contract_finalized_by_name,
            ],
            'stalls' => $stalls,
            'additional_charges' => $additionalCharges,
        ];
    }

    /**
     * @return list<string>
     */
    private function missingResponsibilityStalls(
        int $reservationId,
        Collection $responsibilities,
        Collection $charges
    ): array {
        return $this->missingResponsibilityStallsForMany(
            [$reservationId],
            collect([$reservationId => $responsibilities]),
            collect([$reservationId => $charges])
        )[$reservationId] ?? [];
    }

    /**
     * @param  list<int>  $reservationIds
     * @return array<int, list<string>>
     */
    private function missingResponsibilityStallsForMany(
        array $reservationIds,
        Collection $responsibilitiesByReservation,
        Collection $chargesByReservation
    ): array {
        $approvedRequests = DB::table('reservation_requests')
            ->whereIn('reservation_id', $reservationIds)
            ->where('request_status', ReservationRequest::STATUS_APPROVED)
            ->orderBy('reservation_id')
            ->orderBy('request_id')
            ->get(['request_id', 'reservation_id']);
        $requestReservationIds = $approvedRequests
            ->pluck('reservation_id', 'request_id');
        $approvedRequestsByReservation = $approvedRequests->groupBy('reservation_id');
        $requestStallsByReservation = collect();

        if ($requestReservationIds->isNotEmpty()) {
            DB::table('reservation_request_stall')
                ->whereIn('request_id', $requestReservationIds->keys())
                ->orderBy('request_id')
                ->orderBy('stall_id')
                ->get(['request_id', 'stall_id'])
                ->each(function (object $row) use (
                    $requestReservationIds,
                    &$requestStallsByReservation
                ): void {
                    $reservationId = (int) $requestReservationIds->get($row->request_id);
                    $requestStallsByReservation->put(
                        $reservationId,
                        $requestStallsByReservation->get($reservationId, collect())
                            ->push((int) $row->stall_id)
                    );
                });
        }

        $expectedStallIdsByReservation = collect();
        foreach ($reservationIds as $reservationId) {
            $chargeStallIds = $chargesByReservation
                ->get($reservationId, collect())
                ->pluck('stall_id')
                ->filter()
                ->map(fn ($stallId): int => (int) $stallId);
            $requestStallIds = $requestStallsByReservation
                ->get($reservationId, collect());
            $expectedStallIdsByReservation->put(
                $reservationId,
                $chargeStallIds->merge($requestStallIds)->unique()->values()
            );
        }

        if (Schema::hasColumn('reservation', 'stall_id')) {
            DB::table('reservation')
                ->whereIn('reservation_id', $reservationIds)
                ->whereNotNull('stall_id')
                ->get(['reservation_id', 'stall_id'])
                ->each(function (object $row) use (&$expectedStallIdsByReservation): void {
                    $reservationId = (int) $row->reservation_id;
                    $expectedStallIdsByReservation->put(
                        $reservationId,
                        $expectedStallIdsByReservation->get($reservationId, collect())
                            ->push((int) $row->stall_id)
                            ->unique()
                            ->values()
                    );
                });
        }

        $missingIdsByReservation = collect();
        $allMissingIds = collect();
        foreach ($reservationIds as $reservationId) {
            if ($approvedRequestsByReservation->get($reservationId, collect())->count() > 1) {
                continue;
            }

            $knownStallIds = $responsibilitiesByReservation
                ->get($reservationId, collect())
                ->pluck('stall_id')
                ->map(fn ($stallId): int => (int) $stallId);
            $missingIds = $expectedStallIdsByReservation
                ->get($reservationId, collect())
                ->unique()
                ->reject(fn (int $stallId): bool => $knownStallIds->contains($stallId))
                ->values();
            $missingIdsByReservation->put($reservationId, $missingIds);
            $allMissingIds = $allMissingIds->merge($missingIds);
        }

        $stallNames = $allMissingIds->isEmpty()
            ? collect()
            : Stall::query()
                ->whereIn('stall_id', $allMissingIds->unique())
                ->get(['stall_id', 'stall_number'])
                ->keyBy('stall_id');
        $missingByReservation = [];

        foreach ($reservationIds as $reservationId) {
            if ($approvedRequestsByReservation->get($reservationId, collect())->count() > 1) {
                $missingByReservation[$reservationId] = [
                    'multiple approved requests are linked; manual Admin investigation required',
                ];

                continue;
            }

            $missingByReservation[$reservationId] = $missingIdsByReservation
                ->get($reservationId, collect())
                ->map(fn (int $stallId): string => $stallNames->get($stallId)?->stall_number
                    ?? "Stall #{$stallId}")
                ->all();
        }

        return $missingByReservation;
    }

    private function snapshotsMatch(mixed $previous, array $current): bool
    {
        return is_array($previous) && $previous === $current;
    }
}
