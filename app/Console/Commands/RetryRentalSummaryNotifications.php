<?php

namespace App\Console\Commands;

use App\Services\RentalSummaryReviewService;
use Illuminate\Console\Command;

class RetryRentalSummaryNotifications extends Command
{
    protected $signature = 'rental-summary:retry-notifications';

    protected $description = 'Retry unrecovered Vendor notifications for finalized Rental Summary decisions';

    public function handle(RentalSummaryReviewService $reviewService): int
    {
        $stats = $reviewService->recoverPendingVendorNotifications();

        $this->info(sprintf(
            'Processed %d Rental Summary decision notification(s); delivered or confirmed %d; recorded %d failure(s).',
            $stats['attempted'],
            $stats['sent'],
            $stats['failed'],
        ));

        return $stats['failed'] > 0
            ? Command::FAILURE
            : Command::SUCCESS;
    }
}
