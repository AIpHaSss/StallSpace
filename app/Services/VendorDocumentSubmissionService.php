<?php

namespace App\Services;

use App\Models\RentalContractRequirement;
use App\Models\Reservation;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class VendorDocumentSubmissionService
{
    public function store(
        Vendor $vendor,
        array $data,
        UploadedFile $file,
        bool $requireActivatedAccount = false
    ): VendorDocument {
        $vendorId = (int) $vendor->vendor_id;
        $disk = Storage::disk('local');
        $filePath = $file->store('vendor-documents/'.$vendorId, 'local');

        if (! is_string($filePath) || $filePath === '') {
            throw new RuntimeException('The vendor document could not be stored.');
        }

        try {
            return DB::transaction(function () use (
                $vendorId,
                $data,
                $file,
                $filePath,
                $requireActivatedAccount
            ): VendorDocument {
                $lockedVendor = Vendor::query()
                    ->lockForUpdate()
                    ->findOrFail($vendorId);

                if (
                    $requireActivatedAccount
                    && ! $lockedVendor->canAccessActivatedVendorAccount()
                ) {
                    abort(403);
                }

                $latestDocument = $lockedVendor->documents()
                    ->where('document_type', $data['document_type'])
                    ->orderByDesc('document_id')
                    ->lockForUpdate()
                    ->first();

                if (
                    $latestDocument
                    && $latestDocument->verification_status !== 'Rejected'
                ) {
                    throw ValidationException::withMessages([
                        'document_type' => 'This document cannot be resubmitted unless its latest submission has been rejected.',
                    ]);
                }

                if ($requireActivatedAccount) {
                    $quantityRequired = 1;
                    $quantitySubmitted = 1;
                } else {
                    $quantityRequired = array_key_exists('quantity_required', $data)
                        ? (int) $data['quantity_required']
                        : max(1, (int) ($latestDocument?->quantity_required ?? 1));
                    $quantitySubmitted = (int) $data['quantity_submitted'];
                }

                $document = $lockedVendor->documents()->create([
                    'document_type' => $data['document_type'],
                    'quantity_required' => $quantityRequired,
                    'quantity_submitted' => $quantitySubmitted,
                    'document_status' => $quantitySubmitted >= $quantityRequired
                        ? 'Complete'
                        : 'Incomplete',
                    'submission_date' => $data['submission_date'] ?? now()->toDateString(),
                    'file_path' => $filePath,
                    'original_filename' => $file->getClientOriginalName(),
                    'verification_status' => 'Pending',
                    'verification_remarks' => null,
                    'verified_at' => null,
                ]);

                $eligibleReservationIds = Reservation::query()
                    ->where('vendor_id', $vendorId)
                    ->where('reservation_status', 'Confirmed')
                    ->whereNull('contract_finalized_at')
                    ->where(function ($query): void {
                        $query->whereNull('contract_finalization_status')
                            ->orWhere(
                                'contract_finalization_status',
                                '!=',
                                Reservation::CONTRACT_FINALIZED
                            );
                    })
                    ->lockForUpdate()
                    ->pluck('reservation_id');

                if ($eligibleReservationIds->isNotEmpty()) {
                    RentalContractRequirement::query()
                        ->whereIn('reservation_id', $eligibleReservationIds)
                        ->where('requirement_type', $document->document_type)
                        ->where(function ($query) use ($vendorId, $document): void {
                            $query->whereNull('vendor_document_id')
                                ->orWhereHas('vendorDocument', function ($documentQuery) use (
                                    $vendorId,
                                    $document
                                ): void {
                                    $documentQuery
                                        ->where('vendor_id', $vendorId)
                                        ->where('document_type', $document->document_type);
                                });
                        })
                        ->update(['vendor_document_id' => $document->document_id]);
                }

                return $document;
            });
        } catch (Throwable $exception) {
            if (! $disk->delete($filePath)) {
                Log::error('A stored vendor document could not be removed after its database transaction failed.', [
                    'vendor_id' => $vendorId,
                ]);
            }

            throw $exception;
        }
    }
}
