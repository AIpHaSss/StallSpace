<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalSummaryEndorsementStall extends Model
{
    protected $table = 'rental_summary_endorsement_stalls';

    protected $guarded = [];

    public function endorsement()
    {
        return $this->belongsTo(
            RentalSummaryStaffEndorsement::class,
            'endorsement_id',
            'endorsement_id'
        );
    }
}
