<?php

namespace App\Http\Controllers;

use App\Models\Administrator;
use App\Models\RentalContractRequirement;
use App\Models\Reservation;
use App\Models\ReservationStall;
use App\Services\RentalInstallmentScheduleService;
use App\Services\ReservationAvailability;
use App\Services\RentalSummaryReviewService;
use App\Support\AuditLogger;
use App\Support\PortalNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContractFinalizationController extends Controller
{
    public function markRequirementsSubmitted(
        Request $request,
        Reservation $reservation
    ): RedirectResponse {
        [$actorType, $actorId] = $this->actor($request);

        DB::transaction(function () use ($request, $reservation, $actorType, $actorId): void {
            $lockedReservation = $this->lockEditableReservation($reservation);
            $lockedReservation->update([
                'contract_finalization_status' => Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
                'requirements_submitted_at' => now(),
            ]);

            $request->attributes->set('audit_actor_type', $actorType);
            AuditLogger::record(
                $request,
                'rental_requirements_submitted',
                'Rental Contract Finalization',
                "Physical requirements were received for reservation #{$lockedReservation->reservation_id}.",
                $lockedReservation->reservation_id
            );
        });

        return back()->with('success', 'Physical requirements have been recorded as submitted.');
    }

    public function updateRequirement(
        Request $request,
        Reservation $reservation,
        RentalContractRequirement $requirement
    ): RedirectResponse {
        $data = $request->validate([
            'status' => [
                'required',
                Rule::in([
                    RentalContractRequirement::STATUS_PENDING,
                    RentalContractRequirement::STATUS_COMPLETED,
                ]),
            ],
            'remarks' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ]);
        [$actorType, $actorId, $actorName] = $this->actor($request);

        DB::transaction(function () use (
            $request,
            $reservation,
            $requirement,
            $data,
            $actorType,
            $actorId,
            $actorName
        ): void {
            $lockedReservation = $this->lockEditableReservation($reservation);

            if (! $lockedReservation->requirements_submitted_at) {
                throw ValidationException::withMessages([
                    'contract_requirements' => 'Record the physical requirements as submitted before verifying checklist items.',
                ]);
            }

            $lockedRequirement = RentalContractRequirement::query()
                ->whereKey($requirement->getKey())
                ->where('reservation_id', $lockedReservation->reservation_id)
                ->lockForUpdate()
                ->firstOrFail();
            $isCompleted = $data['status'] === RentalContractRequirement::STATUS_COMPLETED;

            $lockedRequirement->update([
                'status' => $data['status'],
                'remarks' => trim((string) ($data['remarks'] ?? '')) ?: null,
                'verified_by_type' => $isCompleted ? $actorType : null,
                'verified_by_id' => $isCompleted ? $actorId : null,
                'verified_by_name' => $isCompleted ? $actorName : null,
                'verified_at' => $isCompleted ? now() : null,
            ]);

            $lockedReservation->update([
                'contract_finalization_status' => Reservation::CONTRACT_UNDER_VERIFICATION,
            ]);

            $request->attributes->set('audit_actor_type', $actorType);
            AuditLogger::record(
                $request,
                $isCompleted
                    ? 'rental_requirement_verified'
                    : 'rental_requirement_marked_pending',
                'Rental Contract Finalization',
                "Requirement '{$lockedRequirement->requirement_type}' for reservation #{$lockedReservation->reservation_id} was marked {$data['status']}.",
                $lockedRequirement->id
            );
        });

        return back()->with('success', 'Physical requirement verification was updated.');
    }

    public function finalize(
        Request $request,
        Reservation $reservation,
        ReservationAvailability $availability,
        PortalNotificationService $notifications,
        RentalInstallmentScheduleService $installmentSchedules,
        RentalSummaryReviewService $rentalSummaryReview
    ): RedirectResponse {
        [$actorType, $actorId, $actorName] = $this->actor($request);

        try {
            DB::transaction(function () use (
                $request,
                $reservation,
                $availability,
                $notifications,
                $installmentSchedules,
                $rentalSummaryReview,
                $actorType,
                $actorId,
                $actorName
            ): void {
                $stallIds = $availability->stallIdsForReservation(
                    (int) $reservation->reservation_id
                );
                $lockedStalls = $availability->lockStalls($stallIds);

                if ($lockedStalls->count() !== count($stallIds)) {
                    throw ValidationException::withMessages([
                        'contract_finalization' => 'One or more assigned stalls no longer exist. Refresh and retry.',
                    ]);
                }

                if ($lockedStalls->contains(fn ($stall): bool => $stall->is_archived)) {
                    throw ValidationException::withMessages([
                        'contract_finalization' => 'An assigned stall has been archived and this contract can no longer be finalized.',
                    ]);
                }

                $lockedReservation = $this->lockEditableReservation($reservation);
                $stallVerifications = ReservationStall::query()
                    ->where('reservation_id', $lockedReservation->reservation_id)
                    ->orderBy('stall_id')
                    ->lockForUpdate()
                    ->get();
                $currentStallIds = $stallVerifications
                    ->pluck('stall_id')
                    ->map(fn ($stallId): int => (int) $stallId)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                if ($currentStallIds !== $stallIds) {
                    throw ValidationException::withMessages([
                        'contract_finalization' => 'The reservation stall assignments changed while finalization was being prepared. Refresh and retry.',
                    ]);
                }

                $rentalSummaryReview->assertApprovedAndCurrentForFinalization($lockedReservation);

                $allStallsVerified = $stallVerifications->isNotEmpty()
                    && $stallVerifications->every(
                        fn (ReservationStall $verification): bool => $verification->isVerified()
                    );

                if (! $allStallsVerified) {
                    throw ValidationException::withMessages([
                        'contract_finalization' => 'Every assigned stall must be verified by its responsible Market Staff member before the rental contract can be finalized.',
                    ]);
                }

                $requirements = $lockedReservation->contractRequirements()->lockForUpdate();
                $requirementCount = (clone $requirements)->count();
                $unverifiedRequirements = (clone $requirements)
                    ->where(function ($query): void {
                        $query->whereNotIn('status', [
                            RentalContractRequirement::STATUS_COMPLETED,
                            RentalContractRequirement::LEGACY_STATUS_COMPLETE,
                        ])
                            ->orWhereNull('verified_at')
                            ->orWhereNull('verified_by_type');
                    })
                    ->exists();

                if (
                    ! $lockedReservation->requirements_submitted_at
                    || $requirementCount === 0
                    || $unverifiedRequirements
                ) {
                    throw ValidationException::withMessages([
                        'contract_finalization' => 'All physical documents and office requirements must be submitted and verified as complete before finalization.',
                    ]);
                }

                $installmentSchedules->ensureForReservation($lockedReservation);

                $lockedReservation->update([
                    'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
                    'contract_finalized_by_type' => $actorType,
                    'contract_finalized_by_id' => $actorId,
                    'contract_finalized_by_name' => $actorName,
                    'contract_finalized_at' => now(),
                ]);

                $request->attributes->set('audit_actor_type', $actorType);
                AuditLogger::record(
                    $request,
                    'rental_contract_finalized',
                    'Rental Contract Finalization',
                    "Rental contract for reservation #{$lockedReservation->reservation_id} was finalized by {$actorName}.",
                    $lockedReservation->reservation_id
                );

                $vendor = $lockedReservation->vendor()->firstOrFail();
                $notifications->sendAfterCommit(
                    $vendor,
                    category: 'rental_contract.finalized',
                    title: 'Rental contract finalized',
                    message: "Your rental contract for reservation {$lockedReservation->code} has been finalized. You can review the status in Rentals and Payments.",
                    relatedRecordType: 'reservation',
                    relatedRecordId: (int) $lockedReservation->reservation_id,
                    destinationRoute: 'vendor.payments.index',
                    displayReference: $lockedReservation->code,
                );
            }, 3);
        } catch (\InvalidArgumentException $exception) {
            return back()->withErrors([
                'contract_finalization' => $exception->getMessage(),
            ]);
        }

        return back()->with('success', 'Rental contract finalized and the vendor has been notified.');
    }

    private function actor(Request $request): array
    {
        $administrator = $request->attributes->get('administrator');

        if ($administrator instanceof Administrator && $administrator->is_active) {
            return [
                'admin',
                (int) $administrator->admin_id,
                trim($administrator->first_name.' '.$administrator->last_name),
            ];
        }

        abort(403);
    }

    private function lockEditableReservation(Reservation $reservation): Reservation
    {
        $lockedReservation = Reservation::query()
            ->whereKey($reservation->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        if (
            $lockedReservation->reservation_status !== 'Confirmed'
            || $lockedReservation->contract_finalization_status === null
            || $lockedReservation->contract_finalization_status === Reservation::CONTRACT_FINALIZED
        ) {
            throw ValidationException::withMessages([
                'contract_finalization' => 'Only confirmed reservations in the contract finalization workflow can be updated.',
            ]);
        }

        return $lockedReservation;
    }

}
