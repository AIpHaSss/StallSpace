<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdditionalRentalChargePayment extends Model
{
    protected $table = 'additional_rental_charge_payments';

    protected $primaryKey = 'additional_charge_payment_id';

    protected $fillable = [
        'additional_charge_id',
        'admin_id',
        'amount',
        'payment_date',
        'reference',
        'remarks',
        'submission_token',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'date',
    ];

    public function charge()
    {
        return $this->belongsTo(
            AdditionalRentalCharge::class,
            'additional_charge_id',
            'additional_charge_id'
        );
    }

    public function admin()
    {
        return $this->belongsTo(
            Administrator::class,
            'admin_id',
            'admin_id'
        );
    }
}
