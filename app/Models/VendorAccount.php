<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VendorAccount extends Model
{
    protected $table = 'vendor_accounts';

    protected $primaryKey = 'vendor_id';

    protected $fillable = [
        'vendor_id',
        'email',
        'password_hash',
        'email_verified_at',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    public function challenges(): HasMany
    {
        return $this->hasMany(
            VendorActivationChallenge::class,
            'vendor_id',
            'vendor_id'
        );
    }

    public function loginChallenges(): HasMany
    {
        return $this->challenges()->where('purpose', 'login');
    }
}
