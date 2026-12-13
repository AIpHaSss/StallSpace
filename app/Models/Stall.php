<?php

namespace App\Models;

use App\Services\ReservationAvailability;
use Illuminate\Database\Eloquent\Model;

class Stall extends Model
{
    protected $table = 'stall';

    protected $primaryKey = 'stall_id';

    public $timestamps = false;

    protected $guarded = [];

    public const STATUSES = [
        'Available',
        'Reserved',
        'Occupied',
        'Under Maintenance',
    ];

    protected $casts = [
        'is_archived' => 'boolean',
    ];

    public function getBlockNumberAttribute(): ?int
    {
        if (! preg_match('/^GF-BLOCK-(\d+)-STALL-\d+$/', (string) $this->map_id, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    public function getSectionAttribute(): ?string
    {
        if (filled($this->stall_location)) {
            return $this->stall_location;
        }

        return str_starts_with((string) $this->map_id, 'GF-')
            ? 'Ground Floor'
            : null;
    }

    public function getRouteKeyName(): string
    {
        return 'stall_id';
    }

    public function staff()
    {
        return $this->belongsTo(
            MarketStaff::class,
            'staff_id',
            'staff_id'
        );
    }

    // One stall can belong to multiple reservations.
    public function reservations()
    {
        return $this->belongsToMany(
            Reservation::class,
            'reservation_stall',
            'stall_id',
            'reservation_id',
            'stall_id',
            'reservation_id'
        )->withPivot([
            'start_date',
            'end_date',
            'rental_months',
            'rental_amount',
        ]);
    }

    public function reservationResponsibilities()
    {
        return $this->hasMany(
            ReservationStall::class,
            'stall_id',
            'stall_id'
        );
    }

    /**
     * Synchronize stall status with its reservations.
     */
    public function refreshStatus(bool $force = false): void
    {
        if ($this->is_archived || $this->stall_status === 'Under Maintenance') {
            return;
        }

        $today = now()->toDateString();

        $hasActiveReservation = $this->reservations()
            ->where('reservation_status', 'Confirmed')
            ->wherePivot('start_date', '<=', $today)
            ->where(function ($query) use ($today) {
                $query->whereNull('reservation_stall.end_date')
                    ->orWhereDate('reservation_stall.end_date', '>=', $today);
            })
            ->exists();

        if (
            $hasActiveReservation &&
            $this->stall_status === 'Reserved' &&
            ! $force
        ) {
            return;
        }

        if ($hasActiveReservation) {
            $status = 'Occupied';
        } else {
            $hasReservation = $this->reservations()
                ->whereIn('reservation_status', ['Pending', 'Confirmed'])
                ->where(function ($query) use ($today) {
                    $query->whereNull('reservation_stall.end_date')
                        ->orWhereDate('reservation_stall.end_date', '>=', $today);
                })
                ->exists();

            $hasPendingRequest = app(ReservationAvailability::class)
                ->hasCurrentOrUpcomingPendingRequest($this->stall_id, $today);

            $status = $hasReservation || $hasPendingRequest
                ? 'Reserved'
                : 'Available';
        }

        if ($this->stall_status !== $status) {
            $this->stall_status = $status;
            $this->saveQuietly();
        }
    }
}
