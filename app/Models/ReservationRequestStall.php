<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class ReservationRequestStall extends Pivot
{
    protected $table = 'reservation_request_stall';

    public $timestamps = false;

    protected $fillable = [
        'request_id',
        'stall_id',
        'responsible_staff_id',
        'start_date',
        'end_date',
        'rental_months',
        'monthly_rental_rate',
        'rental_amount',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'rental_months' => 'integer',
        'monthly_rental_rate' => 'decimal:2',
        'rental_amount' => 'decimal:2',
    ];

    public function request()
    {
        return $this->belongsTo(
            ReservationRequest::class,
            'request_id',
            'request_id'
        );
    }

    public function stall()
    {
        return $this->belongsTo(Stall::class, 'stall_id', 'stall_id');
    }

    public function responsibleStaff()
    {
        return $this->belongsTo(
            MarketStaff::class,
            'responsible_staff_id',
            'staff_id'
        );
    }
}
