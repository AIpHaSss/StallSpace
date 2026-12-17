<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DelinquencyCase extends Model
{
    public const STATUSES = [
        'Open',
        'Under Investigation',
        'Awaiting Vendor Appearance',
        'Resolved',
    ];

    protected $table = 'delinquency_cases';

    protected $primaryKey = 'case_id';

    protected $guarded = [];

    protected $casts = [
        'original_due_date' => 'date',
        'grace_period_expires_on' => 'date',
        'outstanding_balance_at_creation' => 'decimal:2',
        'current_outstanding_balance' => 'decimal:2',
        'admin_notified_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function vendor()
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    public function reservation()
    {
        return $this->belongsTo(Reservation::class, 'reservation_id', 'reservation_id');
    }

    public function installment()
    {
        return $this->belongsTo(
            InstallmentScheduleItem::class,
            'installment_id',
            'installment_id'
        );
    }

    public function assignedAdministrator()
    {
        return $this->belongsTo(Administrator::class, 'assigned_admin_id', 'admin_id');
    }

    public function operationalStaff()
    {
        return $this->belongsTo(MarketStaff::class, 'operational_staff_id', 'staff_id');
    }

    public function getCodeAttribute(): string
    {
        return 'DLQ-'.str_pad((string) $this->case_id, 6, '0', STR_PAD_LEFT);
    }

    public function getDaysOverdueAttribute(): int
    {
        return $this->original_due_date
            ? max(0, (int) $this->original_due_date->diffInDays(today()))
            : 0;
    }

    public function getGracePeriodStartsOnAttribute()
    {
        return $this->original_due_date?->copy()->addDay();
    }
}
