<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalAdminEmailDelivery extends Model
{
    protected $table = 'rental_admin_email_deliveries';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'email_last_attempt_at' => 'datetime',
        'email_lease_expires_at' => 'datetime',
        'email_smtp_started_at' => 'datetime',
        'email_sent_at' => 'datetime',
    ];

    public function payment()
    {
        return $this->belongsTo(
            Payment::class,
            'payment_id',
            'payment_id'
        );
    }
}
