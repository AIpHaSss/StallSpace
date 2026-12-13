<?php

namespace Tests\Feature;

use App\Console\Commands\SendRentalPaymentNotifications;
use App\Services\DelinquencyCaseService;
use App\Services\RentalPaymentNotificationService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SendRentalPaymentNotificationsCommandTest extends TestCase
{
    public function test_command_returns_success_and_preserves_output_when_all_processing_completes(): void
    {
        $callOrder = [];
        $notifications = Mockery::mock(RentalPaymentNotificationService::class);
        $notifications->shouldReceive('processScheduledNotifications')
            ->once()
            ->andReturnUsing(function () use (&$callOrder): array {
                $callOrder[] = 'notifications';

                return [
                    'evaluated' => 3,
                    'events' => 2,
                    'in_system_sent' => 2,
                    'emails_sent' => 1,
                    'failures' => 0,
                ];
            });
        $delinquencyCases = Mockery::mock(DelinquencyCaseService::class);
        $delinquencyCases->shouldReceive('processExpiredGracePeriods')
            ->once()
            ->andReturnUsing(function () use (&$callOrder): array {
                $callOrder[] = 'delinquency';

                return [
                    'evaluated' => 1,
                    'cases_created' => 0,
                    'admin_notifications' => 0,
                    'vendor_notifications' => 0,
                    'failures' => 0,
                ];
            });

        $this->instance(RentalPaymentNotificationService::class, $notifications);
        $this->instance(DelinquencyCaseService::class, $delinquencyCases);

        $this->artisan('rental:send-payment-notifications')
            ->expectsOutputToContain(
                'Evaluated 3 installments; processed 2 event(s); sent 2 in-system notification(s) and 1 email(s).'
            )
            ->expectsOutputToContain(
                'Delinquency processing evaluated 1 installment(s), created 0 case(s), and notified 0 Admin recipient(s) and 0 vendor channel(s).'
            )
            ->assertExitCode(Command::SUCCESS);

        $this->assertSame(['notifications', 'delinquency'], $callOrder);
    }

    public function test_reported_notification_failures_return_failure_after_delinquency_still_runs(): void
    {
        $callOrder = [];
        $notifications = Mockery::mock(RentalPaymentNotificationService::class);
        $notifications->shouldReceive('processScheduledNotifications')
            ->once()
            ->andReturnUsing(function () use (&$callOrder): array {
                $callOrder[] = 'notifications';

                return [
                    'evaluated' => 2,
                    'events' => 1,
                    'in_system_sent' => 0,
                    'emails_sent' => 0,
                    'failures' => 1,
                ];
            });
        $delinquencyCases = Mockery::mock(DelinquencyCaseService::class);
        $delinquencyCases->shouldReceive('processExpiredGracePeriods')
            ->once()
            ->andReturnUsing(function () use (&$callOrder): array {
                $callOrder[] = 'delinquency';

                return [
                    'evaluated' => 0,
                    'cases_created' => 0,
                    'admin_notifications' => 0,
                    'vendor_notifications' => 0,
                    'failures' => 0,
                ];
            });

        $this->instance(RentalPaymentNotificationService::class, $notifications);
        $this->instance(DelinquencyCaseService::class, $delinquencyCases);

        $this->artisan('rental:send-payment-notifications')
            ->expectsOutputToContain(
                '1 delivery or case operation(s) failed; inspect logs for details.'
            )
            ->assertExitCode(Command::FAILURE);

        $this->assertSame(['notifications', 'delinquency'], $callOrder);
    }

    public function test_skipped_or_ineligible_work_without_recorded_failures_returns_success(): void
    {
        $notifications = Mockery::mock(RentalPaymentNotificationService::class);
        $notifications->shouldReceive('processScheduledNotifications')
            ->once()
            ->andReturn([
                'evaluated' => 0,
                'events' => 0,
                'in_system_sent' => 0,
                'emails_sent' => 0,
                'failures' => 0,
            ]);
        $delinquencyCases = Mockery::mock(DelinquencyCaseService::class);
        $delinquencyCases->shouldReceive('processExpiredGracePeriods')
            ->once()
            ->andReturn([
                'evaluated' => 0,
                'cases_created' => 0,
                'admin_notifications' => 0,
                'vendor_notifications' => 0,
                'failures' => 0,
            ]);

        $this->instance(RentalPaymentNotificationService::class, $notifications);
        $this->instance(DelinquencyCaseService::class, $delinquencyCases);

        $this->artisan('rental:send-payment-notifications')
            ->expectsOutputToContain(
                'Evaluated 0 installments; processed 0 event(s); sent 0 in-system notification(s) and 0 email(s).'
            )
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_delinquency_failures_also_return_command_failure(): void
    {
        $notifications = Mockery::mock(RentalPaymentNotificationService::class);
        $notifications->shouldReceive('processScheduledNotifications')
            ->once()
            ->andReturn([
                'evaluated' => 0,
                'events' => 0,
                'in_system_sent' => 0,
                'emails_sent' => 0,
                'failures' => 0,
            ]);
        $delinquencyCases = Mockery::mock(DelinquencyCaseService::class);
        $delinquencyCases->shouldReceive('processExpiredGracePeriods')
            ->once()
            ->andReturn([
                'evaluated' => 1,
                'cases_created' => 0,
                'admin_notifications' => 0,
                'vendor_notifications' => 0,
                'failures' => 2,
            ]);

        $this->instance(RentalPaymentNotificationService::class, $notifications);
        $this->instance(DelinquencyCaseService::class, $delinquencyCases);

        $this->artisan('rental:send-payment-notifications')
            ->expectsOutputToContain(
                '2 delivery or case operation(s) failed; inspect logs for details.'
            )
            ->assertExitCode(Command::FAILURE);
    }

    public function test_query_exception_is_not_swallowed_or_reported_as_success(): void
    {
        $exception = new QueryException(
            'sqlite',
            'select * from rental_notification_deliveries',
            [],
            new RuntimeException('Database unavailable.')
        );
        $notifications = Mockery::mock(RentalPaymentNotificationService::class);
        $notifications->shouldReceive('processScheduledNotifications')
            ->once()
            ->andThrow($exception);
        $delinquencyCases = Mockery::mock(DelinquencyCaseService::class);
        $delinquencyCases->shouldNotReceive('processExpiredGracePeriods');

        $command = new SendRentalPaymentNotifications();

        try {
            $command->handle($notifications, $delinquencyCases);
            $this->fail('The query exception should propagate from the command.');
        } catch (QueryException $thrown) {
            $this->assertSame($exception, $thrown);
        }
    }
}
