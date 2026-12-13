<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Vendor;

class DeactivateExpiredVendors extends Command
{
    protected $signature = 'vendors:deactivate-expired';

    protected $description = 'Deactivate pending vendors who did not submit all required document types within 14 days';

    public function handle()
    {
        $cutoff = now()->subDays(14);

        $deactivatedCount = 0;

        Vendor::where('status', 'Pending')
            ->where('created_at', '<=', $cutoff)
            ->chunkById(100, function ($vendors) use (&$deactivatedCount) {

                foreach ($vendors as $vendor) {
                    $submissionDeadline = $vendor->created_at->copy()->addDays(14);

                    if (! $vendor->hasSubmittedRequiredDocumentsByDeadline($submissionDeadline)) {

                        $vendor->update([
                            'status' => 'Inactive'
                        ]);

                        $deactivatedCount++;
                    }
                }

            }, 'vendor_id', 'vendor_id');

        $this->info("Deactivated {$deactivatedCount} expired vendor(s).");

        return Command::SUCCESS;
    }
}
