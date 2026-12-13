<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $table = 'payment';

    protected $primaryKey = 'payment_id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'payment_date' => 'date',
        'amount' => 'decimal:2',
    ];

    public function reservation()
    {
        return $this->belongsTo(
            Reservation::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function staff()
    {
        return $this->belongsTo(
            MarketStaff::class,
            'staff_id',
            'staff_id'
        );
    }

    public function processedByStaff()
    {
        return $this->belongsTo(
            MarketStaff::class,
            'processed_by_staff_id',
            'staff_id'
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

    public function getProcessorNameAttribute(): ?string
    {
        if ($this->admin) {
            $name = trim($this->admin->first_name.' '.$this->admin->last_name);

            return $name !== '' ? $name : null;
        }

        return $this->processedByStaff?->full_name;
    }
}
