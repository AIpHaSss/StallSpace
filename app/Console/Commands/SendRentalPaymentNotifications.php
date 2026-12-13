<?php

namespace App\Console\Commands;

use App\Services\DelinquencyCaseService;
use App\Services\RentalPaymentNotificationService;
use Illuminate\Console\Command;

class SendRentalPaymentNotifications extends Command
{
    protected $signature = 'rental:send-payment-notifications';

    protected $description = 'Send due rental payment notifications and retry pending email deliveries';

    public function handle(
        RentalPaymentNotificationService $notifications,
        DelinquencyCaseService $delinquencyCases
    ): int {
        $stats = $notifications->processScheduledNotifications();
        $delinquencyStats = $delinquencyCases->processExpiredGracePeriods();

        $this->info(sprintf(
            'Evaluated %d installments; processed %d event(s); sent %d in-system notification(s) and %d email(s).',
            $stats['evaluated'],
            $stats['events'],
            $stats['in_system_sent'],
            $stats['emails_sent'],
        ));
        $this->info(sprintf(
            'Delinquency processing evaluated %d installment(s), created %d case(s), and notified %d Admin recipient(s) and %d vendor channel(s).',
            $delinquencyStats['evaluated'],
            $delinquencyStats['cases_created'],
            $delinquencyStats['admin_notifications'],
            $delinquencyStats['vendor_notifications'],
        ));

        $failures = $stats['failures'] + $delinquencyStats['failures'];

        if ($failures > 0) {
            $this->warn(
                "{$failures} delivery or case operation(s) failed; inspect logs for details."
            );
        }

        return $failures > 0
            ? Command::FAILURE
            : Command::SUCCESS;
    }
}
