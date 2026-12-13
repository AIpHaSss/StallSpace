<?php

namespace App\Console\Commands;

use App\Services\RentalNotificationOutboxProcessor;
use Illuminate\Console\Command;

class ProcessRentalNotificationOutbox extends Command
{
    protected $signature = 'rental:process-notification-outbox {--limit=20}';

    protected $description = 'Process pending and safely retryable rental notification emails';

    public function handle(RentalNotificationOutboxProcessor $processor): int
    {
        $limit = filter_var(
            $this->option('limit'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 2, 'max_range' => 100]]
        );

        if ($limit === false) {
            $this->error('The limit must be an integer between 2 and 100.');

            return Command::FAILURE;
        }

        $stats = $processor->processBatch($limit);

        $this->info(sprintf(
            'Processed %d notification attempt(s): %d sent, %d failure(s), %d unconfirmed, %d recovered lease(s).',
            $stats['processed'],
            $stats['sent'],
            $stats['failed'],
            $stats['unconfirmed'],
            $stats['recovered'],
        ));

        return $stats['failed'] > 0
            ? Command::FAILURE
            : Command::SUCCESS;
    }
}
