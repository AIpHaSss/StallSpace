<?php

namespace App\Services;

use App\Models\RentalContractRequirement;
use App\Models\Reservation;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;

class RentalContractRequirementService
{
    public function initializeForReservation(Reservation $reservation, Vendor $vendor): void
    {
        DB::transaction(function () use ($reservation, $vendor): void {
            $lockedReservation = Reservation::query()
                ->whereKey($reservation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedReservation->contract_finalization_status === null) {
                $lockedReservation->forceFill([
                    'contract_finalization_status' => Reservation::CONTRACT_AWAITING_FINALIZATION,
                ])->save();
                $reservation->setAttribute(
                    'contract_finalization_status',
                    Reservation::CONTRACT_AWAITING_FINALIZATION
                );
            }

            $requiredTypes = array_values(array_unique(array_merge(
                config('vendor_documents.required', []),
                ['Signed Rental Contract']
            )));
            $documentsByType = $vendor->documents
                ->sortByDesc('document_id')
                ->unique('document_type')
                ->keyBy('document_type');

            foreach ($requiredTypes as $requirementType) {
                $document = $requirementType === 'Signed Rental Contract'
                    ? null
                    : $documentsByType->get($requirementType);

                $lockedReservation->contractRequirements()->firstOrCreate(
                    ['requirement_type' => $requirementType],
                    [
                        'vendor_document_id' => $document?->document_id,
                        'status' => RentalContractRequirement::STATUS_PENDING,
                    ]
                );
            }
        });
    }
}
