<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalSummaryReviewCycle extends Model
{
    public const STATUS_AWAITING_STAFF_ENDORSEMENTS = 'Awaiting Staff Endorsements';

    public const STATUS_PENDING_ADMIN_REVIEW = 'Pending Admin Review';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_RETURNED_FOR_CORRECTION = 'Returned for Correction';

    protected $table = 'rental_summary_review_cycles';

    protected $primaryKey = 'cycle_id';

    protected $guarded = [];

    protected $casts = [
        'decided_at' => 'datetime',
        'vendor_notification_attempted_at' => 'datetime',
        'vendor_notification_sent_at' => 'datetime',
    ];

    public function reservation()
    {
        return $this->belongsTo(
            Reservation::class,
            'reservation_id',
            'reservation_id'
        );
    }

    public function endorsements()
    {
        return $this->hasMany(
            RentalSummaryStaffEndorsement::class,
            'cycle_id',
            'cycle_id'
        )->orderBy('version');
    }
}
