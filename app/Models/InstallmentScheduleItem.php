<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstallmentScheduleItem extends Model
{
    protected $table = 'installment_schedule_items';

    protected $primaryKey = 'installment_id';

    public $timestamps = true;

    protected $guarded = [];

    protected $casts = [
        'due_date' => 'date',
        'amount_due' => 'decimal:2',
        'amount_paid' => 'decimal:2',
    ];

    public function schedule()
    {
        return $this->belongsTo(
            InstallmentSchedule::class,
            'schedule_id',
            'schedule_id'
        );
    }

    public function delinquencyCase()
    {
        return $this->hasOne(
            DelinquencyCase::class,
            'installment_id',
            'installment_id'
        );
    }

    public function getOutstandingBalanceAttribute(): float
    {
        return max(
            0,
            round((float) $this->amount_due - (float) $this->amount_paid, 2)
        );
    }

    public function refreshStatus(): void
    {
        if ($this->outstanding_balance <= 0) {
            $status = 'Paid';
        } elseif ($this->due_date && $this->due_date->lt(today())) {
            $status = 'Overdue';
        } elseif ((float) $this->amount_paid > 0) {
            $status = 'Partially Paid';
        } elseif ($this->due_date && $this->due_date->isToday()) {
            $status = 'Due';
        } else {
            $status = 'Upcoming';
        }

        if ($this->installment_status !== $status) {
            $this->installment_status = $status;
            $this->save();
        }
    }
}
