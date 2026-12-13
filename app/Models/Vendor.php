<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Notifications\Notifiable;

class Vendor extends Model
{
    use Notifiable;

    protected $table = 'vendor';

    protected $primaryKey = 'vendor_id';

    protected $guarded = [];

    public const STATUSES = ['Pending', 'Active', 'Inactive'];

    public function getRouteKeyName(): string
    {
        return 'vendor_id';
    }

    // The Market Staff member assigned to this vendor.
    public function staff()
    {
        return $this->belongsTo(MarketStaff::class, 'staff_id', 'staff_id');
    }

    public function reservations()
    {
        return $this->hasMany(Reservation::class, 'vendor_id', 'vendor_id');
    }

    public function reservationRequests()
    {
        return $this->hasMany(ReservationRequest::class, 'vendor_id', 'vendor_id');
    }

    /**
     * The vendor's most recent active reservation.
     * Includes Pending and Confirmed reservations.
     * Excludes Cancelled reservations.
     */
    public function currentReservation()
    {
        return $this->hasOne(Reservation::class, 'vendor_id', 'vendor_id')
            ->whereIn('reservation_status', ['Pending', 'Confirmed'])
            ->orderByDesc('reservation_id');
    }

    public function documents()
    {
        return $this->hasMany(VendorDocument::class, 'vendor_id', 'vendor_id');
    }

    public function approvalRequests()
    {
        return $this->hasMany(
            VendorApprovalRequest::class,
            'vendor_id',
            'vendor_id'
        );
    }

    public function account(): HasOne
    {
        return $this->hasOne(VendorAccount::class, 'vendor_id', 'vendor_id');
    }

    /**
     * Returns the required documents that are missing,
     * incomplete, or not yet verified.
     */
    public function missingRequiredDocuments(): array
    {
        $requiredDocuments = config('vendor_documents.required', []);

        $documents = $this->documents
            ->sortByDesc('document_id')
            ->unique('document_type')
            ->keyBy('document_type');

        $missing = [];

        foreach ($requiredDocuments as $requiredType) {

            $document = $documents->get($requiredType);
            $verified = $document?->verification_status === 'Verified'
                && $document->hasValidStoredFile();

            if (! $verified) {
                $missing[] = $requiredType;
            }
        }

        return $missing;
    }

    /**
     * Checks whether all required documents are verified.
     */
    public function hasVerifiedRequiredDocuments(): bool
    {
        return empty($this->missingRequiredDocuments());
    }

    public function hasSubmittedRequiredDocumentsByDeadline(
        CarbonInterface $deadline
    ): bool {
        $requiredDocuments = config('vendor_documents.required', []);

        if ($requiredDocuments === []) {
            return true;
        }

        if (! $this->created_at) {
            return false;
        }

        $createdDate = $this->created_at->toDateString();
        $deadlineDate = $deadline->toDateString();

        foreach ($requiredDocuments as $documentType) {
            $submittedByDeadline = $this->documents()
                ->where('document_type', $documentType)
                ->whereNotNull('file_path')
                ->where('file_path', '<>', '')
                ->whereDate('submission_date', '>=', $createdDate)
                ->whereDate('submission_date', '<=', $deadlineDate)
                ->exists();

            if (! $submittedByDeadline) {
                return false;
            }
        }

        return true;
    }

    public function hasVerifiedRequiredDocument(): bool
    {
        foreach (config('vendor_documents.required', []) as $documentType) {
            $document = $this->documents()
                ->where('document_type', $documentType)
                ->orderByDesc('document_id')
                ->first();

            if (
                $document
                && $document->verification_status === 'Verified'
                && $document->hasValidStoredFile()
            ) {
                return true;
            }
        }

        return false;
    }

    public function canAccessVendorPortal(): bool
    {
        return $this->status === 'Active'
            || (
                $this->status === 'Pending'
                && $this->hasVerifiedRequiredDocument()
            );
    }

    public function canAccessActivatedVendorAccount(): bool
    {
        return $this->account?->email_verified_at !== null
            && in_array($this->status, ['Active', 'Pending'], true);
    }

    public function getFullNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function getCodeAttribute(): string
    {
        return 'VEN-'.str_pad((string) $this->vendor_id, 5, '0', STR_PAD_LEFT);
    }

    public function getInitialsAttribute(): string
    {
        return strtoupper(
            mb_substr($this->first_name, 0, 1).
            mb_substr($this->last_name, 0, 1)
        );
    }
}
