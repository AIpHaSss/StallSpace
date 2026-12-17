<?php

namespace Tests\Feature;

use App\Mail\AdminEventNotificationMail;
use App\Mail\RentalPaymentNotificationMail;
use App\Models\Administrator;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Services\RentalNotificationOutboxProcessor;
use App\Services\DelinquencyCaseService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class RentalPaymentNotificationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.from.name' => 'StallSpace System']);

        Carbon::setTestNow('2026-12-10 08:00:00');

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('email')->nullable();
            $table->string('business_name');
            $table->string('status')->default('Active');
        });

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('super_admins', function (Blueprint $table): void {
            $table->increments('super_admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->integer('vendor_id')->primary();
            $table->string('email')->unique();
            $table->string('password_hash')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->integer('admin_id')->nullable();
            $table->date('reservation_date');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->decimal('total_amount', 12, 2);
            $table->string('reservation_status', 30);
            $table->string('contract_finalization_status', 60)->nullable();
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->string('stall_number');
            $table->string('stall_type')->nullable();
            $table->string('map_id')->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->nullable();
        });

        Schema::create('additional_rental_charges', function (Blueprint $table): void {
            $table->increments('additional_charge_id');
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->decimal('rental_amount', 10, 2);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('payment_status', 30)->default('Unpaid');
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->integer('staff_id')->nullable();
            $table->integer('admin_id')->nullable();
            $table->string('payment_type')->nullable();
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->string('payment_status', 30);
            $table->string('official_receipt_no')->nullable();
        });

        Schema::create('installment_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->integer('reservation_id')->unique();
            $table->decimal('total_amount', 12, 2);
            $table->unsignedSmallInteger('number_of_months');
            $table->decimal('monthly_amount', 12, 2);
            $table->date('first_due_date');
            $table->string('schedule_status', 20)->default('Active');
            $table->timestamps();
        });

        Schema::create('installment_schedule_items', function (Blueprint $table): void {
            $table->increments('installment_id');
            $table->integer('schedule_id');
            $table->unsignedSmallInteger('installment_number');
            $table->date('due_date');
            $table->decimal('amount_due', 12, 2);
            $table->decimal('amount_paid', 12, 2)->default(0);
            $table->string('installment_status', 20)->default('Upcoming');
            $table->timestamps();
        });

        $notificationsMigration = require database_path(
            'migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationsMigration->up();

        $deliveryMigration = require database_path(
            'migrations/2026_12_11_100000_create_rental_notification_deliveries_table.php'
        );
        $deliveryMigration->up();

        $leaseMigration = require database_path(
            'migrations/2026_12_13_000001_add_email_attempt_leases_to_rental_notification_deliveries.php'
        );
        $leaseMigration->up();

        $adminEmailDeliveryMigration = require database_path(
            'migrations/2026_12_13_000002_create_rental_admin_email_deliveries_table.php'
        );
        $adminEmailDeliveryMigration->up();

        $auditMigration = require database_path(
            'migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditMigration->up();

        $delinquencyMigration = require database_path(
            'migrations/2026_12_11_110000_create_delinquency_cases_table.php'
        );
        $delinquencyMigration->up();
        Schema::table('delinquency_cases', function (Blueprint $table): void {
            $table->integer('operational_staff_id')->nullable();
        });

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->string('setting_key')->primary();
            $table->text('setting_value')->nullable();
        });

        DB::table('administrator')->insert([
            [
                'admin_id' => 1,
                'first_name' => 'Market',
                'last_name' => 'Administrator',
                'username' => 'market-admin',
                'password_hash' => 'not-used',
                'is_active' => true,
            ],
            [
                'admin_id' => 2,
                'first_name' => 'Second',
                'last_name' => 'Administrator',
                'username' => 'second-admin',
                'password_hash' => 'not-used',
                'is_active' => true,
            ],
        ]);
        DB::table('super_admins')->insert([
            'super_admin_id' => 1,
            'first_name' => 'System',
            'last_name' => 'Owner',
            'username' => 'system-owner',
            'password_hash' => 'not-used',
            'is_active' => true,
        ]);

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status')->default('Active');
            $table->boolean('must_change_password')->default(false);
        });
        DB::table('market_staff')->insert([
            [
                'staff_id' => 4,
                'first_name' => 'Ari',
                'last_name' => 'Staff',
                'status' => 'Active',
                'must_change_password' => false,
            ],
            [
                'staff_id' => 5,
                'first_name' => 'Bea',
                'last_name' => 'Staff',
                'status' => 'Active',
                'must_change_password' => false,
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('rental_admin_email_deliveries');
        Schema::dropIfExists('rental_notification_deliveries');
        Schema::dropIfExists('delinquency_cases');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('installment_schedule_items');
        Schema::dropIfExists('installment_schedule');
        Schema::dropIfExists('payment');
        Schema::dropIfExists('additional_rental_charges');
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('vendor_accounts');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('market_staff');
        Schema::dropIfExists('super_admins');
        Schema::dropIfExists('administrator');
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_missed_seven_day_and_due_date_reminders_include_actual_balances_and_use_verified_account_email(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 200],
            ['due_date' => '2026-12-10', 'amount_due' => 700, 'amount_paid' => 0],
        ]);

        Artisan::call('rental:send-payment-notifications');

        $this->assertSame(3, DB::table('notifications')->count());
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $vendorId,
            'data->event_type' => 'rental_payment.reminder',
        ]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $vendorId,
            'data->event_type' => 'rental_payment.due',
        ]);
        $this->assertSame(2, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->where('data->event_type', 'rental_payment.reminder')
            ->count());

        $messages = DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->pluck('data')
            ->map(fn (string $data): string => json_decode($data, true)['message'])
            ->implode(' ');
        $this->assertStringContainsString('S-17', $messages);
        $this->assertStringContainsString('Monthly rental amount: PHP 500.00', $messages);
        $this->assertStringContainsString('Amount already paid: PHP 200.00', $messages);
        $this->assertStringContainsString('Remaining balance: PHP 300.00', $messages);
        $this->assertStringContainsString('The seven-day reminder is being sent late.', $messages);
        $this->assertStringContainsString('As of Dec 10, 2026, this installment is due today.', $messages);
        $this->assertStringContainsString('authorized Market Staff', $messages);

        Mail::assertSent(RentalPaymentNotificationMail::class, 3);
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            function (RentalPaymentNotificationMail $mail): bool {
                if (
                    ! $mail->hasTo('verified.vendor@example.test')
                    || $mail->mailTitle !== 'Rental payment due in 7 days'
                ) {
                    return false;
                }

                $mail->assertHasSubject('Rental payment due in 7 days');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $this->assertStringContainsString('Due date: Dec 17, 2026', $mail->mailMessage);
                $this->assertStringContainsString('Remaining balance: PHP 300.00', $mail->mailMessage);

                return true;
            }
        );
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            function (RentalPaymentNotificationMail $mail): bool {
                if (
                    ! $mail->hasTo('verified.vendor@example.test')
                    || $mail->mailTitle !== 'Rental payment due today'
                ) {
                    return false;
                }

                $mail->assertHasSubject('Rental payment due today');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $this->assertStringContainsString('Due date: Dec 10, 2026', $mail->mailMessage);
                $this->assertStringContainsString('Remaining balance: PHP 700.00', $mail->mailMessage);

                return true;
            }
        );
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            function (RentalPaymentNotificationMail $mail): bool {
                if (
                    ! $mail->hasTo('verified.vendor@example.test')
                    || $mail->mailTitle !== 'Rental payment reminder (sent late)'
                ) {
                    return false;
                }

                $this->assertStringContainsString(
                    'As of Dec 10, 2026, this installment is due today.',
                    $mail->mailMessage
                );
                $this->assertStringContainsString('Amount already paid: PHP 0.00', $mail->mailMessage);
                $this->assertStringContainsString('Remaining balance: PHP 700.00', $mail->mailMessage);

                return true;
            }
        );
        $this->assertSame(3, DB::table('rental_notification_deliveries')
            ->whereNotNull('email_sent_at')
            ->count());
    }

    public function test_missed_due_date_is_caught_up_and_overdue_behavior_excludes_paid_or_nonfinalized_installments(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-09', 'amount_due' => 500, 'amount_paid' => 200],
            ['due_date' => '2026-12-09', 'amount_due' => 400, 'amount_paid' => 400],
            [
                'due_date' => '2026-12-09',
                'amount_due' => 800,
                'amount_paid' => 0,
                'contract_status' => 'Requirements Submitted',
            ],
        ]);

        Artisan::call('rental:send-payment-notifications');

        $notification = DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->where('data->event_type', 'rental_payment.overdue')
            ->first();
        $this->assertNotNull($notification);
        $message = json_decode($notification->data, true)['message'];
        $this->assertStringContainsString('overdue', $message);
        $this->assertStringContainsString('7-day grace period applies through Dec 16, 2026', $message);
        $this->assertStringContainsString('Remaining balance: PHP 300.00', $message);
        $this->assertSame(3, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->count());
        $this->assertSame(3, DB::table('rental_notification_deliveries')
            ->where('vendor_id', $vendorId)
            ->count());
        $this->assertSame(3, DB::table('rental_notification_deliveries')
            ->where('vendor_id', $vendorId)
            ->whereNotNull('email_sent_at')
            ->count());
        $this->assertSame(1, DB::table('rental_notification_deliveries')
            ->where('event_type', 'overdue')
            ->count());
        $this->assertSame(1, DB::table('rental_notification_deliveries')
            ->where('event_type', 'due_date')
            ->count());
        $dueCatchUp = DB::table('rental_notification_deliveries')
            ->where('event_type', 'due_date')
            ->value('payload');
        $this->assertStringContainsString(
            'This installment was due on Dec 09, 2026 and is currently overdue as of Dec 10, 2026.',
            json_decode($dueCatchUp, true)['message']
        );
        $this->assertStringContainsString(
            'Remaining balance: PHP 300.00',
            json_decode($dueCatchUp, true)['message']
        );
        $eligibleInstallmentId = (int) DB::table('installment_schedule_items')
            ->where('amount_due', 500)
            ->value('installment_id');
        $this->assertSame(
            [$eligibleInstallmentId],
            DB::table('rental_notification_deliveries')
                ->distinct()
                ->orderBy('installment_id')
                ->pluck('installment_id')
                ->map(static fn ($id): int => (int) $id)
                ->all()
        );
        $reservation = DB::table('reservation')
            ->where('vendor_id', $vendorId)
            ->where('contract_finalization_status', 'Finalized')
            ->first();
        $this->assertNotNull($reservation);
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            function (RentalPaymentNotificationMail $mail): bool {
                if ($mail->mailTitle !== 'Rental payment overdue') {
                    return false;
                }

                $mail->assertHasSubject('Rental payment overdue');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $this->assertStringContainsString('grace period applies through Dec 16, 2026', $mail->mailMessage);
                $this->assertStringContainsString('Remaining balance: PHP 300.00', $mail->mailMessage);

                return $mail->hasTo('verified.vendor@example.test');
            }
        );
    }

    public function test_repeated_scheduler_runs_do_not_duplicate_successful_reminder_or_email(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-12-12 08:00:00');
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);

        Artisan::call('rental:send-payment-notifications');
        Artisan::call('rental:send-payment-notifications');

        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->count());
        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        Mail::assertSent(RentalPaymentNotificationMail::class, 1);
        $message = json_decode(
            (string) DB::table('notifications')
                ->where('notifiable_id', $vendorId)
                ->value('data'),
            true
        )['message'];
        $this->assertStringContainsString('The seven-day reminder is being sent late.', $message);
        $this->assertStringContainsString('As of Dec 12, 2026, this installment is not yet due.', $message);
    }

    public function test_pending_scheduled_reminder_is_suppressed_after_full_payment_without_deleting_event_history(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $deliveryId = $this->createPendingScheduledReminder($vendorId);
        $deliveryBefore = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertNotNull($deliveryBefore);

        DB::table('installment_schedule_items')
            ->where('installment_id', $deliveryBefore->installment_id)
            ->update(['amount_paid' => 500]);

        $processor = app(RentalNotificationOutboxProcessor::class);
        $processor->processVendorDeliveryById($deliveryId);
        $processor->processVendorDeliveryById($deliveryId);
        app(\App\Services\RentalPaymentNotificationService::class)
            ->processScheduledNotifications();

        $deliveryAfter = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertNotNull($deliveryAfter);
        $this->assertSame($deliveryBefore->event_key, $deliveryAfter->event_key);
        $this->assertSame('suppressed', $deliveryAfter->email_status);
        $this->assertSame(
            'SUPPRESSED_PRE_SMTP: Installment was fully paid before SMTP started.',
            $deliveryAfter->email_last_error
        );
        $this->assertNull($deliveryAfter->email_smtp_started_at);
        $this->assertNull($deliveryAfter->email_lease_owner);
        $this->assertSame(1, (int) $deliveryAfter->email_attempts);
        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->count());
        Mail::assertNothingSent();

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.rental-email-deliveries.index').'?status=suppressed')
            ->assertOk()
            ->assertSeeText('Suppressed')
            ->assertSeeText($deliveryBefore->event_key);
        $this->withSession(['admin_id' => 1])
            ->get(route('admin.rental-email-deliveries.show', ['vendor', $deliveryId]))
            ->assertOk()
            ->assertSeeText('No email was sent')
            ->assertSeeText('Suppressed before SMTP: installment was fully paid.')
            ->assertSeeText('outbox event remains available for audit');
    }

    public function test_pending_partial_reminder_discloses_its_original_balance_effective_date(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $deliveryId = $this->createPendingScheduledReminder($vendorId);
        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertNotNull($delivery);
        $legacyPayload = json_decode($delivery->payload, true);
        $legacyPayload['message'] = str_replace(
            ' The installment status and payment amounts in this notice are as of Dec 10, 2026. '
                .'Please check your current balance before paying.',
            '',
            $legacyPayload['message']
        );
        $this->assertStringNotContainsString(
            'The installment status and payment amounts in this notice are as of',
            $legacyPayload['message']
        );
        DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->update(['payload' => json_encode($legacyPayload, JSON_THROW_ON_ERROR)]);

        DB::table('installment_schedule_items')
            ->where('installment_id', $delivery->installment_id)
            ->update(['amount_paid' => 200]);
        Carbon::setTestNow('2026-12-11 08:00:00');

        app(RentalNotificationOutboxProcessor::class)
            ->processVendorDeliveryById($deliveryId);

        $this->assertSame('sent', DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->value('email_status'));
        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        $effectivePayload = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->value('payload');
        $this->assertStringContainsString(
            'The installment status and payment amounts in this notice are as of Dec 10, 2026.',
            json_decode($effectivePayload, true)['message']
        );
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            function (RentalPaymentNotificationMail $mail): bool {
                $this->assertStringContainsString(
                    'Remaining balance: PHP 500.00',
                    $mail->mailMessage
                );
                $this->assertStringContainsString(
                    'The installment status and payment amounts in this notice are as of Dec 10, 2026.',
                    $mail->mailMessage
                );
                $this->assertStringNotContainsString(
                    'Remaining balance: PHP 300.00',
                    $mail->mailMessage
                );

                return $mail->hasTo('verified.vendor@example.test');
            },
            1
        );
    }

    public function test_pending_scheduled_reminder_is_suppressed_when_reservation_becomes_ineligible(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $deliveryId = $this->createPendingScheduledReminder($vendorId);
        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertNotNull($delivery);
        $scheduleId = (int) DB::table('installment_schedule_items')
            ->where('installment_id', $delivery->installment_id)
            ->value('schedule_id');
        $reservationId = (int) DB::table('installment_schedule')
            ->where('schedule_id', $scheduleId)
            ->value('reservation_id');
        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update(['reservation_status' => 'Cancelled']);

        app(RentalNotificationOutboxProcessor::class)
            ->processVendorDeliveryById($deliveryId);

        $deliveryAfter = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame('suppressed', $deliveryAfter->email_status);
        $this->assertSame(
            'SUPPRESSED_PRE_SMTP: The installment reservation is no longer eligible for scheduled notices.',
            $deliveryAfter->email_last_error
        );
        Mail::assertNothingSent();

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.rental-email-deliveries.show', ['vendor', $deliveryId]))
            ->assertOk()
            ->assertSeeText('Suppressed before SMTP: reservation is no longer eligible.');
    }

    public function test_pending_scheduled_reminder_is_suppressed_when_reservation_vendor_changes(): void
    {
        Mail::fake();
        $originalVendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $newVendorId = $this->createVendorWithInstallments([], 5, 'new-owner');
        $deliveryId = $this->createPendingScheduledReminder($originalVendorId);
        $deliveryBefore = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertNotNull($deliveryBefore);
        $scheduleId = (int) DB::table('installment_schedule_items')
            ->where('installment_id', $deliveryBefore->installment_id)
            ->value('schedule_id');
        $reservationId = (int) DB::table('installment_schedule')
            ->where('schedule_id', $scheduleId)
            ->value('reservation_id');

        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update(['vendor_id' => $newVendorId]);

        $processor = app(RentalNotificationOutboxProcessor::class);
        $processor->processVendorDeliveryById($deliveryId);
        $processor->processVendorDeliveryById($deliveryId);

        $deliveryAfter = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame('suppressed', $deliveryAfter->email_status);
        $this->assertSame($deliveryBefore->event_key, $deliveryAfter->event_key);
        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        $this->assertSame(
            'SUPPRESSED_PRE_SMTP: Reservation/vendor ownership mismatch before SMTP started.',
            $deliveryAfter->email_last_error
        );
        $this->assertNull($deliveryAfter->email_smtp_started_at);
        $this->assertNull($deliveryAfter->email_lease_owner);
        $this->assertSame(1, (int) $deliveryAfter->email_attempts);
        Mail::assertNothingSent();

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.rental-email-deliveries.show', ['vendor', $deliveryId]))
            ->assertOk()
            ->assertSeeText('Suppressed before SMTP: reservation/vendor ownership mismatch.');
    }

    public function test_grace_expired_delivery_is_suppressed_when_case_vendor_differs_from_reservation(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 100],
        ]);
        $otherVendorId = $this->createVendorWithInstallments([], 5, 'other-owner');
        $deliveryId = $this->createPendingGraceExpiredDelivery($vendorId);
        $deliveryBefore = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertNotNull($deliveryBefore);
        $caseId = (int) json_decode($deliveryBefore->payload, true)['related_record_id'];

        DB::table('delinquency_cases')
            ->where('case_id', $caseId)
            ->update(['vendor_id' => $otherVendorId]);

        $processor = app(RentalNotificationOutboxProcessor::class);
        $processor->processVendorDeliveryById($deliveryId);
        $processor->processVendorDeliveryById($deliveryId);

        $deliveryAfter = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame('suppressed', $deliveryAfter->email_status);
        $this->assertSame($deliveryBefore->event_key, $deliveryAfter->event_key);
        $this->assertSame(
            'SUPPRESSED_PRE_SMTP: Reservation/vendor ownership mismatch before SMTP started.',
            $deliveryAfter->email_last_error
        );
        $this->assertSame(1, (int) $deliveryAfter->email_attempts);
        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        Mail::assertNothingSent();
    }

    public function test_matched_grace_expired_case_and_reservation_can_send(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 100],
        ]);
        $deliveryId = $this->createPendingGraceExpiredDelivery($vendorId);

        app(RentalNotificationOutboxProcessor::class)
            ->processVendorDeliveryById($deliveryId);

        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame('sent', $delivery->email_status);
        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            fn (RentalPaymentNotificationMail $mail): bool => $mail->mailTitle === 'Rental grace period expired'
                && $mail->hasTo('verified.vendor@example.test'),
            1
        );
    }

    public function test_pending_grace_expired_delivery_is_suppressed_when_case_is_resolved(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 100],
        ]);
        $deliveryId = $this->createPendingGraceExpiredDelivery($vendorId);
        $deliveryBefore = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertNotNull($deliveryBefore);
        $caseId = (int) json_decode($deliveryBefore->payload, true)['related_record_id'];

        DB::table('delinquency_cases')
            ->where('case_id', $caseId)
            ->update(['case_status' => 'Resolved', 'resolved_at' => now()]);

        app(RentalNotificationOutboxProcessor::class)
            ->processVendorDeliveryById($deliveryId);

        $deliveryAfter = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame('suppressed', $deliveryAfter->email_status);
        $this->assertSame(
            'SUPPRESSED_PRE_SMTP: The delinquency case was resolved before SMTP started.',
            $deliveryAfter->email_last_error
        );
        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        Mail::assertNothingSent();

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.rental-email-deliveries.show', ['vendor', $deliveryId]))
            ->assertOk()
            ->assertSeeText('Suppressed before SMTP: delinquency case was resolved.');
    }

    public function test_payment_recorded_email_is_not_subject_to_installment_notice_suppression(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([]);
        $deliveryId = $this->insertPendingVendorDelivery(
            $vendorId,
            'payment:unrelated-notice:recorded'
        );

        app(RentalNotificationOutboxProcessor::class)
            ->processVendorDeliveryById($deliveryId);

        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame('sent', $delivery->email_status);
        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            function (RentalPaymentNotificationMail $mail): bool {
                $this->assertSame('A payment was recorded.', $mail->mailMessage);

                return $mail->hasTo('verified.vendor@example.test');
            },
            1
        );
    }

    public function test_existing_reminder_event_is_not_recreated_or_delivered_again(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);

        Artisan::call('rental:send-payment-notifications');
        $originalDelivery = DB::table('rental_notification_deliveries')->sole();
        $originalPayload = $originalDelivery->payload;
        $originalCreatedAt = $originalDelivery->created_at;

        Carbon::setTestNow('2026-12-12 08:00:00');
        Artisan::call('rental:send-payment-notifications');

        $this->assertSame(1, DB::table('rental_notification_deliveries')->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->count());
        $delivery = DB::table('rental_notification_deliveries')->sole();
        $this->assertSame($originalDelivery->id, $delivery->id);
        $this->assertSame($originalPayload, $delivery->payload);
        $this->assertSame($originalCreatedAt, $delivery->created_at);
        Mail::assertSent(RentalPaymentNotificationMail::class, 1);
    }

    public function test_email_is_not_resent_when_persisting_accepted_delivery_state_fails(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        DB::unprepared(
            'CREATE TRIGGER fail_marking_rental_email_sent '
            .'BEFORE UPDATE ON rental_notification_deliveries '
            ."WHEN NEW.email_status = 'sent' "
            ."BEGIN SELECT RAISE(FAIL, 'simulated delivery-state write failure'); END"
        );

        Artisan::call('rental:send-payment-notifications');

        $delivery = DB::table('rental_notification_deliveries')->sole();
        $this->assertSame('sending', $delivery->email_status);
        $this->assertNotNull($delivery->email_last_attempt_at);
        $this->assertNotNull($delivery->email_lease_owner);
        $this->assertNotNull($delivery->email_lease_expires_at);
        $this->assertNotNull($delivery->email_smtp_started_at);
        $this->assertNull($delivery->email_sent_at);
        $this->assertNotNull($delivery->in_system_sent_at);
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->count());
        Mail::assertSent(RentalPaymentNotificationMail::class, 1);

        Carbon::setTestNow('2026-12-10 08:03:00');
        Artisan::call('rental:process-notification-outbox');

        $this->assertSame('unconfirmed', DB::table('rental_notification_deliveries')
            ->sole()
            ->email_status);
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->count());
        Mail::assertSent(RentalPaymentNotificationMail::class, 1);
    }

    public function test_ambiguous_smtp_failure_is_unconfirmed_and_not_automatically_retried(): void
    {
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);

        $mailer = Mockery::mock();
        $mailer->shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('Temporary mail transport failure.'));
        Mail::shouldReceive('to')
            ->once()
            ->with('verified.vendor@example.test')
            ->andReturn($mailer);

        Artisan::call('rental:send-payment-notifications');

        $delivery = DB::table('rental_notification_deliveries')->sole();
        $this->assertSame('reminder_7_days', $delivery->event_type);
        $this->assertSame('unconfirmed', $delivery->email_status);
        $this->assertSame(1, (int) $delivery->email_attempts);
        $this->assertSame('SMTP outcome unknown: '.\RuntimeException::class, $delivery->email_last_error);
        $this->assertNotNull($delivery->email_smtp_started_at);
        $this->assertNull($delivery->email_lease_owner);
        $this->assertNotNull($delivery->in_system_sent_at);
        $this->assertSame(1, DB::table('notifications')->count());

        Carbon::setTestNow('2026-12-10 09:01:00');
        Artisan::call('rental:process-notification-outbox');

        $delivery = DB::table('rental_notification_deliveries')->sole();
        $this->assertSame('unconfirmed', $delivery->email_status);
        $this->assertSame(1, (int) $delivery->email_attempts);
        $this->assertNull($delivery->email_sent_at);
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->count());
    }

    public function test_vendor_email_change_before_smtp_is_retryable_without_sending_to_stale_address(): void
    {
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $deliveryId = (int) DB::table('rental_notification_deliveries')->insertGetId([
            'event_key' => 'payment:9001:recorded',
            'vendor_id' => $vendorId,
            'installment_id' => null,
            'payment_id' => null,
            'event_type' => 'payment_recorded',
            'payload' => json_encode([
                'title' => 'Payment recorded',
                'message' => 'A payment was recorded.',
            ]),
            'email_status' => 'pending',
            'email_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $staleAddressMailer = Mockery::mock();
        $staleAddressMailer->shouldNotReceive('send');
        $correctedAddressMailer = Mockery::mock();
        $correctedAddressMailer->shouldReceive('send')->once();
        Mail::shouldReceive('to')
            ->once()
            ->with('verified.vendor@example.test')
            ->andReturnUsing(function () use ($staleAddressMailer, $vendorId) {
                DB::table('vendor_accounts')
                    ->where('vendor_id', $vendorId)
                    ->update(['email' => 'changed.vendor@example.test']);

                return $staleAddressMailer;
            });
        Mail::shouldReceive('to')
            ->once()
            ->with('corrected.vendor@example.test')
            ->andReturn($correctedAddressMailer);

        $stats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processVendorDeliveryById($deliveryId);

        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame(1, $stats['failed']);
        $this->assertSame('failed', $delivery->email_status);
        $this->assertSame(1, (int) $delivery->email_attempts);
        $this->assertStringStartsWith('PRE_SMTP: ', $delivery->email_last_error);
        $this->assertStringContainsString(
            'Vendor verified email changed or became unavailable before SMTP started.',
            $delivery->email_last_error
        );
        $this->assertNull($delivery->email_smtp_started_at);
        $this->assertNull($delivery->email_lease_owner);
        $this->assertNull($delivery->email_lease_expires_at);
        $this->assertNotNull($delivery->email_last_attempt_at);

        $recoveryStats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(2);
        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame(0, $recoveryStats['recovered']);
        $this->assertSame('failed', $delivery->email_status);
        $this->assertStringStartsWith('PRE_SMTP: ', $delivery->email_last_error);

        DB::table('vendor_accounts')
            ->where('vendor_id', $vendorId)
            ->update(['email' => 'corrected.vendor@example.test']);
        Carbon::setTestNow(now()->addMinutes(60));
        $retryStats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(2);

        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame(1, $retryStats['sent']);
        $this->assertSame('sent', $delivery->email_status);
        $this->assertSame(2, (int) $delivery->email_attempts);
        $this->assertSame('corrected.vendor@example.test', $delivery->email_recipient);
        $this->assertNotNull($delivery->email_smtp_started_at);
        $this->assertNotNull($delivery->email_sent_at);
    }

    public function test_unverified_vendor_delivery_is_deferred_without_starving_other_outbox_records(): void
    {
        Mail::fake();
        $unverifiedVendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        DB::table('vendor_accounts')
            ->where('vendor_id', $unverifiedVendorId)
            ->update(['email_verified_at' => null]);

        $eligibleVendorId = $this->createVendorWithInstallments(
            [['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0]],
            emailSuffix: 'eligible'
        );
        $insertVendorDelivery = function (int $vendorId, string $eventKey): int {
            return (int) DB::table('rental_notification_deliveries')->insertGetId([
                'event_key' => $eventKey,
                'vendor_id' => $vendorId,
                'installment_id' => null,
                'payment_id' => null,
                'event_type' => 'payment_recorded',
                'payload' => json_encode([
                    'title' => 'Payment recorded',
                    'message' => 'A payment was recorded.',
                ]),
                'email_status' => 'pending',
                'email_attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };
        $deferredDeliveryId = $insertVendorDelivery($unverifiedVendorId, 'test:unverified-vendor');
        $eligibleDeliveryId = $insertVendorDelivery($eligibleVendorId, 'test:eligible-vendor');

        $reservationId = (int) DB::table('reservation')
            ->where('vendor_id', $eligibleVendorId)
            ->value('reservation_id');
        $paymentId = (int) DB::table('payment')->insertGetId([
            'reservation_id' => $reservationId,
            'staff_id' => 4,
            'admin_id' => 1,
            'payment_type' => 'Full Payment',
            'amount' => 500,
            'payment_date' => '2026-12-10',
            'payment_status' => 'Paid',
        ]);
        DB::table('rental_admin_email_deliveries')->insert([
            'event_key' => "test:admin-delivery:{$paymentId}",
            'payment_id' => $paymentId,
            'recipient_email' => 'admin@example.test',
            'payload' => json_encode([
                'subject' => 'Payment fully settled',
                'message' => 'A rental payment was fully settled.',
                'action_label' => 'Review reservations',
                'action_url' => route('admin.reservations.index'),
            ]),
            'email_status' => 'pending',
            'email_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $stats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(2);

        $this->assertSame(2, $stats['sent']);
        $deferredDelivery = DB::table('rental_notification_deliveries')
            ->where('id', $deferredDeliveryId)
            ->first();
        $this->assertSame('pending', $deferredDelivery->email_status);
        $this->assertSame(0, (int) $deferredDelivery->email_attempts);
        $this->assertNull($deferredDelivery->email_last_attempt_at);
        $this->assertNull($deferredDelivery->email_smtp_started_at);
        $this->assertSame('sent', DB::table('rental_notification_deliveries')
            ->where('id', $eligibleDeliveryId)
            ->value('email_status'));
        $this->assertSame('sent', DB::table('rental_admin_email_deliveries')
            ->where('payment_id', $paymentId)
            ->value('email_status'));
        $this->assertFalse(Mail::sent(RentalPaymentNotificationMail::class)
            ->contains(fn (RentalPaymentNotificationMail $mail): bool => $mail->hasTo(
                'verified.vendor@example.test'
            )));
        Mail::assertSent(RentalPaymentNotificationMail::class, 1);
        Mail::assertSent(AdminEventNotificationMail::class, 1);

        DB::table('vendor_accounts')
            ->where('vendor_id', $unverifiedVendorId)
            ->update(['email_verified_at' => now()]);

        $laterStats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(2);

        $this->assertSame(1, $laterStats['sent']);
        $this->assertSame('sent', DB::table('rental_notification_deliveries')
            ->where('id', $deferredDeliveryId)
            ->value('email_status'));
        $this->assertTrue(Mail::sent(RentalPaymentNotificationMail::class)
            ->contains(fn (RentalPaymentNotificationMail $mail): bool => $mail->hasTo(
                'verified.vendor@example.test'
            )));
    }

    public function test_invalid_verified_vendor_email_is_deferred_without_starting_smtp(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        DB::table('vendor_accounts')
            ->where('vendor_id', $vendorId)
            ->update(['email' => 'not-a-valid-email']);
        $deliveryId = (int) DB::table('rental_notification_deliveries')->insertGetId([
            'event_key' => 'test:invalid-vendor-email',
            'vendor_id' => $vendorId,
            'installment_id' => null,
            'payment_id' => null,
            'event_type' => 'payment_recorded',
            'payload' => json_encode([
                'title' => 'Payment recorded',
                'message' => 'A payment was recorded.',
            ]),
            'email_status' => 'pending',
            'email_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(\App\Services\RentalNotificationOutboxProcessor::class)->processBatch(2);

        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame('pending', $delivery->email_status);
        $this->assertSame(0, (int) $delivery->email_attempts);
        $this->assertNotNull($delivery->email_last_attempt_at);
        $this->assertSame(
            'The verified vendor account email address is invalid.',
            $delivery->email_last_error
        );
        $this->assertNull($delivery->email_smtp_started_at);
        $this->assertNull($delivery->email_lease_owner);
        Mail::assertNothingSent();
    }

    public function test_invalid_admin_recipient_is_deferred_and_recovers_after_correction(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([]);
        $reservationId = (int) DB::table('reservation')
            ->where('vendor_id', $vendorId)
            ->value('reservation_id');
        $paymentId = $this->insertOutboxTestPayment($reservationId);
        $invalidDeliveryId = $this->insertPendingAdminDelivery(
            $paymentId,
            'admin:invalid-recipient'
        );
        DB::table('rental_admin_email_deliveries')
            ->where('id', $invalidDeliveryId)
            ->update(['recipient_email' => 'invalid-admin-address']);
        $validDeliveryId = $this->insertPendingAdminDelivery(
            $paymentId,
            'admin:valid-after-invalid'
        );
        DB::table('rental_admin_email_deliveries')
            ->where('id', $validDeliveryId)
            ->update(['recipient_email' => 'valid.admin@example.test']);

        $stats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(2);

        $this->assertSame(1, $stats['processed']);
        $invalidDelivery = DB::table('rental_admin_email_deliveries')
            ->where('id', $invalidDeliveryId)
            ->first();
        $this->assertSame('pending', $invalidDelivery->email_status);
        $this->assertSame(0, (int) $invalidDelivery->email_attempts);
        $this->assertNotNull($invalidDelivery->email_last_attempt_at);
        $this->assertSame(
            'The Admin recipient email address is invalid.',
            $invalidDelivery->email_last_error
        );
        $this->assertNull($invalidDelivery->email_smtp_started_at);
        $this->assertNull($invalidDelivery->email_lease_owner);
        $this->assertNull($invalidDelivery->email_lease_expires_at);
        $this->assertSame('sent', DB::table('rental_admin_email_deliveries')
            ->where('id', $validDeliveryId)
            ->value('email_status'));
        Mail::assertSent(
            AdminEventNotificationMail::class,
            fn (AdminEventNotificationMail $mail): bool => $mail->hasTo(
                'valid.admin@example.test'
            ),
            1
        );

        DB::table('rental_admin_email_deliveries')
            ->where('id', $invalidDeliveryId)
            ->update(['recipient_email' => 'corrected.admin@example.test']);
        $deferredStats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(2);

        $this->assertSame(0, $deferredStats['processed']);
        Mail::assertSent(AdminEventNotificationMail::class, 1);

        Carbon::setTestNow(now()->addMinutes(60));
        $retryStats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(2);

        $this->assertSame(1, $retryStats['processed']);
        $this->assertSame('sent', DB::table('rental_admin_email_deliveries')
            ->where('id', $invalidDeliveryId)
            ->value('email_status'));
        $this->assertSame(1, (int) DB::table('rental_admin_email_deliveries')
            ->where('id', $invalidDeliveryId)
            ->value('email_attempts'));
        Mail::assertSent(
            AdminEventNotificationMail::class,
            fn (AdminEventNotificationMail $mail): bool => $mail->hasTo(
                'corrected.admin@example.test'
            ),
            1
        );
        Mail::assertSent(AdminEventNotificationMail::class, 2);
    }

    public function test_valid_vendor_backlog_cannot_consume_admin_batch_capacity(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([]);
        for ($index = 1; $index <= 8; $index++) {
            $this->insertPendingVendorDelivery($vendorId, "fairness:vendor:{$index}");
        }

        $reservationId = (int) DB::table('reservation')
            ->where('vendor_id', $vendorId)
            ->value('reservation_id');
        $paymentId = $this->insertOutboxTestPayment($reservationId);
        $adminDeliveryId = $this->insertPendingAdminDelivery(
            $paymentId,
            'fairness:admin:vendor-backlog'
        );

        $stats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(4);

        $this->assertSame(4, $stats['processed']);
        $this->assertSame(3, DB::table('rental_notification_deliveries')
            ->where('vendor_id', $vendorId)
            ->where('email_status', 'sent')
            ->count());
        $this->assertSame('sent', DB::table('rental_admin_email_deliveries')
            ->where('id', $adminDeliveryId)
            ->value('email_status'));
        $this->assertSame(4, (int) DB::table('rental_notification_deliveries')
            ->sum('email_attempts')
            + (int) DB::table('rental_admin_email_deliveries')->sum('email_attempts'));
    }

    public function test_admin_backlog_cannot_consume_vendor_batch_capacity(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([]);
        $vendorDeliveryId = $this->insertPendingVendorDelivery(
            $vendorId,
            'fairness:vendor:admin-backlog'
        );
        $reservationId = (int) DB::table('reservation')
            ->where('vendor_id', $vendorId)
            ->value('reservation_id');
        $paymentId = $this->insertOutboxTestPayment($reservationId);

        for ($index = 1; $index <= 8; $index++) {
            $this->insertPendingAdminDelivery(
                $paymentId,
                "fairness:admin:{$index}"
            );
        }

        $stats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(4);

        $this->assertSame(4, $stats['processed']);
        $this->assertSame('sent', DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->value('email_status'));
        $this->assertSame(3, DB::table('rental_admin_email_deliveries')
            ->where('payment_id', $paymentId)
            ->where('email_status', 'sent')
            ->count());
        $this->assertSame(4, (int) DB::table('rental_notification_deliveries')
            ->sum('email_attempts')
            + (int) DB::table('rental_admin_email_deliveries')->sum('email_attempts'));
    }

    public function test_total_processing_never_exceeds_batch_budget_when_both_categories_are_backlogged(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([]);
        for ($index = 1; $index <= 8; $index++) {
            $this->insertPendingVendorDelivery($vendorId, "budget:vendor:{$index}");
        }

        $reservationId = (int) DB::table('reservation')
            ->where('vendor_id', $vendorId)
            ->value('reservation_id');
        $paymentId = $this->insertOutboxTestPayment($reservationId);
        for ($index = 1; $index <= 8; $index++) {
            $this->insertPendingAdminDelivery(
                $paymentId,
                "budget:admin:{$index}"
            );
        }

        $stats = app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processBatch(4);

        $this->assertSame(4, $stats['processed']);
        $this->assertSame(2, DB::table('rental_notification_deliveries')
            ->where('vendor_id', $vendorId)
            ->where('email_status', 'sent')
            ->count());
        $this->assertSame(2, DB::table('rental_admin_email_deliveries')
            ->where('payment_id', $paymentId)
            ->where('email_status', 'sent')
            ->count());
        $this->assertSame(4, (int) DB::table('rental_notification_deliveries')
            ->sum('email_attempts')
            + (int) DB::table('rental_admin_email_deliveries')->sum('email_attempts'));
    }

    public function test_stale_vendor_attempt_cannot_replace_or_clear_a_newer_live_lease(): void
    {
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $deliveryId = (int) DB::table('rental_notification_deliveries')->insertGetId([
            'event_key' => 'payment:9002:recorded',
            'vendor_id' => $vendorId,
            'installment_id' => null,
            'payment_id' => null,
            'event_type' => 'payment_recorded',
            'payload' => json_encode([
                'title' => 'Payment recorded',
                'message' => 'A payment was recorded.',
            ]),
            'email_status' => 'pending',
            'email_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $newOwner = '2d6e0d39-83d9-4c73-bcf3-4f34c378c2ae';
        $mailer = Mockery::mock();
        $mailer->shouldNotReceive('send');
        Mail::shouldReceive('to')
            ->once()
            ->with('verified.vendor@example.test')
            ->andReturnUsing(function () use ($deliveryId, $mailer, $newOwner) {
                DB::table('rental_notification_deliveries')
                    ->where('id', $deliveryId)
                    ->update([
                        'email_lease_owner' => $newOwner,
                        'email_lease_expires_at' => now()->addMinutes(10),
                    ]);

                return $mailer;
            });

        app(\App\Services\RentalNotificationOutboxProcessor::class)
            ->processVendorDeliveryById($deliveryId);

        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $deliveryId)
            ->first();
        $this->assertSame('sending', $delivery->email_status);
        $this->assertSame($newOwner, $delivery->email_lease_owner);
        $this->assertNotNull($delivery->email_lease_expires_at);
        $this->assertNull($delivery->email_smtp_started_at);
    }

    public function test_delinquency_starts_after_the_seventh_grace_day_and_duplicate_runs_create_one_case(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 200],
            ['due_date' => '2026-12-04', 'amount_due' => 600, 'amount_paid' => 0],
            ['due_date' => '2026-12-02', 'amount_due' => 700, 'amount_paid' => 700],
            [
                'due_date' => '2026-12-01',
                'amount_due' => 800,
                'amount_paid' => 0,
                'contract_status' => 'Requirements Submitted',
            ],
        ]);

        Artisan::call('rental:send-payment-notifications');
        $this->assertSame(0, DB::table('delinquency_cases')->count());
        $graceBoundaryInstallmentId = (int) DB::table('installment_schedule_items')
            ->whereDate('due_date', '2026-12-03')
            ->value('installment_id');
        $graceBoundaryPayload = DB::table('rental_notification_deliveries')
            ->where('installment_id', $graceBoundaryInstallmentId)
            ->where('event_type', 'overdue')
            ->value('payload');
        $this->assertStringContainsString(
            'A 7-day grace period applies through Dec 10, 2026.',
            json_decode($graceBoundaryPayload, true)['message']
        );

        Carbon::setTestNow('2026-12-11 08:00:00');
        Artisan::call('rental:send-payment-notifications');
        Artisan::call('rental:send-payment-notifications');

        $case = DB::table('delinquency_cases')->sole();
        $this->assertStringStartsWith('2026-12-03', $case->original_due_date);
        $this->assertStringStartsWith('2026-12-10', $case->grace_period_expires_on);
        $this->assertSame(300.0, (float) $case->outstanding_balance_at_creation);
        $this->assertSame(300.0, (float) $case->current_outstanding_balance);
        $this->assertSame('Open', $case->case_status);
        $this->assertSame(1, (int) $case->assigned_admin_id);
        $this->assertSame(1, DB::table('delinquency_cases')->count());
        $this->assertSame(1, DB::table('rental_notification_deliveries')
            ->where('event_type', 'grace_expired')
            ->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->where('data->event_type', 'rental_payment.grace_expired')
            ->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_type', Administrator::class)
            ->where('data->event_type', 'rental_delinquency.case_opened')
            ->count());
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'system',
            'action' => 'delinquency_case_created',
            'affected_record_id' => (string) $case->case_id,
        ]);
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            fn (RentalPaymentNotificationMail $mail): bool => $mail->hasTo('verified.vendor@example.test')
        );
    }

    public function test_automatic_delinquency_processing_never_adds_late_penalties(): void
    {
        Mail::fake();
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 125],
        ]);
        $reservationId = (int) DB::table('reservation')
            ->where('vendor_id', $vendorId)
            ->value('reservation_id');
        $installmentBefore = DB::table('installment_schedule_items as item')
            ->join(
                'installment_schedule as schedule',
                'schedule.schedule_id',
                '=',
                'item.schedule_id'
            )
            ->where('schedule.reservation_id', $reservationId)
            ->sole();
        $amountDueBefore = (float) $installmentBefore->amount_due;
        $amountPaidBefore = (float) $installmentBefore->amount_paid;
        $principalOutstanding = max(
            0,
            round($amountDueBefore - $amountPaidBefore, 2)
        );
        $additionalChargesBefore = DB::table('additional_rental_charges')
            ->where('reservation_id', $reservationId)
            ->count();

        $this->assertSame(500.0, $amountDueBefore);
        $this->assertSame(125.0, $amountPaidBefore);
        $this->assertSame(0, $additionalChargesBefore);
        $this->assertSame(
            0,
            DB::table('delinquency_cases')
                ->where('installment_id', $installmentBefore->installment_id)
                ->count()
        );

        Carbon::setTestNow('2026-12-11 08:00:00');
        Artisan::call('rental:send-payment-notifications');
        Artisan::call('rental:send-payment-notifications');

        $installmentAfter = DB::table('installment_schedule_items as item')
            ->join(
                'installment_schedule as schedule',
                'schedule.schedule_id',
                '=',
                'item.schedule_id'
            )
            ->where('schedule.reservation_id', $reservationId)
            ->sole();
        $this->assertSame($amountDueBefore, (float) $installmentAfter->amount_due);
        $this->assertSame($amountPaidBefore, (float) $installmentAfter->amount_paid);
        $installmentModel = \App\Models\InstallmentScheduleItem::query()
            ->findOrFail((int) $installmentAfter->installment_id);
        $this->assertSame($principalOutstanding, $installmentModel->outstanding_balance);

        $case = DB::table('delinquency_cases')
            ->where('installment_id', $installmentAfter->installment_id)
            ->sole();
        $this->assertSame('Open', $case->case_status);
        $this->assertSame(
            $principalOutstanding,
            (float) $case->outstanding_balance_at_creation
        );
        $this->assertSame(
            $principalOutstanding,
            (float) $case->current_outstanding_balance
        );
        $this->assertSame(
            1,
            DB::table('delinquency_cases')
                ->where('installment_id', $installmentAfter->installment_id)
                ->count()
        );
        $this->assertSame(
            $additionalChargesBefore,
            DB::table('additional_rental_charges')
                ->where('reservation_id', $reservationId)
                ->count()
        );
    }

    public function test_long_outage_sends_accurate_overdue_and_grace_expiry_notices(): void
    {
        Mail::fake();
        DB::table('system_settings')->insert([
            ['setting_key' => 'organization_name', 'setting_value' => 'Calapan City Public Market'],
            ['setting_key' => 'office_address', 'setting_value' => 'Calapan City, Oriental Mindoro'],
            ['setting_key' => 'contact_email', 'setting_value' => ''],
            ['setting_key' => 'contact_number', 'setting_value' => ''],
        ]);
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-02', 'amount_due' => 500, 'amount_paid' => 125],
        ]);

        Artisan::call('rental:send-payment-notifications');
        Artisan::call('rental:send-payment-notifications');

        $notification = DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->where('data->event_type', 'rental_payment.grace_expired')
            ->sole();
        $message = json_decode($notification->data, true)['message'];
        $overdueNotification = DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->where('data->event_type', 'rental_payment.overdue')
            ->sole();
        $overdueMessage = json_decode($overdueNotification->data, true)['message'];

        $this->assertStringContainsString('appear in person at the Market Office', $message);
        $this->assertStringContainsString('Calapan City Public Market, Calapan City, Oriental Mindoro', $message);
        $this->assertStringContainsString('Original due date: Dec 02, 2026', $message);
        $this->assertStringContainsString('Grace period expired: Dec 09, 2026', $message);
        $this->assertStringContainsString('Current outstanding balance requiring administrative attention: PHP 375.00', $message);
        $this->assertStringContainsString('pay in person to authorized Market Staff', $message);
        $this->assertStringNotContainsString('Contact email', $message);
        $this->assertStringNotContainsString('Contact number', $message);
        $this->assertStringContainsString(
            'The 7-day grace period expired on Dec 09, 2026.',
            $overdueMessage
        );
        $this->assertStringNotContainsString('grace period applies through', $overdueMessage);
        $this->assertSame(
            ['reminder_7_days', 'due_date', 'overdue', 'grace_expired'],
            DB::table('rental_notification_deliveries')
                ->where('vendor_id', $vendorId)
                ->orderBy('id')
                ->pluck('event_type')
                ->all()
        );
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_id', $vendorId)
            ->where('data->event_type', 'rental_payment.grace_expired')
            ->count());
        $this->assertSame(1, DB::table('rental_notification_deliveries')
            ->where('event_type', 'grace_expired')
            ->count());
        $this->assertSame(1, DB::table('rental_notification_deliveries')
            ->where('event_type', 'overdue')
            ->count());
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            function (RentalPaymentNotificationMail $mail): bool {
                if ($mail->mailTitle !== 'Rental grace period expired') {
                    return false;
                }

                $mail->assertHasSubject('Rental grace period expired');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $this->assertStringContainsString('Original due date: Dec 02, 2026', $mail->mailMessage);
                $this->assertStringContainsString('Grace period expired: Dec 09, 2026', $mail->mailMessage);
                $this->assertStringContainsString(
                    'Current outstanding balance requiring administrative attention: PHP 375.00',
                    $mail->mailMessage
                );
                $this->assertStringContainsString(
                    'appear in person at the Market Office at Calapan City Public Market, Calapan City, Oriental Mindoro',
                    $mail->mailMessage
                );

                return $mail->hasTo('verified.vendor@example.test');
            }
        );
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            function (RentalPaymentNotificationMail $mail): bool {
                if ($mail->mailTitle !== 'Rental payment overdue') {
                    return false;
                }

                $this->assertStringContainsString(
                    'The 7-day grace period expired on Dec 09, 2026.',
                    $mail->mailMessage
                );
                $this->assertStringNotContainsString(
                    'grace period applies through',
                    $mail->mailMessage
                );

                return $mail->hasTo('verified.vendor@example.test');
            }
        );
        Mail::assertSent(RentalPaymentNotificationMail::class, 4);
    }

    public function test_market_admin_can_review_update_and_audit_a_delinquency_case(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');
        $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 100],
        ]);

        Artisan::call('rental:send-payment-notifications');
        $caseId = (int) DB::table('delinquency_cases')->value('case_id');

        $this->get(route('admin.delinquency-cases.index'))
            ->assertRedirect(route('admin.login'));

        $delinquencyIndex = $this->withSession(['admin_id' => 1])
            ->get(route('admin.delinquency-cases.index'))
            ->assertOk()
            ->assertSeeText('DLQ-'.str_pad((string) $caseId, 6, '0', STR_PAD_LEFT));

        $this->assertMatchesRegularExpression(
            '/<details class="portal-nav-group"[^>]*\bopen\b[^>]*>/',
            $delinquencyIndex->getContent()
        );

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.delinquency-cases.show', $caseId))
            ->assertOk()
            ->assertSeeText('Grace period expires')
            ->assertSeeText('Investigation remarks');

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.delinquency-cases.update', $caseId), [
                'case_status' => 'Under Investigation',
                'assigned_admin_id' => 2,
                'investigation_remark' => 'Vendor contacted for follow-up.',
            ])
            ->assertRedirect(route('admin.delinquency-cases.show', $caseId));

        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $caseId,
            'case_status' => 'Under Investigation',
            'assigned_admin_id' => 2,
        ]);
        $this->assertStringContainsString(
            'Vendor contacted for follow-up.',
            (string) DB::table('delinquency_cases')
                ->where('case_id', $caseId)
                ->value('investigation_remarks')
        );
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'action' => 'delinquency_status_changed',
            'affected_record_id' => (string) $caseId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'action' => 'delinquency_assignment_changed',
            'affected_record_id' => (string) $caseId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'action' => 'delinquency_investigation_note_added',
            'affected_record_id' => (string) $caseId,
        ]);
    }

    public function test_market_staff_can_endorse_only_assigned_cases_and_duplicate_endorsement_is_prevented(): void
    {
        Mail::fake();
        config(['notifications.admin_email_recipients' => ['admin@example.test']]);
        Carbon::setTestNow('2026-12-11 08:00:00');
        $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 100],
        ], 4);
        $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 700, 'amount_paid' => 0],
        ], 5, 'second');

        Artisan::call('rental:send-payment-notifications');
        $cases = DB::table('delinquency_cases')->orderBy('case_id')->get();
        $assignedCaseId = (int) $cases[0]->case_id;
        $unrelatedCaseId = (int) $cases[1]->case_id;
        $caseCode = 'DLQ-'.str_pad((string) $assignedCaseId, 6, '0', STR_PAD_LEFT);

        $this->withSession(['market_staff_id' => 4])
            ->get(route('market-staff.delinquency-cases.index'))
            ->assertOk()
            ->assertSeeText($caseCode)
            ->assertDontSeeText('DLQ-'.str_pad((string) $unrelatedCaseId, 6, '0', STR_PAD_LEFT));

        $this->withSession(['market_staff_id' => 4])
            ->get(route('market-staff.delinquency-cases.show', $unrelatedCaseId))
            ->assertNotFound();

        $endorseUrl = route('market-staff.delinquency-cases.endorse', $assignedCaseId);
        $this->withSession(['market_staff_id' => 4])
            ->post($endorseUrl, ['remarks' => '   '])
            ->assertSessionHasErrors('remarks');

        $this->withSession(['market_staff_id' => 4])
            ->post(route('market-staff.delinquency-cases.endorse', $unrelatedCaseId), [
                'remarks' => 'Not authorized for this case.',
            ])
            ->assertNotFound();

        $this->withSession(['market_staff_id' => 4])
            ->post($endorseUrl, ['remarks' => 'Vendor contacted; payment remains overdue.'])
            ->assertRedirect(route('market-staff.delinquency-cases.show', $assignedCaseId))
            ->assertSessionHas('success');

        $this->withSession(['market_staff_id' => 4])
            ->get(route('market-staff.delinquency-cases.show', $assignedCaseId))
            ->assertOk()
            ->assertSeeText('Endorsement status')
            ->assertSeeText('Endorsed to Market Admin')
            ->assertSeeText('Vendor contacted; payment remains overdue.');

        $case = DB::table('delinquency_cases')->where('case_id', $assignedCaseId)->first();
        $this->assertSame('Open', $case->case_status);
        $this->assertSame(400.0, (float) $case->current_outstanding_balance);
        $this->assertSame(500.0, (float) DB::table('installment_schedule_items')
            ->where('installment_id', $case->installment_id)
            ->value('amount_due'));
        $this->assertSame(0, DB::table('additional_rental_charges')
            ->where('reservation_id', $case->reservation_id)
            ->count());
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'market_staff',
            'actor_id' => 4,
            'actor_name' => 'Ari Staff',
            'action' => 'delinquency_case_endorsed',
            'affected_record_id' => (string) $assignedCaseId,
        ]);
        $endorsement = DB::table('audit_logs')
            ->where('action', 'delinquency_case_endorsed')
            ->where('affected_record_id', (string) $assignedCaseId)
            ->sole();
        $this->assertStringContainsString('Vendor ID:', $endorsement->description);
        $this->assertStringContainsString('Reservation ID:', $endorsement->description);
        $this->assertStringContainsString('PHP 400.00', $endorsement->description);
        $this->assertStringContainsString('Vendor contacted; payment remains overdue.', $endorsement->description);
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_type', Administrator::class)
            ->where('notifiable_id', 1)
            ->where('data->event_type', 'rental_delinquency.case_endorsed')
            ->count());
        Mail::assertSent(
            AdminEventNotificationMail::class,
            function (AdminEventNotificationMail $mail) use ($caseCode): bool {
                $this->assertTrue($mail->hasTo('admin@example.test'));
                $mail->assertHasSubject('Delinquency case endorsed for review');
                $this->assertStringContainsString($caseCode, $mail->notificationMessage);
                $this->assertStringContainsString('Vera Vendor', $mail->notificationMessage);
                $this->assertStringContainsString('PHP 400.00', $mail->notificationMessage);
                $this->assertStringNotContainsString('Vendor ID:', $mail->notificationMessage);

                return true;
            }
        );

        $this->withSession(['market_staff_id' => 4])
            ->post($endorseUrl, ['remarks' => 'Do not duplicate.'])
            ->assertSessionHasErrors('endorsement');

        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'delinquency_case_endorsed')
            ->where('affected_record_id', (string) $assignedCaseId)
            ->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_type', Administrator::class)
            ->where('notifiable_id', 1)
            ->where('data->event_type', 'rental_delinquency.case_endorsed')
            ->count());
        Mail::assertSent(AdminEventNotificationMail::class, 1);
    }

    public function test_admin_can_review_investigate_and_resolve_endorsed_cases(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');
        $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 100],
        ]);
        Artisan::call('rental:send-payment-notifications');
        $caseId = (int) DB::table('delinquency_cases')->value('case_id');
        $reservationId = (int) DB::table('delinquency_cases')
            ->where('case_id', $caseId)
            ->value('reservation_id');
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => 4,
            'admin_id' => 1,
            'payment_type' => 'Partial Payment',
            'amount' => 100,
            'payment_date' => '2026-12-10',
            'payment_status' => 'Paid',
            'official_receipt_no' => 'ENDORSED-HISTORY-001',
        ]);

        $this->withSession(['market_staff_id' => 4])
            ->post(route('market-staff.delinquency-cases.endorse', $caseId), [
                'remarks' => 'Further Admin investigation requested.',
            ])
            ->assertSessionHas('success');

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.delinquency-cases.show', $caseId))
            ->assertOk()
            ->assertSeeText('Endorsement history')
            ->assertSeeText('Further Admin investigation requested.')
            ->assertSeeText('Reservation payment history')
            ->assertSeeText('ENDORSED-HISTORY-001');

        $this->withSession(['market_staff_id' => 4, 'admin_id' => null])
            ->patch(route('admin.delinquency-cases.update', $caseId), [
                'case_status' => 'Resolved',
                'investigation_remark' => 'Unauthorized status change.',
            ])
            ->assertRedirect(route('admin.login'));

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.delinquency-cases.update', $caseId), [
                'case_status' => 'Under Investigation',
                'assigned_admin_id' => 1,
                'investigation_remark' => 'Vendor contacted; payment plan reviewed.',
            ])
            ->assertRedirect(route('admin.delinquency-cases.show', $caseId));

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.delinquency-cases.update', $caseId), [
                'case_status' => 'Resolved',
                'assigned_admin_id' => 1,
                'investigation_remark' => 'Investigation completed.',
            ])
            ->assertRedirect(route('admin.delinquency-cases.show', $caseId));

        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $caseId,
            'case_status' => 'Resolved',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'action' => 'delinquency_status_changed',
            'affected_record_id' => (string) $caseId,
        ]);

        $this->withSession(['market_staff_id' => 4])
            ->post(route('market-staff.delinquency-cases.endorse', $caseId), [
                'remarks' => 'Resolved cases are not eligible.',
            ])
            ->assertSessionHasErrors('endorsement');
    }

    public function test_partial_payment_keeps_case_open_and_full_settlement_resolves_it(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');
        $this->createVendorWithInstallments([
            ['due_date' => '2026-12-03', 'amount_due' => 500, 'amount_paid' => 100],
        ]);
        Artisan::call('rental:send-payment-notifications');
        $installmentId = (int) DB::table('delinquency_cases')->value('installment_id');
        $caseId = (int) DB::table('delinquency_cases')->value('case_id');
        $this->withSession(['market_staff_id' => 4])
            ->post(route('market-staff.delinquency-cases.endorse', $caseId), [
                'remarks' => 'Endorsing while a partial balance remains.',
            ])
            ->assertSessionHas('success');

        $paymentId = (int) DB::table('payment')->insertGetId([
            'reservation_id' => 1,
            'staff_id' => 4,
            'admin_id' => 1,
            'payment_type' => 'Cash',
            'amount' => 100,
            'payment_date' => '2026-12-11',
            'payment_status' => 'Paid',
            'official_receipt_no' => 'TEST-001',
        ]);
        DB::table('installment_schedule_items')
            ->where('installment_id', $installmentId)
            ->update(['amount_paid' => 200]);
        $request = Request::create('/');
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put('admin_id', 1);
        app(DelinquencyCaseService::class)
            ->recordPaymentUpdatesAfterCommit(
                [[
                    'installment_id' => $installmentId,
                    'amount_applied' => 100,
                ]],
                Payment::query()->findOrFail($paymentId),
                $request
            );

        $case = DB::table('delinquency_cases')->sole();
        $this->assertSame(300.0, (float) $case->current_outstanding_balance);
        $this->assertSame('Open', $case->case_status);
        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'delinquency_case_endorsed')
            ->where('affected_record_id', (string) $case->case_id)
            ->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delinquency_payment_update',
            'affected_record_id' => (string) $case->case_id,
        ]);

        DB::table('installment_schedule_items')
            ->where('installment_id', $installmentId)
            ->update(['amount_paid' => 500]);
        $fullSettlementId = (int) DB::table('payment')->insertGetId([
            'reservation_id' => 1,
            'staff_id' => 4,
            'admin_id' => 1,
            'payment_type' => 'Installment Payment',
            'amount' => 300,
            'payment_date' => '2026-12-11',
            'payment_status' => 'Paid',
            'official_receipt_no' => 'TEST-002',
        ]);
        app(DelinquencyCaseService::class)
            ->recordPaymentUpdatesAfterCommit(
                [[
                    'installment_id' => $installmentId,
                    'amount_applied' => 300,
                ]],
                Payment::query()->findOrFail($fullSettlementId),
                $request
            );

        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $case->case_id,
            'current_outstanding_balance' => 0,
            'case_status' => 'Resolved',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delinquency_resolved_by_payment',
            'affected_record_id' => (string) $case->case_id,
        ]);
    }

    public function test_retry_isolates_each_delivery_logs_safe_context_and_keeps_later_success(): void
    {
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2027-01-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $failedDeliveryId = $this->insertPendingVendorDelivery(
            $vendorId,
            'payment:retry-failure:recorded'
        );
        $successfulDeliveryId = $this->insertPendingVendorDelivery(
            $vendorId,
            'payment:retry-success:recorded'
        );
        DB::table('rental_notification_deliveries')
            ->whereIn('id', [$failedDeliveryId, $successfulDeliveryId])
            ->update(['in_system_sent_at' => now()]);

        $processor = Mockery::mock(RentalNotificationOutboxProcessor::class);
        $processor->shouldReceive('processVendorDeliveryById')
            ->once()
            ->with($failedDeliveryId)
            ->andThrow(new \RuntimeException(
                'SMTP token=retry-secret failed for private.user@example.test'
            ));
        $processor->shouldReceive('processVendorDeliveryById')
            ->once()
            ->with($successfulDeliveryId)
            ->andReturn([
                'processed' => 1,
                'sent' => 1,
                'failed' => 0,
                'unconfirmed' => 0,
                'recovered' => 0,
            ]);
        app()->instance(RentalNotificationOutboxProcessor::class, $processor);

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($failedDeliveryId): bool {
                $this->assertSame(
                    'Rental payment notification retry failed for one delivery.',
                    $message
                );
                $this->assertSame($failedDeliveryId, $context['delivery_id']);
                $this->assertSame('payment:retry-failure:recorded', $context['event_key']);
                $this->assertSame('retry_pending_delivery_channels', $context['operation']);
                $this->assertSame(\RuntimeException::class, $context['exception_class']);
                $this->assertStringContainsString('token=[redacted]', $context['exception_message']);
                $this->assertStringNotContainsString('retry-secret', $context['exception_message']);
                $this->assertStringNotContainsString(
                    'private.user@example.test',
                    $context['exception_message']
                );

                return true;
            });

        $stats = app(\App\Services\RentalPaymentNotificationService::class)
            ->processScheduledNotifications();

        $this->assertSame(1, $stats['failures']);
        $this->assertSame(1, $stats['emails_sent']);
    }

    public function test_retry_exceptions_do_not_reset_sending_or_unconfirmed_delivery_state(): void
    {
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2027-01-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $sendingId = $this->insertPendingVendorDelivery($vendorId, 'test:sending:recorded');
        $unconfirmedId = $this->insertPendingVendorDelivery($vendorId, 'test:unconfirmed:recorded');
        DB::table('rental_notification_deliveries')
            ->where('id', $sendingId)
            ->update([
                'email_status' => 'sending',
                'email_attempts' => 3,
                'email_last_attempt_at' => now()->subMinutes(2),
                'email_lease_owner' => 'active-lease-owner',
                'email_lease_expires_at' => now()->addMinutes(3),
                'email_smtp_started_at' => now()->subMinute(),
                'email_last_error' => null,
                'in_system_sent_at' => now(),
            ]);
        DB::table('rental_notification_deliveries')
            ->where('id', $unconfirmedId)
            ->update([
                'email_status' => 'unconfirmed',
                'email_attempts' => 2,
                'email_last_attempt_at' => now()->subMinutes(5),
                'email_lease_owner' => null,
                'email_lease_expires_at' => null,
                'email_smtp_started_at' => now()->subMinutes(4),
                'email_last_error' => 'SMTP outcome unknown: RuntimeException',
                'in_system_sent_at' => now(),
            ]);
        $before = DB::table('rental_notification_deliveries')
            ->whereIn('id', [$sendingId, $unconfirmedId])
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $processor = Mockery::mock(RentalNotificationOutboxProcessor::class);
        $processor->shouldReceive('processVendorDeliveryById')
            ->twice()
            ->andThrow(new \RuntimeException('Unexpected processor failure.'));
        app()->instance(RentalNotificationOutboxProcessor::class, $processor);
        Log::shouldReceive('error')->twice();

        $stats = app(\App\Services\RentalPaymentNotificationService::class)
            ->processScheduledNotifications();

        $after = DB::table('rental_notification_deliveries')
            ->whereIn('id', [$sendingId, $unconfirmedId])
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        foreach ([$sendingId, $unconfirmedId] as $deliveryId) {
            foreach ([
                'email_status',
                'email_attempts',
                'email_last_attempt_at',
                'email_lease_owner',
                'email_lease_expires_at',
                'email_smtp_started_at',
                'email_last_error',
            ] as $field) {
                $this->assertSame(
                    $before[$deliveryId]->{$field},
                    $after[$deliveryId]->{$field}
                );
            }
        }

        $this->assertSame('sending', $after[$sendingId]->email_status);
        $this->assertSame('unconfirmed', $after[$unconfirmedId]->email_status);
        $this->assertSame(2, $stats['failures']);
    }

    public function test_retry_query_exception_propagates_instead_of_being_counted_as_delivery_failure(): void
    {
        Schema::drop('rental_notification_deliveries');

        $this->expectException(\Illuminate\Database\QueryException::class);

        app(\App\Services\RentalPaymentNotificationService::class)
            ->processScheduledNotifications();
    }

    public function test_scheduled_reminder_evaluation_continues_after_an_existing_retry_fails(): void
    {
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $existingDeliveryId = $this->insertPendingVendorDelivery(
            $vendorId,
            'payment:existing-retry:recorded'
        );
        DB::table('rental_notification_deliveries')
            ->where('id', $existingDeliveryId)
            ->update(['in_system_sent_at' => now()]);

        $processedDeliveryIds = [];
        $processor = Mockery::mock(RentalNotificationOutboxProcessor::class);
        $processor->shouldReceive('processVendorDeliveryById')
            ->twice()
            ->andReturnUsing(function (int $deliveryId) use (
                $existingDeliveryId,
                &$processedDeliveryIds
            ): array {
                $processedDeliveryIds[] = $deliveryId;

                if ($deliveryId === $existingDeliveryId) {
                    throw new \RuntimeException('Existing delivery claim failed.');
                }

                return [
                    'processed' => 0,
                    'sent' => 0,
                    'failed' => 0,
                    'unconfirmed' => 0,
                    'recovered' => 0,
                ];
            });
        app()->instance(RentalNotificationOutboxProcessor::class, $processor);
        Log::shouldReceive('error')->once();

        $stats = app(\App\Services\RentalPaymentNotificationService::class)
            ->processScheduledNotifications();

        $this->assertSame(1, $stats['evaluated']);
        $this->assertSame(1, $stats['events']);
        $this->assertSame(1, $stats['failures']);
        $this->assertCount(2, $processedDeliveryIds);
        $this->assertSame($existingDeliveryId, $processedDeliveryIds[0]);
        $this->assertNotSame($existingDeliveryId, $processedDeliveryIds[1]);
        $this->assertDatabaseHas('rental_notification_deliveries', [
            'event_key' => 'installment:1:reminder_7_days',
            'event_type' => 'reminder_7_days',
        ]);
    }

    public function test_active_admin_can_list_and_view_typed_delivery_records_without_payload_data(): void
    {
        [$vendorDeliveryId, $adminDeliveryId] = $this->createUnconfirmedDeliveryPair();
        $vendorId = (int) DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->value('vendor_id');
        $sentDeliveryId = $this->insertPendingVendorDelivery(
            $vendorId,
            'payment:non-default-status:recorded'
        );
        DB::table('rental_notification_deliveries')
            ->where('id', $sentDeliveryId)
            ->update(['email_status' => 'sent']);

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.rental-email-deliveries.index'))
            ->assertOk()
            ->assertSeeText('Unconfirmed')
            ->assertSeeText('Vendor')
            ->assertSeeText('Admin')
            ->assertSeeText('s***@example.test')
            ->assertSeeText('o***@example.test')
            ->assertDontSee('stale.vendor@example.test')
            ->assertDontSee('payment:non-default-status:recorded')
            ->assertDontSee('internal-payload-secret');

        $this->assertSame($vendorDeliveryId, $adminDeliveryId);
        $this->withSession(['admin_id' => 1])
            ->get(route('admin.rental-email-deliveries.show', ['vendor', $vendorDeliveryId]))
            ->assertOk()
            ->assertSeeText('Vendor delivery')
            ->assertSeeText('stale.vendor@example.test')
            ->assertSeeText('rental_notification_deliveries')
            ->assertDontSee('internal-payload-secret');

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.rental-email-deliveries.show', ['admin', $adminDeliveryId]))
            ->assertOk()
            ->assertSeeText('Admin delivery')
            ->assertSeeText('office@example.test')
            ->assertSeeText('rental_admin_email_deliveries')
            ->assertDontSee('stale.vendor@example.test')
            ->assertDontSee('internal-payload-secret');
    }

    public function test_inactive_and_unauthenticated_accounts_cannot_access_delivery_screens(): void
    {
        [$vendorDeliveryId] = $this->createUnconfirmedDeliveryPair();
        $reviewUrl = route('admin.rental-email-deliveries.review', ['vendor', $vendorDeliveryId]);
        $resendUrl = route('super-admin.rental-email-deliveries.resend', ['vendor', $vendorDeliveryId]);

        $this->get(route('admin.rental-email-deliveries.index'))
            ->assertRedirect(route('admin.login'));
        $this->post($reviewUrl, ['reason' => 'Unauthenticated review attempt.'])
            ->assertRedirect(route('admin.login'));

        DB::table('administrator')->where('admin_id', 2)->update(['is_active' => false]);
        $this->withSession(['admin_id' => 2])
            ->get(route('admin.rental-email-deliveries.index'))
            ->assertRedirect(route('admin.login'));
        $this->withSession(['admin_id' => 2])
            ->post($reviewUrl, ['reason' => 'Inactive review attempt.'])
            ->assertRedirect(route('admin.login'));

        $this->get(route('super-admin.rental-email-deliveries.index'))
            ->assertRedirect(route('super-admin.login'));
        $this->post($resendUrl, [
            'reason' => 'Unauthenticated resend attempt.',
            'confirm_duplicate_risk' => '1',
        ])->assertRedirect(route('super-admin.login'));

        DB::table('super_admins')->where('super_admin_id', 1)->update(['is_active' => false]);
        $this->withSession(['super_admin_id' => 1])
            ->get(route('super-admin.rental-email-deliveries.index'))
            ->assertRedirect(route('super-admin.login'));
        $this->withSession(['super_admin_id' => 1])
            ->post($resendUrl, [
                'reason' => 'Inactive resend attempt.',
                'confirm_duplicate_risk' => '1',
            ])
            ->assertRedirect(route('super-admin.login'));
    }

    public function test_mark_reviewed_preserves_delivery_state_and_appends_each_review_to_audit(): void
    {
        [$vendorDeliveryId] = $this->createUnconfirmedDeliveryPair();
        $before = DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->first();

        $this->withSession(['admin_id' => 1])
            ->post(
                route('admin.rental-email-deliveries.review', ['vendor', $vendorDeliveryId]),
                ['reason' => 'Checked with the Vendor by phone.']
            )
            ->assertRedirect(route('admin.rental-email-deliveries.show', ['vendor', $vendorDeliveryId]))
            ->assertSessionHas('success');

        $after = DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->first();

        foreach ([
            'email_status',
            'email_recipient',
            'email_attempts',
            'email_last_attempt_at',
            'email_lease_owner',
            'email_lease_expires_at',
            'email_smtp_started_at',
            'email_last_error',
        ] as $field) {
            $this->assertSame($before->{$field}, $after->{$field}, "Unexpected change to {$field}.");
        }

        $audit = DB::table('audit_logs')
            ->where('action', 'rental_email_delivery_reviewed')
            ->sole();
        $details = json_decode($audit->description, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('admin', $audit->actor_type);
        $this->assertSame(1, (int) $audit->actor_id);
        $this->assertSame('vendor', $details['source_category']);
        $this->assertSame('rental_notification_deliveries', $details['source_table']);
        $this->assertSame($vendorDeliveryId, $details['delivery_id']);
        $this->assertSame('Checked with the Vendor by phone.', $details['reason']);
        $this->assertSame('unconfirmed', $details['original_delivery']['status']);
        $this->assertSame('stale.vendor@example.test', $details['original_delivery']['recipient_snapshot']);

        $this->withSession(['admin_id' => 1])
            ->post(
                route('admin.rental-email-deliveries.review', ['vendor', $vendorDeliveryId]),
                ['reason' => 'Second review after a follow-up call.']
            )
            ->assertSessionHas('success');

        $this->assertSame(2, DB::table('audit_logs')
            ->where('action', 'rental_email_delivery_reviewed')
            ->count());
        $this->assertSame('unconfirmed', $after->email_status);
    }

    public function test_only_super_admin_can_authorize_resend_and_required_fields_are_enforced(): void
    {
        [$vendorDeliveryId] = $this->createUnconfirmedDeliveryPair();
        $resendUrl = route('super-admin.rental-email-deliveries.resend', ['vendor', $vendorDeliveryId]);

        $this->withSession(['admin_id' => 1])
            ->post($resendUrl, [
                'reason' => 'A Market Admin must not authorize this.',
                'confirm_duplicate_risk' => '1',
            ])
            ->assertRedirect(route('super-admin.login'));

        $this->withSession(['super_admin_id' => 1])
            ->post($resendUrl, [
                'confirm_duplicate_risk' => '1',
            ])
            ->assertSessionHasErrors('reason');

        $this->withSession(['super_admin_id' => 1])
            ->post($resendUrl, [
                'reason' => 'The Vendor requested a deliberate resend.',
            ])
            ->assertSessionHasErrors('confirm_duplicate_risk');

        $this->assertSame('unconfirmed', DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->value('email_status'));
        $this->assertSame(0, DB::table('audit_logs')
            ->where('action', 'rental_email_delivery_resend_authorized')
            ->count());
    }

    public function test_super_admin_resend_requeues_same_rows_preserves_history_and_rejects_repeated_authorization(): void
    {
        Mail::fake();
        [$vendorDeliveryId, $adminDeliveryId, $paymentId] = $this->createUnconfirmedDeliveryPair();
        $vendorBefore = DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->first();
        $adminBefore = DB::table('rental_admin_email_deliveries')
            ->where('id', $adminDeliveryId)
            ->first();
        $paymentBefore = DB::table('payment')->where('payment_id', $paymentId)->first();

        $vendorUrl = route('super-admin.rental-email-deliveries.resend', ['vendor', $vendorDeliveryId]);
        $this->withSession(['super_admin_id' => 1])
            ->get(route('super-admin.rental-email-deliveries.show', ['vendor', $vendorDeliveryId]))
            ->assertOk()
            ->assertSeeText('may produce a duplicate')
            ->assertSeeText('Authorize deliberate resend');

        $this->withSession(['super_admin_id' => 1])
            ->post($vendorUrl, [
                'reason' => 'The Vendor confirmed they did not receive the message.',
                'confirm_duplicate_risk' => '1',
            ])
            ->assertRedirect(route('super-admin.rental-email-deliveries.show', ['vendor', $vendorDeliveryId]))
            ->assertSessionHas('success');

        $vendorAfter = DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->first();
        $this->assertSame('pending', $vendorAfter->email_status);
        $this->assertSame($vendorBefore->event_key, $vendorAfter->event_key);
        $this->assertSame($vendorBefore->payload, $vendorAfter->payload);
        $this->assertSame($vendorBefore->email_attempts, $vendorAfter->email_attempts);
        $this->assertSame($vendorBefore->email_recipient, $vendorAfter->email_recipient);
        $this->assertSame($vendorBefore->email_last_error, $vendorAfter->email_last_error);
        $this->assertNull($vendorAfter->email_last_attempt_at);
        $this->assertNull($vendorAfter->email_lease_owner);
        $this->assertNull($vendorAfter->email_lease_expires_at);
        $this->assertNull($vendorAfter->email_smtp_started_at);

        $this->withSession(['super_admin_id' => 1])
            ->post($vendorUrl, [
                'reason' => 'This second authorization must be rejected.',
                'confirm_duplicate_risk' => '1',
            ])
            ->assertSessionHasErrors('delivery');

        $this->withSession(['super_admin_id' => 1])
            ->post(
                route('super-admin.rental-email-deliveries.resend', ['admin', $adminDeliveryId]),
                [
                    'reason' => 'The Admin recipient requests deliberate resend.',
                    'confirm_duplicate_risk' => '1',
                ]
            )
            ->assertSessionHas('success');

        $adminAfter = DB::table('rental_admin_email_deliveries')
            ->where('id', $adminDeliveryId)
            ->first();
        $this->assertSame('pending', $adminAfter->email_status);
        $this->assertSame($adminBefore->event_key, $adminAfter->event_key);
        $this->assertSame($adminBefore->payload, $adminAfter->payload);
        $this->assertSame($adminBefore->email_attempts, $adminAfter->email_attempts);
        $this->assertSame($adminBefore->recipient_email, $adminAfter->recipient_email);
        $this->assertSame($adminBefore->email_last_error, $adminAfter->email_last_error);
        $this->assertSame(
            (array) $paymentBefore,
            (array) DB::table('payment')->where('payment_id', $paymentId)->first()
        );
        $this->assertSame(1, DB::table('payment')->count());
        $this->assertSame(1, DB::table('rental_notification_deliveries')
            ->where('event_key', $vendorBefore->event_key)
            ->count());
        $this->assertSame(2, DB::table('audit_logs')
            ->where('action', 'rental_email_delivery_resend_authorized')
            ->count());
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'super_admin',
            'actor_id' => 1,
            'affected_record_id' => 'vendor:'.$vendorDeliveryId,
        ]);
        Mail::assertNothingSent();
    }

    public function test_live_lease_and_audit_failure_block_resend_without_changing_delivery_state(): void
    {
        [$vendorDeliveryId] = $this->createUnconfirmedDeliveryPair();
        DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->update([
                'email_lease_owner' => 'live-lease-owner',
                'email_lease_expires_at' => now()->addMinutes(5),
            ]);
        $resendUrl = route('super-admin.rental-email-deliveries.resend', ['vendor', $vendorDeliveryId]);

        $this->withSession(['super_admin_id' => 1])
            ->post($resendUrl, [
                'reason' => 'A live lease must prevent requeue.',
                'confirm_duplicate_risk' => '1',
            ])
            ->assertSessionHasErrors('delivery');

        $this->assertSame('unconfirmed', DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->value('email_status'));
        $this->assertSame(0, DB::table('audit_logs')
            ->where('action', 'rental_email_delivery_resend_authorized')
            ->count());

        DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->update([
                'email_lease_owner' => null,
                'email_lease_expires_at' => null,
            ]);

        AuditLog::creating(static function (): void {
            throw new \RuntimeException('Strict audit insertion failed.');
        });

        try {
            $this->withoutExceptionHandling()
                ->withSession(['super_admin_id' => 1])
                ->post($resendUrl, [
                    'reason' => 'The audit failure must abort resend.',
                    'confirm_duplicate_risk' => '1',
                ]);
            $this->fail('The failed strict audit insert should propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Strict audit insertion failed.', $exception->getMessage());
        } finally {
            AuditLog::flushEventListeners();
        }

        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->first();
        $this->assertSame('unconfirmed', $delivery->email_status);
        $this->assertSame(0, DB::table('audit_logs')
            ->where('action', 'rental_email_delivery_resend_authorized')
            ->count());
    }

    public function test_vendor_resend_waits_for_current_verified_email_and_processor_sends_to_that_address(): void
    {
        Mail::fake();
        [$vendorDeliveryId] = $this->createUnconfirmedDeliveryPair();
        $vendorId = (int) DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->value('vendor_id');
        DB::table('vendor_accounts')
            ->where('vendor_id', $vendorId)
            ->update([
                'email' => 'corrected.vendor@example.test',
                'email_verified_at' => null,
            ]);

        $this->withSession(['super_admin_id' => 1])
            ->post(
                route('super-admin.rental-email-deliveries.resend', ['vendor', $vendorDeliveryId]),
                [
                    'reason' => 'The Vendor requested a resend to their corrected verified address.',
                    'confirm_duplicate_risk' => '1',
                ]
            )
            ->assertSessionHas('success');

        Mail::assertNothingSent();
        app(RentalNotificationOutboxProcessor::class)->processBatch(2);
        Mail::assertNothingSent();
        $this->assertSame(2, (int) DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->value('email_attempts'));

        DB::table('vendor_accounts')
            ->where('vendor_id', $vendorId)
            ->update(['email_verified_at' => now()]);

        app(RentalNotificationOutboxProcessor::class)->processBatch(2);

        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            fn (RentalPaymentNotificationMail $mail): bool => $mail->hasTo('corrected.vendor@example.test')
        );
        $delivery = DB::table('rental_notification_deliveries')
            ->where('id', $vendorDeliveryId)
            ->first();
        $this->assertSame('sent', $delivery->email_status);
        $this->assertSame('corrected.vendor@example.test', $delivery->email_recipient);
        $this->assertSame(3, (int) $delivery->email_attempts);
    }

    private function createUnconfirmedDeliveryPair(): array
    {
        $vendorId = $this->createVendorWithInstallments([
            ['due_date' => '2026-12-17', 'amount_due' => 500, 'amount_paid' => 0],
        ]);
        $reservationId = (int) DB::table('reservation')
            ->where('vendor_id', $vendorId)
            ->value('reservation_id');
        $paymentId = $this->insertOutboxTestPayment($reservationId);

        $vendorDeliveryId = (int) DB::table('rental_notification_deliveries')->insertGetId([
            'event_key' => 'payment:'.$paymentId.':recorded',
            'vendor_id' => $vendorId,
            'installment_id' => null,
            'payment_id' => $paymentId,
            'event_type' => 'payment_recorded',
            'payload' => json_encode([
                'subject' => 'Payment recorded',
                'message' => 'A payment was recorded.',
                'sensitive_marker' => 'internal-payload-secret',
            ], JSON_THROW_ON_ERROR),
            'in_system_sent_at' => now(),
            'email_status' => 'unconfirmed',
            'email_recipient' => 'stale.vendor@example.test',
            'email_attempts' => 2,
            'email_last_attempt_at' => now()->subMinutes(20),
            'email_smtp_started_at' => now()->subMinutes(19),
            'email_last_error' => 'SMTP outcome unknown: RuntimeException',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $adminDeliveryId = (int) DB::table('rental_admin_email_deliveries')->insertGetId([
            'event_key' => 'payment:'.$paymentId.':fully-paid-admin:office',
            'payment_id' => $paymentId,
            'recipient_email' => 'office@example.test',
            'payload' => json_encode([
                'subject' => 'Payment fully settled',
                'message' => 'A rental payment was fully settled.',
                'sensitive_marker' => 'internal-payload-secret',
            ], JSON_THROW_ON_ERROR),
            'email_status' => 'unconfirmed',
            'email_attempts' => 4,
            'email_last_attempt_at' => now()->subMinutes(20),
            'email_smtp_started_at' => now()->subMinutes(19),
            'email_last_error' => 'SMTP outcome unknown: RuntimeException',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$vendorDeliveryId, $adminDeliveryId, $paymentId];
    }

    private function insertPendingVendorDelivery(int $vendorId, string $eventKey): int
    {
        return (int) DB::table('rental_notification_deliveries')->insertGetId([
            'event_key' => $eventKey,
            'vendor_id' => $vendorId,
            'installment_id' => null,
            'payment_id' => null,
            'event_type' => 'payment_recorded',
            'payload' => json_encode([
                'title' => 'Payment recorded',
                'message' => 'A payment was recorded.',
            ]),
            'email_status' => 'pending',
            'email_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createPendingScheduledReminder(int $vendorId): int
    {
        $processor = Mockery::mock(RentalNotificationOutboxProcessor::class);
        $processor->shouldReceive('processVendorDeliveryById')
            ->once()
            ->andReturn([
                'processed' => 0,
                'sent' => 0,
                'failed' => 0,
                'unconfirmed' => 0,
                'recovered' => 0,
            ]);
        app()->instance(RentalNotificationOutboxProcessor::class, $processor);
        app()->forgetInstance(\App\Services\RentalPaymentNotificationService::class);

        try {
            $stats = app(\App\Services\RentalPaymentNotificationService::class)
                ->processScheduledNotifications();
        } finally {
            app()->forgetInstance(\App\Services\RentalPaymentNotificationService::class);
            app()->forgetInstance(RentalNotificationOutboxProcessor::class);
        }

        $this->assertSame(1, $stats['events']);

        $deliveryId = DB::table('rental_notification_deliveries')
            ->where('vendor_id', $vendorId)
            ->where('event_type', 'reminder_7_days')
            ->value('id');
        $this->assertNotNull($deliveryId);

        return (int) $deliveryId;
    }

    private function createPendingGraceExpiredDelivery(int $vendorId): int
    {
        $reservationId = (int) DB::table('reservation')
            ->where('vendor_id', $vendorId)
            ->value('reservation_id');
        $scheduleId = (int) DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->value('schedule_id');
        $installmentId = (int) DB::table('installment_schedule_items')
            ->where('schedule_id', $scheduleId)
            ->value('installment_id');
        $caseId = (int) DB::table('delinquency_cases')->insertGetId([
            'vendor_id' => $vendorId,
            'reservation_id' => $reservationId,
            'installment_id' => $installmentId,
            'original_due_date' => '2026-12-03',
            'grace_period_expires_on' => '2026-12-10',
            'outstanding_balance_at_creation' => 400,
            'current_outstanding_balance' => 400,
            'case_status' => 'Open',
            'assigned_admin_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('rental_notification_deliveries')->insertGetId([
            'event_key' => "delinquency:{$caseId}:grace_expired",
            'vendor_id' => $vendorId,
            'installment_id' => $installmentId,
            'payment_id' => null,
            'event_type' => 'grace_expired',
            'payload' => json_encode([
                'category' => 'rental_payment.grace_expired',
                'title' => 'Rental grace period expired',
                'message' => 'The rental grace period expired.',
                'related_record_type' => 'delinquency_case',
                'related_record_id' => $caseId,
                'destination_route' => 'vendor.payments.index',
                'destination_parameters' => [],
                'display_reference' => 'DLQ-'.str_pad((string) $caseId, 6, '0', STR_PAD_LEFT),
            ], JSON_THROW_ON_ERROR),
            'email_status' => 'pending',
            'email_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertOutboxTestPayment(int $reservationId): int
    {
        return (int) DB::table('payment')->insertGetId([
            'reservation_id' => $reservationId,
            'staff_id' => 4,
            'admin_id' => 1,
            'payment_type' => 'Full Payment',
            'amount' => 500,
            'payment_date' => '2026-12-10',
            'payment_status' => 'Paid',
        ]);
    }

    private function insertPendingAdminDelivery(int $paymentId, string $eventKey): int
    {
        return (int) DB::table('rental_admin_email_deliveries')->insertGetId([
            'event_key' => $eventKey,
            'payment_id' => $paymentId,
            'recipient_email' => 'admin@example.test',
            'payload' => json_encode([
                'subject' => 'Payment fully settled',
                'message' => 'A rental payment was fully settled.',
                'action_label' => 'Review reservations',
                'action_url' => route('admin.reservations.index'),
            ]),
            'email_status' => 'pending',
            'email_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createVendorWithInstallments(
        array $installments,
        int $staffId = 4,
        string $emailSuffix = ''
    ): int
    {
        $vendorId = (int) DB::table('vendor')->insertGetId([
            'first_name' => 'Vera',
            'last_name' => 'Vendor',
            'email' => 'profile.email@example.test',
            'business_name' => 'Vera Market Store',
            'status' => 'Active',
        ]);
        $verifiedEmail = $emailSuffix === ''
            ? 'verified.vendor@example.test'
            : $emailSuffix.'.vendor@example.test';
        DB::table('vendor_accounts')->insert([
            'vendor_id' => $vendorId,
            'email' => $verifiedEmail,
            'password_hash' => 'not-used',
            'email_verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reservationId = (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'admin_id' => 1,
            'reservation_date' => '2026-01-01',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => 5000,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Finalized',
        ]);
        $stallId = (int) DB::table('stall')->insertGetId([
            'stall_number' => 'S-17',
            'stall_type' => 'Retail',
            'map_id' => 'M-17',
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $staffId,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'rental_months' => 12,
            'monthly_rental_rate' => 500,
            'rental_amount' => 5000,
        ]);
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 5000,
            'number_of_months' => 10,
            'monthly_amount' => 500,
            'first_due_date' => '2026-01-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($installments as $index => $installment) {
            $itemReservationId = $reservationId;

            if (isset($installment['contract_status'])) {
                $itemReservationId = (int) DB::table('reservation')->insertGetId([
                    'vendor_id' => $vendorId,
                    'staff_id' => 4,
                    'reservation_date' => '2026-01-01',
                    'start_date' => '2026-01-01',
                    'end_date' => '2026-12-31',
                    'total_amount' => $installment['amount_due'],
                    'reservation_status' => 'Confirmed',
                    'contract_finalization_status' => $installment['contract_status'],
                ]);
                $itemScheduleId = (int) DB::table('installment_schedule')->insertGetId([
                    'reservation_id' => $itemReservationId,
                    'total_amount' => $installment['amount_due'],
                    'number_of_months' => 1,
                    'monthly_amount' => $installment['amount_due'],
                    'first_due_date' => '2026-01-01',
                    'schedule_status' => 'Active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $itemScheduleId = $scheduleId;
            }

            DB::table('installment_schedule_items')->insert([
                'schedule_id' => $itemScheduleId,
                'installment_number' => $index + 1,
                'due_date' => $installment['due_date'],
                'amount_due' => $installment['amount_due'],
                'amount_paid' => $installment['amount_paid'],
                'installment_status' => 'Upcoming',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $vendorId;
    }
}
