<?php

namespace App\Support;

use App\Models\MarketStaff;
use App\Notifications\MarketStaffNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

class MarketStaffAssignmentNotifier
{
    /**
     * @param  list<array{staff_id: int, notification: MarketStaffNotification}>  $deliveries
     */
    public function afterCommit(array $deliveries): void
    {
        try {
            DB::afterCommit(function () use ($deliveries): void {
                $notifiedStaff = [];

                foreach ($deliveries as $delivery) {
                    $staffId = $delivery['staff_id'];

                    if (isset($notifiedStaff[$staffId])) {
                        continue;
                    }

                    $notifiedStaff[$staffId] = true;

                    try {
                        MarketStaff::query()
                            ->findOrFail($staffId)
                            ->notify($delivery['notification']);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
