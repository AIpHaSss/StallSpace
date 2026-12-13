<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketStaffActivationToken extends Model
{
    protected $table = 'market_staff_activation_tokens';

    protected $primaryKey = 'activation_id';

    protected $fillable = [
        'staff_id',
        'token_hash',
        'expires_at',
        'sent_at',
        'consumed_at',
        'delivery_status',
        'delivery_attempts',
        'last_attempted_at',
        'last_delivery_error',
        'delivery_lease_owner',
        'delivery_lease_token_hash',
        'delivery_lease_recipient',
        'delivery_lease_expires_at',
    ];

    protected $hidden = [
        'token_hash',
        'delivery_lease_owner',
        'delivery_lease_token_hash',
        'delivery_lease_recipient',
        'delivery_lease_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'sent_at' => 'datetime',
            'consumed_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'delivery_lease_expires_at' => 'datetime',
            'delivery_attempts' => 'integer',
        ];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(MarketStaff::class, 'staff_id', 'staff_id');
    }
}
