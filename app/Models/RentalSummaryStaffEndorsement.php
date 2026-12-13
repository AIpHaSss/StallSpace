<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalSummaryStaffEndorsement extends Model
{
    protected $table = 'rental_summary_staff_endorsements';

    protected $primaryKey = 'endorsement_id';

    protected $guarded = [];

    protected $casts = [
        'scope_snapshot' => 'array',
        'submitted_at' => 'datetime',
    ];

    public function cycle()
    {
        return $this->belongsTo(
            RentalSummaryReviewCycle::class,
            'cycle_id',
            'cycle_id'
        );
    }

    public function stallScopes()
    {
        return $this->hasMany(
            RentalSummaryEndorsementStall::class,
            'endorsement_id',
            'endorsement_id'
        )->orderBy('stall_id');
    }
}
