<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    protected $table = 'reservation';

    protected $primaryKey = 'reservation_id';

    public $timestamps = false;

    protected $guarded = [];

    public const STATUSES = [
        'Pending',
        'Confirmed',
        'Cancelled',
        'Completed',
    ];

    public const CONTRACT_AWAITING_FINALIZATION = 'Awaiting Office Finalization';

    public const CONTRACT_REQUIREMENTS_SUBMITTED = 'Requirements Submitted';

    public const CONTRACT_UNDER_VERIFICATION = 'Under Verification';

    public const CONTRACT_REQUIREMENTS_INCOMPLETE = 'Rejected / Incomplete Requirements';

    public const CONTRACT_FINALIZED = 'Finalized';

    public const MINIMUM_CONTRACT_MONTHS = 12;

    protected $casts = [
        'reservation_date' => 'date',
        'start_date' => 'date',
        'end_date' => 'date',
        'total_amount' => 'decimal:2',
        'requirements_submitted_at' => 'datetime',
        'contract_finalized_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Refresh every stall connected to this reservation.
        static::saved(function (Reservation $reservation) {
            $reservation->stalls()->get()->each(function ($stall) {
                $stall->refreshStatus();
            });
        });

        static::deleted(function (Reservation $reservation) {
            $reservation->stalls()->get()->each(function ($stall) {
                $stall->refreshStatus();
            });
        });
    }

    public function getRouteKeyName(): string
    {
        return 'reservation_id';
    }

    public function vendor()
    {
        return $this->belongsTo(
            Vendor::class,
            'vendor_id',
            'vendor_id'
        );
    }

    // One reservation can have multiple stalls.
    public function stalls()
    {
        return $this->belongsToMany(
            Stall::class,
            'reservation_stall',
            'reservation_id',
            'stall_id',
            'reservation_id',
            'stall_id'
        )->withPivot([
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
            ReservationStall::class,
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

    public function admin()
    {
        return $this->belongsTo(
            Administrator::class,
            'admin_id',
            'admin_id'
        );
    }

    public function payments()
    {
        return $this->hasMany(
            Payment::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function contractRequirements()
    {
        return $this->hasMany(
            RentalContractRequirement::class,
            'reservation_id',
            'reservation_id'
        )->orderBy('id');
    }

    // One reservation has one installment schedule.
    public function installmentSchedule()
    {
        return $this->hasOne(
            InstallmentSchedule::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function delinquencyCases()
    {
        return $this->hasMany(
            DelinquencyCase::class,
            'reservation_id',
            'reservation_id'
        );
    }

    // One reservation can have multiple additional rental charges.
    public function additionalRentalCharges()
    {
        return $this->hasMany(
            AdditionalRentalCharge::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function rentalSummaryReviewCycles()
    {
        return $this->hasMany(
            RentalSummaryReviewCycle::class,
            'reservation_id',
            'reservation_id'
        )->orderBy('cycle_number');
    }

    // Count every partial rental month as a full month.
    public function getRentalMonthsAttribute(): int
    {
        if (! $this->start_date || ! $this->end_date) {
            return 0;
        }

        $start = $this->start_date->copy()->startOfDay();
        $end = $this->end_date->copy()->startOfDay();

        if ($end->lt($start)) {
            return 0;
        }

        $months = (($end->year - $start->year) * 12)
            + ($end->month - $start->month);

        if ($end->day > $start->day) {
            $months++;
        }

        return max(1, $months);
    }

    public static function meetsMinimumContractDuration(
        string $startDate,
        string $endDate
    ): bool {
        $timezone = config('app.timezone');
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $startDate, $timezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $endDate, $timezone);

        return $end->greaterThanOrEqualTo(
            $start->addMonthsNoOverflow(self::MINIMUM_CONTRACT_MONTHS)
        );
    }

    public function getCodeAttribute(): string
    {
        return 'RES-'.(1000 + $this->reservation_id);
    }

    public function getPaidTotalAttribute(): float
    {
        return (float) $this->payments()
            ->whereIn('payment_status', ['Paid', 'Recorded'])
            ->sum('amount');
    }

    public function getBalanceAttribute(): float
    {
        return max(
            0,
            (float) $this->total_amount - $this->paid_total
        );
    }

    /** Up-to-Date | Partial | Unpaid */
    public function getPaymentStatusLabelAttribute(): string
    {
        $total = (float) $this->total_amount;
        $paid = $this->paid_total;

        if ($total <= 0 || $paid >= $total) {
            return 'Up-to-Date';
        }

        return $paid > 0 ? 'Partial' : 'Unpaid';
    }
}
