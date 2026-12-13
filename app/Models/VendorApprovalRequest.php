<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VendorApprovalRequest extends Model
{
    protected $table = 'vendor_approval_requests';

    protected $primaryKey = 'request_id';

    protected $fillable = [
        'request_type',
        'staff_id',
        'vendor_id',
        'submitted_data',
        'status',
        'reviewer_admin_id',
        'review_remarks',
        'submitted_at',
        'reviewed_at',
    ];

    protected $casts = [
        'submitted_data' => 'array',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function staff()
    {
        return $this->belongsTo(MarketStaff::class, 'staff_id', 'staff_id');
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(Administrator::class, 'reviewer_admin_id', 'admin_id');
    }
}
