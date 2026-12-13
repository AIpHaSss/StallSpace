<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdditionalRentalCharge extends Model
{
    protected $table = 'additional_rental_charges';

    protected $primaryKey = 'additional_charge_id';

    protected $fillable = [
        'reservation_id',
        'stall_id',
        'start_date',
        'end_date',
        'rental_months',
        'rental_amount',
        'amount_paid',
        'payment_status',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'rental_months' => 'integer',
        'rental_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
    ];

    public function reservation()
    {
        return $this->belongsTo(
            Reservation::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function stall()
    {
        return $this->belongsTo(
            Stall::class,
            'stall_id',
            'stall_id'
        );
    }

    public function payments()
    {
        return $this->hasMany(
            AdditionalRentalChargePayment::class,
            'additional_charge_id',
            'additional_charge_id'
        )->orderBy('payment_date')->orderBy('additional_charge_payment_id');
    }

    public function getBalanceAttribute(): float
    {
        return round(max(
            0,
            (float) $this->rental_amount - (float) $this->amount_paid
        ), 2);
    }
}
