<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Notifications\Notifiable;

class MarketStaff extends Model
{
    use Notifiable;

    protected $table = 'market_staff';

    protected $primaryKey = 'staff_id';

    const UPDATED_AT = null;

    protected $guarded = [
        'username',
        'password_hash',
        'must_change_password',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected $casts = [
        'must_change_password' => 'boolean',
        'activation_required' => 'boolean',
        'activated_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function getRouteKeyName(): string
    {
        return 'staff_id';
    }

    public function getFullNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function hasLoginCredentials(): bool
    {
        return filled($this->username);
    }

    public function scopeEligibleForResponsibilities(Builder $query): Builder
    {
        return $query
            ->where('status', 'Active')
            ->where('activation_required', false);
    }

    public function isEligibleForResponsibilities(): bool
    {
        return $this->status === 'Active'
            && $this->activation_required === false;
    }

    public function activationToken(): HasOne
    {
        return $this->hasOne(
            MarketStaffActivationToken::class,
            'staff_id',
            'staff_id'
        );
    }

    public function stalls()
    {
        return $this->hasMany(Stall::class, 'staff_id', 'staff_id');
    }

    public function reservations()
    {
        return $this->hasMany(Reservation::class, 'staff_id', 'staff_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'staff_id', 'staff_id');
    }

    public function processedPayments()
    {
        return $this->hasMany(
            Payment::class,
            'processed_by_staff_id',
            'staff_id'
        );
    }

    public function vendors()
    {
        return $this->hasMany(Vendor::class, 'staff_id', 'staff_id');
    }

    public function vendorApprovalRequests()
    {
        return $this->hasMany(
            VendorApprovalRequest::class,
            'staff_id',
            'staff_id'
        );
    }
}
