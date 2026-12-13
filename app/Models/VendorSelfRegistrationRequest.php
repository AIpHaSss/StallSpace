<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorSelfRegistrationRequest extends Model
{
    protected $table = 'vendor_self_registration_requests';

    protected $primaryKey = 'request_id';

    protected $fillable = [
        'submitted_data',
        'password_hash',
        'pending_email',
        'pending_contact_number',
        'status',
        'vendor_id',
        'reviewer_admin_id',
        'review_remarks',
        'submitted_at',
        'reviewed_at',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected function casts(): array
    {
        return [
            'submitted_data' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Administrator::class, 'reviewer_admin_id', 'admin_id');
    }
}
