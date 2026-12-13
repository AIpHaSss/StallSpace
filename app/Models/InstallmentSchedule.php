<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstallmentSchedule extends Model
{
    protected $table = 'installment_schedule';
    protected $primaryKey = 'schedule_id';
    public $timestamps = true;
    protected $guarded = [];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'monthly_amount' => 'decimal:2',
        'first_due_date' => 'date',
    ];

    public function reservation()
    {
        return $this->belongsTo(
            Reservation::class,
            'reservation_id',
            'reservation_id'
        );
    }

    // One installment schedule contains multiple monthly records.
    public function items()
    {
        return $this->hasMany(
            InstallmentScheduleItem::class,
            'schedule_id',
            'schedule_id'
        )->orderBy('installment_number');
    }

    // Keep the agreed monthly rental amount snapshot available to callers.
    public function getMonthlyInstallmentAttribute(): float
    {
        if ($this->number_of_months <= 0) {
            return 0;
        }

        return round((float) $this->monthly_amount, 2);
    }

    // Generate all monthly installment records.
    public function generateInstallments(): void
    {
        $totalAmount = (float) $this->total_amount;
        $months = (int) $this->number_of_months;

        if ($months <= 0 || $totalAmount <= 0) {
            throw new \InvalidArgumentException(
                'Invalid installment amount or number of months.'
            );
        }

        // Prevent duplicate installment generation.
        if ($this->items()->exists()) {
            throw new \InvalidArgumentException(
                'Installment records have already been generated.'
            );
        }

        $monthlyAmount = round((float) $this->monthly_amount, 2);

        if ($monthlyAmount <= 0) {
            throw new \InvalidArgumentException(
                'The saved monthly rental rate must be greater than zero.'
            );
        }

        $totalScheduled = 0;

        for ($i = 1; $i <= $months; $i++) {

            // Adjust the final installment for rounding differences.
            if ($i === $months) {
                $amountDue = round($totalAmount - $totalScheduled, 2);
            } else {
                $amountDue = $monthlyAmount;
                $totalScheduled += $amountDue;
            }

            // First installment is due one month after rental starts.
            $dueDate = $this->first_due_date
                ->copy()
                ->addMonthsNoOverflow($i);

            $item = $this->items()->create([
                'installment_number' => $i,
                'due_date' => $dueDate,
                'amount_due' => $amountDue,
                'amount_paid' => 0,
                'installment_status' => 'Upcoming',
            ]);
            $item->refreshStatus();
        }
    }

    // Distribute payments across the earliest outstanding installments.
    public function applyPayment(float $paymentAmount): array
    {
        $remainingPayment = round($paymentAmount, 2);

        if ($remainingPayment <= 0) {
            throw new \InvalidArgumentException(
                'Payment amount must be greater than zero.'
            );
        }

        $items = $this->items()
            ->orderBy('installment_number')
            ->lockForUpdate()
            ->get();
        $allocations = [];

        foreach ($items as $item) {

            if ($remainingPayment <= 0) {
                break;
            }

            $remainingDue = round(
                (float) $item->amount_due - (float) $item->amount_paid,
                2
            );

            if ($remainingDue <= 0) {
                continue;
            }

            $amountToApply = min(
                $remainingPayment,
                $remainingDue
            );

            $item->amount_paid = round(
                (float) $item->amount_paid + $amountToApply,
                2
            );

            $item->save();

            $item->refreshStatus();
            $allocations[] = [
                'installment_id' => (int) $item->installment_id,
                'installment_number' => (int) $item->installment_number,
                'due_date' => $item->due_date?->toDateString() ?? 'Not recorded',
                'amount_due' => (float) $item->amount_due,
                'amount_applied' => $amountToApply,
                'outstanding_balance' => $item->outstanding_balance,
                'status' => $item->installment_status,
            ];

            $remainingPayment = round(
                $remainingPayment - $amountToApply,
                2
            );
        }

        if ($remainingPayment > 0) {
            throw new \InvalidArgumentException(
                'Payment exceeds the outstanding installment amounts.'
            );
        }

        // Update the overall installment schedule status.
        $hasUnpaidInstallments = $this->items()
            ->where('installment_status', '!=', 'Paid')
            ->exists();

        $this->schedule_status = $hasUnpaidInstallments
            ? 'Active'
            : 'Completed';

        $this->save();

        return $allocations;
    }
}
