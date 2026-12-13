<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReservationRequest extends Model
{
    protected $table = 'reservation_requests';

    protected $primaryKey = 'request_id';

    protected $fillable = [
        'request_source',
        'staff_id',
        'vendor_id',
        'reservation_date',
        'start_date',
        'end_date',
        'requested_remarks',
        'request_status',
        'reviewer_admin_id',
        'review_remarks',
        'submitted_at',
        'reviewed_at',
        'reservation_id',
    ];

    protected $casts = [
        'reservation_date' => 'date',
        'start_date' => 'date',
        'end_date' => 'date',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public const STATUS_PENDING = 'Pending';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

    public const SOURCE_STAFF = 'staff';

    public const SOURCE_VENDOR = 'vendor';

    public const SOURCES = [
        self::SOURCE_STAFF,
        self::SOURCE_VENDOR,
    ];

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    public function getRouteKeyName(): string
    {
        return 'request_id';
    }

    public function staff()
    {
        return $this->belongsTo(MarketStaff::class, 'staff_id', 'staff_id');
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(
            Administrator::class,
            'reviewer_admin_id',
            'admin_id'
        );
    }

    public function reservation()
    {
        return $this->belongsTo(
            Reservation::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function stalls()
    {
        return $this->belongsToMany(
            Stall::class,
            'reservation_request_stall',
            'request_id',
            'stall_id',
            'request_id',
            'stall_id'
        )->using(ReservationRequestStall::class)
            ->withPivot([
                'responsible_staff_id',
                'start_date',
                'end_date',
                'rental_months',
                'monthly_rental_rate',
                'rental_amount',
            ]);
    }

    public function stallResponsibilities()
    {
        return $this->hasMany(
            ReservationRequestStall::class,
            'request_id',
            'request_id'
        );
    }
}
