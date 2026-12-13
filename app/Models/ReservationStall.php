<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class ReservationStall extends Pivot
{
    public const VERIFICATION_PENDING = 'Pending';

    public const VERIFICATION_VERIFIED = 'Verified';

    public const VERIFICATION_REJECTED = 'Rejected';

    public const VERIFICATION_STATUSES = [
        self::VERIFICATION_PENDING,
        self::VERIFICATION_VERIFIED,
        self::VERIFICATION_REJECTED,
    ];

    public const SUBMITTABLE_VERIFICATION_STATUSES = [
        self::VERIFICATION_VERIFIED,
        self::VERIFICATION_REJECTED,
    ];

    protected $table = 'reservation_stall';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'monthly_rental_rate' => 'decimal:2',
        'rental_amount' => 'decimal:2',
        'staff_verified_at' => 'datetime',
    ];

    public function isVerified(): bool
    {
        return $this->staff_verification_status === self::VERIFICATION_VERIFIED
            && $this->responsible_staff_id !== null
            && (int) $this->staff_verified_by_id === (int) $this->responsible_staff_id
            && $this->staff_verified_at !== null
            && filled($this->staff_verified_by_name);
    }

    public function stall()
    {
        return $this->belongsTo(Stall::class, 'stall_id', 'stall_id');
    }

    public function reservation()
    {
        return $this->belongsTo(
            Reservation::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function responsibleStaff()
    {
        return $this->belongsTo(
            MarketStaff::class,
            'responsible_staff_id',
            'staff_id'
        );
    }

    public function verifiedBy()
    {
        return $this->belongsTo(
            MarketStaff::class,
            'staff_verified_by_id',
            'staff_id'
        );
    }
}
