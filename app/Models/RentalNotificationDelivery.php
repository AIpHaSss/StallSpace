<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RentalNotificationDelivery extends Model
{
    protected $table = 'rental_notification_deliveries';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'in_system_sent_at' => 'datetime',
        'email_last_attempt_at' => 'datetime',
        'email_lease_expires_at' => 'datetime',
        'email_smtp_started_at' => 'datetime',
        'email_sent_at' => 'datetime',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'payment_id');
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(
            InstallmentScheduleItem::class,
            'installment_id',
            'installment_id'
        );
    }
}
