<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorActivationChallenge extends Model
{
    protected $table = 'vendor_activation_challenges';

    protected $primaryKey = 'challenge_id';

    protected $fillable = [
        'vendor_id',
        'purpose',
        'code_hash',
        'expires_at',
        'consumed_at',
    ];

    protected $hidden = [
        'code_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(VendorAccount::class, 'vendor_id', 'vendor_id');
    }
}
