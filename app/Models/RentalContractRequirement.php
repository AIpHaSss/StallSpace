<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalContractRequirement extends Model
{
    protected $table = 'rental_contract_requirements';

    protected $guarded = [];

    public const STATUS_PENDING = 'Pending';

    public const STATUS_COMPLETED = 'Completed';

    public const LEGACY_STATUS_COMPLETE = 'Complete';

    protected $casts = [
        'verified_at' => 'datetime',
    ];

    public function isCompleted(): bool
    {
        return in_array($this->status, [
            self::STATUS_COMPLETED,
            self::LEGACY_STATUS_COMPLETE,
        ], true)
            && $this->verified_at !== null
            && filled($this->verified_by_type);
    }

    public function displayStatus(): string
    {
        return $this->isCompleted()
            ? self::STATUS_COMPLETED
            : self::STATUS_PENDING;
    }

    public function reservation()
    {
        return $this->belongsTo(
            Reservation::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function vendorDocument()
    {
        return $this->belongsTo(
            VendorDocument::class,
            'vendor_document_id',
            'document_id'
        );
    }
}
