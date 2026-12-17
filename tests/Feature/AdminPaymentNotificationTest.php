<?php

namespace Tests\Feature;

use App\Mail\AdminEventNotificationMail;
use App\Mail\RentalPaymentNotificationMail;
use App\Models\InstallmentScheduleItem;
use App\Models\Vendor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminPaymentNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.from.name' => 'StallSpace System']);

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status')->default('Active');
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('business_name');
            $table->string('email')->nullable();
            $table->string('status')->default('Active');
        });

        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->integer('vendor_id')->primary();
            $table->string('email');
            $table->timestamp('email_verified_at')->nullable();
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->string('stall_number');
            $table->string('stall_type');
            $table->boolean('is_archived')->default(false);
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->integer('admin_id')->nullable();
            $table->date('reservation_date');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->default(1);
            $table->decimal('total_amount', 10, 2);
            $table->string('reservation_status');
            $table->string('contract_finalization_status', 60)->nullable();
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

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->integer('staff_id');
            $table->integer('admin_id')->nullable();
            $table->integer('processed_by_staff_id')->nullable();
            $table->string('payment_type')->nullable();
            $table->decimal('amount', 10, 2);
            $table->date('payment_date');
            $table->string('payment_status')->default('Recorded');
            $table->string('official_receipt_no')->nullable()->unique();
            $table->uuid('submission_token')->nullable()->unique();
        });

        Schema::create('payment_receipt_sequence', function (Blueprint $table): void {
            $table->char('section_hash', 64);
            $table->text('section_combination');
            $table->unsignedSmallInteger('receipt_year');
            $table->unsignedTinyInteger('receipt_month');
            $table->unsignedInteger('last_number')->default(0);
            $table->primary(['section_hash', 'receipt_year', 'receipt_month']);
        });

        Schema::create('installment_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->integer('reservation_id')->unique();
            $table->decimal('total_amount', 12, 2);
            $table->unsignedSmallInteger('number_of_months');
            $table->decimal('monthly_amount', 12, 2);
            $table->date('first_due_date');
            $table->string('schedule_status')->default('Active');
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

        $auditMigration = require base_path(
            'database/migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditMigration->up();

        $notificationsMigration = require base_path(
            'database/migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationsMigration->up();

        $deliveryMigration = require base_path(
            'database/migrations/2026_12_11_100000_create_rental_notification_deliveries_table.php'
        );
        $deliveryMigration->up();

        $leaseMigration = require base_path(
            'database/migrations/2026_12_13_000001_add_email_attempt_leases_to_rental_notification_deliveries.php'
        );
        $leaseMigration->up();

        $adminEmailDeliveryMigration = require base_path(
            'database/migrations/2026_12_13_000002_create_rental_admin_email_deliveries_table.php'
        );
        $adminEmailDeliveryMigration->up();

        $delinquencyMigration = require base_path(
            'database/migrations/2026_12_11_110000_create_delinquency_cases_table.php'
        );
        $delinquencyMigration->up();

        $operationalStaffMigration = require base_path(
            'database/migrations/2026_12_16_000001_add_operational_staff_to_delinquency_cases.php'
        );
        $operationalStaffMigration->up();

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Payment',
            'last_name' => 'Administrator',
            'username' => 'payment-admin',
            'password_hash' => Hash::make('Password123!'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'delinquency_cases',
            'rental_admin_email_deliveries',
            'rental_notification_deliveries',
            'notifications',
            'audit_logs',
            'installment_schedule_items',
            'installment_schedule',
            'payment_receipt_sequence',
            'payment',
            'reservation_stall',
            'reservation',
            'stall',
            'vendor',
            'vendor_accounts',
            'market_staff',
            'administrator',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_recorded_payment_notifies_only_its_vendor_once_with_receipt_and_reservation_details(): void
    {
        Mail::fake();
        [$vendorId, $reservationId] = $this->createReservation('First');
        [$otherVendorId] = $this->createReservation('Other');
        $token = '8b90ac0a-8873-4f4e-aee4-94e3d281c2dc';

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $this->paymentData($token))
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $payment = DB::table('payment')->sole();
        $this->assertSame(500.0, (float) $payment->amount);
        $this->assertSame('GROUND-2026-12-0001', $payment->official_receipt_no);
        $this->assertSame(
            (int) DB::table('reservation')
                ->where('reservation_id', $reservationId)
                ->value('staff_id'),
            (int) $payment->staff_id
        );
        $this->assertSame(1, (int) $payment->admin_id);
        $this->assertNull($payment->processed_by_staff_id);

        $notification = Vendor::query()->findOrFail($vendorId)->notifications()->sole();
        $this->assertSame('payment.recorded', $notification->data['event_type']);
        $this->assertSame((int) $payment->payment_id, $notification->data['related_record_id']);
        $this->assertStringContainsString('First Vendor (First Market Stall)', $notification->data['message']);
        $this->assertStringContainsString('PHP 500.00', $notification->data['message']);
        $this->assertStringContainsString('2026-12-10', $notification->data['message']);
        $this->assertStringContainsString('GROUND-2026-12-0001', $notification->data['message']);
        $this->assertStringContainsString('RES-'.(1000 + $reservationId), $notification->data['message']);
        $this->assertStringContainsString('G-01', $notification->data['message']);
        $this->assertSame([
            'route' => 'vendor.payments.index',
            'parameters' => [],
        ], $notification->data['destination']);
        $payment = DB::table('payment')->sole();
        $vendorDelivery = DB::table('rental_notification_deliveries')
            ->where('event_key', "payment:{$payment->payment_id}:recorded")
            ->sole();
        $this->assertSame((int) $payment->payment_id, (int) $vendorDelivery->payment_id);
        $this->assertSame('sent', $vendorDelivery->email_status);
        Mail::assertSent(
            RentalPaymentNotificationMail::class,
            fn (RentalPaymentNotificationMail $mail): bool => $mail->hasTo('first@example.test')
                && $mail->mailTitle === 'Payment recorded'
        );

        $this->assertSame(
            0,
            Vendor::query()->findOrFail($otherVendorId)->notifications()->count()
        );

        DB::table('rental_notification_deliveries')
            ->where('event_key', "payment:{$payment->payment_id}:recorded")
            ->update([
                'email_status' => 'unconfirmed',
                'payload' => json_encode(['preserve' => 'existing payload']),
                'email_sent_at' => null,
            ]);

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $this->paymentData($token))
            ->assertSessionHas('success', 'This payment was already recorded. Receipt No: GROUND-2026-12-0001');

        $this->assertSame(1, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        $vendorDelivery = DB::table('rental_notification_deliveries')
            ->where('event_key', "payment:{$payment->payment_id}:recorded")
            ->first();
        $this->assertSame('unconfirmed', $vendorDelivery->email_status);
        $this->assertSame(['preserve' => 'existing payload'], json_decode($vendorDelivery->payload, true));
        Mail::assertSent(RentalPaymentNotificationMail::class, 1);
    }

    public function test_failed_payment_recording_does_not_notify_the_vendor(): void
    {
        [$vendorId, $reservationId] = $this->createReservation('Cancelled', status: 'Cancelled');

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $this->paymentData())
            ->assertSessionHasErrors('payment');

        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
    }

    public function test_admin_cannot_record_payment_for_reservation_with_archived_stall(): void
    {
        Mail::fake();
        [, $reservationId] = $this->createReservation('ArchivedStall');
        $installmentId = $this->createInstallmentForReservation($reservationId);
        $scheduleId = (int) DB::table('installment_schedule_items')
            ->where('installment_id', $installmentId)
            ->value('schedule_id');
        $stallId = (int) DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->value('stall_id');

        $initialPaymentCount = DB::table('payment')
            ->where('reservation_id', $reservationId)
            ->count();
        $initialReceiptSequenceState = DB::table('payment_receipt_sequence')
            ->orderBy('section_hash')
            ->orderBy('receipt_year')
            ->orderBy('receipt_month')
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
        $initialSchedules = DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->orderBy('schedule_id')
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
        $initialScheduleCount = count($initialSchedules);
        $initialInstallmentItems = DB::table('installment_schedule_items')
            ->where('schedule_id', $scheduleId)
            ->orderBy('installment_id')
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
        $initialAmountPaid = (float) DB::table('installment_schedule_items')
            ->where('installment_id', $installmentId)
            ->value('amount_paid');
        $initialInstallmentStatus = DB::table('installment_schedule_items')
            ->where('installment_id', $installmentId)
            ->value('installment_status');

        DB::table('stall')
            ->where('stall_id', $stallId)
            ->update(['is_archived' => true]);

        $this->adminSession()
            ->post(
                route('admin.reservations.payments.store', $reservationId),
                $this->paymentData('d22bab7c-8d75-41ef-9186-6931e7a10ca2')
            )
            ->assertRedirect()
            ->assertSessionHasErrors([
                'payment' => 'Payments cannot be recorded for a reservation with an archived stall.',
            ]);

        $this->assertSame(
            $initialPaymentCount,
            DB::table('payment')->where('reservation_id', $reservationId)->count()
        );
        $this->assertSame(
            $initialReceiptSequenceState,
            DB::table('payment_receipt_sequence')
                ->orderBy('section_hash')
                ->orderBy('receipt_year')
                ->orderBy('receipt_month')
                ->get()
                ->map(fn ($row): array => (array) $row)
                ->all()
        );
        $this->assertSame(
            $initialScheduleCount,
            DB::table('installment_schedule')
                ->where('reservation_id', $reservationId)
                ->count()
        );
        $this->assertSame(
            $initialSchedules,
            DB::table('installment_schedule')
                ->where('reservation_id', $reservationId)
                ->orderBy('schedule_id')
                ->get()
                ->map(fn ($row): array => (array) $row)
                ->all()
        );
        $this->assertSame(
            $initialInstallmentItems,
            DB::table('installment_schedule_items')
                ->where('schedule_id', $scheduleId)
                ->orderBy('installment_id')
                ->get()
                ->map(fn ($row): array => (array) $row)
                ->all()
        );
        $this->assertSame(
            $initialAmountPaid,
            (float) DB::table('installment_schedule_items')
                ->where('installment_id', $installmentId)
                ->value('amount_paid')
        );
        $this->assertSame(
            $initialInstallmentStatus,
            DB::table('installment_schedule_items')
                ->where('installment_id', $installmentId)
                ->value('installment_status')
        );
    }

    public function test_sub_cent_partial_payments_are_rejected_without_creating_payment_side_effects(): void
    {
        Mail::fake();
        [$vendorId, $reservationId] = $this->createReservation('Subcent');
        $installmentId = $this->createInstallmentForReservation($reservationId);

        foreach ([
            [
                'amount' => '0.001',
                'token' => 'a17c9a8b-ec8d-4c24-92d4-99f670445ab1',
            ],
            [
                'amount' => '0.004',
                'token' => 'b28d0b9c-fd9e-4d35-a3e5-aaf781556bc2',
            ],
        ] as $submission) {
            $data = $this->paymentData($submission['token']);
            $data['payment_type'] = 'Partial Payment';
            $data['amount'] = $submission['amount'];

            $this->adminSession()
                ->post(route('admin.reservations.payments.store', $reservationId), $data)
                ->assertRedirect()
                ->assertSessionHasErrors([
                    'payment' => 'Payment must be at least PHP 0.01.',
                ]);
        }

        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame(0, DB::table('payment_receipt_sequence')->count());
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_due' => 500,
            'amount_paid' => 0,
            'installment_status' => 'Upcoming',
        ]);
        $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        $this->assertSame(0, DB::table('audit_logs')
            ->where('action', 'payment_recorded')
            ->count());
        $this->assertSame(0, DB::table('rental_notification_deliveries')->count());
        Mail::assertNothingSent();
    }

    public function test_one_cent_partial_payment_is_recorded_and_allocated(): void
    {
        Mail::fake();
        [$vendorId, $reservationId] = $this->createReservation('OneCent');
        $installmentId = $this->createInstallmentForReservation($reservationId);
        $data = $this->paymentData('c39e1cad-0eaf-4e46-b4f6-bb0892667cd3');
        $data['payment_type'] = 'Partial Payment';
        $data['amount'] = '0.01';

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $data)
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'payment_type' => 'Partial Payment',
            'amount' => 0.01,
            'payment_status' => 'Paid',
        ]);
        $this->assertDatabaseHas('payment_receipt_sequence', [
            'last_number' => 1,
        ]);
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_due' => 500,
            'amount_paid' => 0.01,
            'installment_status' => 'Partially Paid',
        ]);
        $this->assertSame(1, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'payment_recorded',
        ]);
        Mail::assertSent(RentalPaymentNotificationMail::class, 1);
    }

    public function test_recorded_partial_payment_updates_an_existing_delinquency_case_balance(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');
        Mail::fake();
        [, $reservationId] = $this->createReservation('CasePayment');
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 500,
            'number_of_months' => 1,
            'monthly_amount' => 500,
            'first_due_date' => '2026-12-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $installmentId = (int) DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2026-12-03',
            'amount_due' => 500,
            'amount_paid' => 100,
            'installment_status' => 'Partially Paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Artisan::call('rental:send-payment-notifications');
        $caseId = (int) DB::table('delinquency_cases')->value('case_id');
        $this->assertSame(
            400.0,
            (float) DB::table('delinquency_cases')
                ->where('case_id', $caseId)
                ->value('current_outstanding_balance')
        );

        $partialPayment = $this->paymentData('cc90ac0a-8873-4f4e-aee4-94e3d281c2dc');
        $partialPayment['payment_type'] = 'Partial Payment';
        $partialPayment['amount'] = 100;

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $partialPayment)
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_paid' => 200,
        ]);
        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $caseId,
            'current_outstanding_balance' => 300,
            'case_status' => 'Open',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delinquency_payment_update',
            'affected_record_id' => (string) $caseId,
        ]);
    }

    public function test_admin_route_payments_update_an_investigated_case_and_resolve_it_at_zero_balance(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');
        Mail::fake();
        [$vendorId, $reservationId] = $this->createReservation('Investigated');
        $staffId = (int) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('staff_id');
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 500,
            'number_of_months' => 1,
            'monthly_amount' => 500,
            'first_due_date' => '2026-12-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $installmentId = (int) DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2026-12-03',
            'amount_due' => 500,
            'amount_paid' => 0,
            'installment_status' => 'Overdue',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Artisan::call('rental:send-payment-notifications');
        $caseId = (int) DB::table('delinquency_cases')
            ->where('installment_id', $installmentId)
            ->value('case_id');
        $this->assertNotSame(0, $caseId);
        $this->assertSame(500.0, (float) DB::table('delinquency_cases')
            ->where('case_id', $caseId)
            ->value('current_outstanding_balance'));

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.delinquency-cases.endorse', $caseId), [
                'remarks' => 'Requesting Admin investigation of the overdue balance.',
            ])
            ->assertSessionHas('success');

        $this->adminSession()
            ->patch(route('admin.delinquency-cases.update', $caseId), [
                'case_status' => 'Under Investigation',
                'assigned_admin_id' => 1,
                'investigation_remark' => 'Payment follow-up started.',
            ])
            ->assertRedirect(route('admin.delinquency-cases.show', $caseId));

        $firstPayment = $this->paymentData('d9914133-d7a8-4ed1-8c8d-900cc279f9c1');
        $firstPayment['payment_type'] = 'Partial Payment';
        $firstPayment['amount'] = 125;
        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $firstPayment)
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'payment_type' => 'Partial Payment',
            'amount' => 125,
            'payment_status' => 'Paid',
        ]);
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_paid' => 125,
            'installment_status' => 'Overdue',
        ]);
        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $caseId,
            'current_outstanding_balance' => 375,
            'case_status' => 'Under Investigation',
        ]);

        $settlement = $this->paymentData('e6633377-fd36-4c85-8f65-d1ef27da6d72');
        $settlement['payment_type'] = 'Full Payment';
        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $settlement)
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'payment_type' => 'Full Payment',
            'amount' => 375,
            'payment_status' => 'Paid',
        ]);
        $this->assertSame(2, DB::table('payment')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame(500.0, (float) DB::table('payment')
            ->where('reservation_id', $reservationId)
            ->sum('amount'));
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_paid' => 500,
            'installment_status' => 'Paid',
        ]);
        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $caseId,
            'current_outstanding_balance' => 0,
            'case_status' => 'Resolved',
        ]);
        $this->assertSame(2, DB::table('audit_logs')
            ->where('action', 'payment_recorded')
            ->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delinquency_payment_update',
            'affected_record_id' => (string) $caseId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delinquency_resolved_by_payment',
            'affected_record_id' => (string) $caseId,
        ]);
        $this->assertNotSame(0, $vendorId);
    }

    public function test_two_consecutive_partial_payments_update_the_delinquency_balance_cumulatively(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');
        Mail::fake();
        [, $reservationId] = $this->createReservation('TwoPartials');
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 500,
            'number_of_months' => 1,
            'monthly_amount' => 500,
            'first_due_date' => '2026-12-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $installmentId = (int) DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2026-12-03',
            'amount_due' => 500,
            'amount_paid' => 0,
            'installment_status' => 'Overdue',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Artisan::call('rental:send-payment-notifications');
        $caseId = (int) DB::table('delinquency_cases')
            ->where('installment_id', $installmentId)
            ->value('case_id');
        $this->assertNotSame(0, $caseId);

        foreach ([
            ['amount' => 125, 'balance' => 375, 'token' => 'a181d915-3845-4c80-a32e-3c102d2f3dd1'],
            ['amount' => 175, 'balance' => 200, 'token' => 'b292e026-4956-4d81-9a7d-4d3a93e0f9f0'],
        ] as $payment) {
            $data = $this->paymentData($payment['token']);
            $data['payment_type'] = 'Partial Payment';
            $data['amount'] = $payment['amount'];

            $this->adminSession()
                ->post(route('admin.reservations.payments.store', $reservationId), $data)
                ->assertRedirect(route('admin.reservations.show', $reservationId))
                ->assertSessionHas('success');

            $this->assertSame((float) $payment['balance'], (float) DB::table('installment_schedule_items')
                ->where('installment_id', $installmentId)
                ->value(DB::raw('amount_due - amount_paid')));
            $this->assertSame((float) $payment['balance'], (float) DB::table('delinquency_cases')
                ->where('case_id', $caseId)
                ->value('current_outstanding_balance'));
            $this->assertSame('Open', DB::table('delinquency_cases')
                ->where('case_id', $caseId)
                ->value('case_status'));
        }

        $this->assertSame(2, DB::table('payment')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame(300.0, (float) DB::table('payment')
            ->where('reservation_id', $reservationId)
            ->sum('amount'));
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_paid' => 300,
            'installment_status' => 'Overdue',
        ]);
        $this->assertSame(2, DB::table('audit_logs')
            ->where('action', 'payment_recorded')
            ->count());
    }

    public function test_admin_dashboard_reports_installment_and_payment_totals_without_double_counting(): void
    {
        [, $reservationId] = $this->createReservation('Dashboard');
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 500,
            'number_of_months' => 1,
            'monthly_amount' => 500,
            'first_due_date' => today()->subMonth()->toDateString(),
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('installment_schedule_items')->insert([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => today()->toDateString(),
            'amount_due' => 500,
            'amount_paid' => 200,
            'installment_status' => 'Partially Paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => DB::table('reservation')
                ->where('reservation_id', $reservationId)
                ->value('staff_id'),
            'admin_id' => 1,
            'payment_type' => 'Partial Payment',
            'amount' => 200,
            'payment_date' => today()->toDateString(),
            'payment_status' => 'Recorded',
            'official_receipt_no' => 'DASHBOARD-RECEIPT-001',
        ]);

        $response = $this->adminSession()
            ->get(route('admin.dashboard', [
                'from' => today()->startOfMonth()->toDateString(),
                'to' => today()->endOfMonth()->toDateString(),
            ]))
            ->assertOk()
            ->assertViewHas('expectedMonthlyRentalIncome', 500.0)
            ->assertViewHas('collectedRentalPayments', 200.0)
            ->assertViewHas('rentalOutstandingBalance', 300.0)
            ->assertViewHas('partiallyPaidInstallments', 1)
            ->assertSeeText('ADMINISTRATION WORKSPACE')
            ->assertSeeText('Welcome, Payment Administrator')
            ->assertSeeText('Oversee vendors, stall assignments, reservations, and market operations.')
            ->assertSee('<span class="portal-welcome__mark" aria-hidden="true">A</span>', false)
            ->assertSeeText('Expected rental income')
            ->assertSeeText('Collected payments')
            ->assertSeeText('Outstanding balance')
            ->assertSee('Market Operations', false)
            ->assertSee('Rental &amp; Financial Management', false)
            ->assertSee('Reports &amp; Monitoring', false)
            ->assertSee('data-portal-sidebar-width-toggle', false)
            ->assertSee('data-preference-key="stallspace.admin-sidebar.1.width"', false)
            ->assertSee('data-desktop-min-width="821"', false)
            ->assertSee('aria-label="Collapse sidebar"', false)
            ->assertSee('title="Stall Directory"', false)
            ->assertSee('portal-nav-group-icon', false)
            ->assertSee('title="Sign out"', false)
            ->assertSeeText('Payment Administrator')
            ->assertSeeText('Sign out')
            ->assertSee('action="'.route('admin.logout').'"', false);

        $this->assertDoesNotMatchRegularExpression(
            '/<details class="portal-nav-group"[^>]*\bopen\b/',
            $response->getContent()
        );

        foreach ([
            'admin.dashboard',
            'admin.stalls.index',
            'admin.reservations.index',
            'admin.reservation-requests.index',
            'admin.vendors.index',
            'admin.vendor-requests.index',
            'admin.vendor-self-registrations.index',
            'admin.market-staff.index',
            'admin.ongoing-rentals.index',
            'admin.delinquency-cases.index',
            'admin.reports.index',
            'admin.audit-reports.index',
        ] as $routeName) {
            $response->assertSee('href="'.route($routeName).'"', false);
        }
    }

    public function test_full_payment_without_an_installment_schedule_queues_admin_email(): void
    {
        Mail::fake();
        config(['notifications.admin_email_recipients' => ['admin@example.test']]);
        [, $reservationId] = $this->createReservation('NoScheduleFull');

        $this->adminSession()
            ->post(
                route('admin.reservations.payments.store', $reservationId),
                $this->paymentData('8a7e59cc-c9f3-4753-9cf5-df5812abe8f2')
            )
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $paymentId = (int) DB::table('payment')
            ->where('reservation_id', $reservationId)
            ->value('payment_id');
        $this->assertSame(0, DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertDatabaseHas('payment', [
            'payment_id' => $paymentId,
            'amount' => 500,
            'payment_type' => 'Full Payment',
        ]);
        $this->assertDatabaseHas('rental_admin_email_deliveries', [
            'payment_id' => $paymentId,
            'recipient_email' => 'admin@example.test',
            'email_status' => 'sent',
        ]);
        Mail::assertSent(AdminEventNotificationMail::class, 1);
    }

    public function test_partial_payment_without_an_installment_schedule_does_not_queue_admin_email(): void
    {
        Mail::fake();
        config(['notifications.admin_email_recipients' => ['admin@example.test']]);
        [, $reservationId] = $this->createReservation('NoSchedulePartial');
        $data = $this->paymentData('d22bab7c-8d75-41ef-9186-6931e7a10ca2');
        $data['payment_type'] = 'Partial Payment';
        $data['amount'] = 100;

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $data)
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'amount' => 100,
            'payment_type' => 'Partial Payment',
        ]);
        $this->assertSame(0, DB::table('rental_admin_email_deliveries')->count());
        Mail::assertNotSent(AdminEventNotificationMail::class);
    }

    public function test_partial_payment_keeps_only_the_remaining_balance_due_and_full_allocation_marks_paid(): void
    {
        Mail::fake();
        config(['notifications.admin_email_recipients' => [
            'admin@example.test',
            ' ADMIN@example.test ',
            'second@example.test',
        ]]);
        [$vendorId, $reservationId] = $this->createReservation('Partial');
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 500,
            'number_of_months' => 1,
            'monthly_amount' => 500,
            'first_due_date' => '2026-12-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $installmentId = (int) DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2027-01-01',
            'amount_due' => 500,
            'amount_paid' => 0,
            'installment_status' => 'Upcoming',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $partialPayment = $this->paymentData('aa90ac0a-8873-4f4e-aee4-94e3d281c2dc');
        $partialPayment['payment_type'] = 'Partial Payment';
        $partialPayment['amount'] = 200;

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $partialPayment)
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'payment_type' => 'Partial Payment',
            'amount' => 200,
        ]);
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_paid' => 200,
            'installment_status' => 'Partially Paid',
        ]);
        $partialNotification = Vendor::query()->findOrFail($vendorId)
            ->notifications()
            ->sole();
        $this->assertStringContainsString('PHP 200.00', $partialNotification->data['message']);
        $this->assertStringContainsString('PHP 300.00', $partialNotification->data['message']);
        $this->assertStringContainsString('remaining balance stays due', $partialNotification->data['message']);
        Mail::assertNotSent(AdminEventNotificationMail::class);
        $this->assertSame(0, DB::table('rental_admin_email_deliveries')->count());
        $installmentPayment = $this->paymentData('bb90ac0a-8873-4f4e-aee4-94e3d281c2dc');
        $installmentPayment['payment_type'] = 'Installment Payment';

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $installmentPayment)
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'payment_type' => 'Installment Payment',
            'amount' => 300,
        ]);
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_paid' => 500,
            'installment_status' => 'Paid',
        ]);
        $this->assertSame(
            0.0,
            InstallmentScheduleItem::query()
                ->findOrFail($installmentId)
                ->outstanding_balance
        );
        $this->assertSame(2, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        $this->assertSame(
            1,
            Vendor::query()->findOrFail($vendorId)
                ->notifications()
                ->where('data->title', 'Rental installment fully paid')
                ->count()
        );
        Mail::assertSent(RentalPaymentNotificationMail::class, 2);

        $partialMail = Mail::sent(RentalPaymentNotificationMail::class)
            ->first(fn (RentalPaymentNotificationMail $mail): bool => $mail->mailTitle === 'Partial rental payment received');
        $this->assertNotNull($partialMail);
        $partialMail->assertHasSubject('Partial rental payment received');
        $this->assertTrue($partialMail->hasTo('partial@example.test'));
        $this->assertSame([], $partialMail->from);
        $this->assertSame('StallSpace System', config('mail.from.name'));
        $this->assertNotEmpty(config('mail.from.address'));
        $this->assertStringContainsString('amount applied PHP 200.00', $partialMail->mailMessage);
        $this->assertStringContainsString('remaining balance PHP 300.00', $partialMail->mailMessage);
        Mail::assertSent(
            AdminEventNotificationMail::class,
            function (AdminEventNotificationMail $mail): bool {
                if (
                    ! $mail->hasTo('admin@example.test')
                    || $mail->notificationTitle !== 'Rental installment payment fully settled'
                ) {
                    return false;
                }

                $mail->assertHasSubject('Rental installment payment fully settled');
                $this->assertStringContainsString('PHP 300.00', $mail->notificationMessage);
                $this->assertStringContainsString('remaining balance PHP 0.00', $mail->notificationMessage);

                return true;
            }
        );
        $adminDeliveries = DB::table('rental_admin_email_deliveries')
            ->where('payment_id', DB::table('payment')
                ->where('payment_type', 'Installment Payment')
                ->value('payment_id'))
            ->orderBy('recipient_email')
            ->get();
        $this->assertSame(2, $adminDeliveries->count());
        $this->assertSame(['admin@example.test', 'second@example.test'], $adminDeliveries
            ->pluck('recipient_email')
            ->all());
        $this->assertSame(['sent'], $adminDeliveries
            ->pluck('email_status')
            ->unique()
            ->values()
            ->all());

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $installmentPayment)
            ->assertSessionHas('success');
        Mail::assertSent(AdminEventNotificationMail::class, 2);
        $this->assertSame(2, DB::table('rental_admin_email_deliveries')->count());
    }

    public function test_outbox_insert_failure_rolls_back_payment_receipt_and_installment_updates(): void
    {
        [$vendorId, $reservationId] = $this->createReservation('OutboxRollback');
        $installmentId = $this->createInstallmentForReservation($reservationId);

        DB::unprepared(
            'CREATE TRIGGER fail_vendor_payment_outbox '
            .'BEFORE INSERT ON rental_notification_deliveries '
            ."WHEN NEW.event_type = 'payment_recorded' "
            ."BEGIN SELECT RAISE(FAIL, 'simulated outbox insert failure'); END"
        );

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $this->paymentData())
            ->assertSessionHasErrors('payment');

        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame(0, DB::table('payment_receipt_sequence')->count());
        $this->assertSame(0, DB::table('rental_admin_email_deliveries')->count());
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $installmentId,
            'amount_paid' => 0,
        ]);
        $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
    }

    public function test_admin_recipient_failures_are_isolated_and_sent_recipients_are_not_retried(): void
    {
        config(['notifications.admin_email_recipients' => [
            'admin@example.test',
            'second@example.test',
        ]]);
        [$vendorId, $reservationId] = $this->createReservation('RecipientIsolation');
        $this->createInstallmentForReservation($reservationId);

        $vendorMailer = \Mockery::mock();
        $vendorMailer->shouldReceive('send')->once();
        $failedAdminMailer = \Mockery::mock();
        $failedAdminMailer->shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('Ambiguous SMTP failure.'));
        $sentAdminMailer = \Mockery::mock();
        $sentAdminMailer->shouldReceive('send')
            ->once()
            ->with(\Mockery::type(AdminEventNotificationMail::class));

        Mail::shouldReceive('to')
            ->once()
            ->with('recipientisolation@example.test')
            ->andReturn($vendorMailer);
        Mail::shouldReceive('to')
            ->once()
            ->with('admin@example.test')
            ->andReturn($failedAdminMailer);
        Mail::shouldReceive('to')
            ->once()
            ->with('second@example.test')
            ->andReturn($sentAdminMailer);

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $this->paymentData())
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $deliveries = DB::table('rental_admin_email_deliveries')
            ->orderBy('recipient_email')
            ->get();
        $this->assertSame(['unconfirmed', 'sent'], $deliveries
            ->pluck('email_status')
            ->all());
        $this->assertNotNull($deliveries[0]->email_smtp_started_at);
        $this->assertNull($deliveries[0]->email_lease_owner);
        $this->assertNotNull($deliveries[1]->email_sent_at);
        $this->assertSame(1, Vendor::query()->findOrFail($vendorId)->notifications()->count());

        app(\App\Services\RentalNotificationOutboxProcessor::class)->processBatch();

        $this->assertSame(['unconfirmed', 'sent'], DB::table('rental_admin_email_deliveries')
            ->orderBy('recipient_email')
            ->pluck('email_status')
            ->all());
    }

    public function test_conflicting_vendor_event_key_rolls_back_the_new_payment(): void
    {
        [, $reservationId] = $this->createReservation('EventConflict');
        DB::table('rental_notification_deliveries')->insert([
            'event_key' => 'payment:1:recorded',
            'vendor_id' => 1,
            'payment_id' => 999,
            'event_type' => 'payment_recorded',
            'payload' => json_encode(['existing' => true]),
            'email_status' => 'sent',
            'email_attempts' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $this->paymentData())
            ->assertSessionHasErrors('payment');

        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame(0, DB::table('payment_receipt_sequence')->count());
        $this->assertDatabaseHas('rental_notification_deliveries', [
            'event_key' => 'payment:1:recorded',
            'payment_id' => 999,
            'email_status' => 'sent',
        ]);
    }

    public function test_payment_notification_is_discarded_when_an_outer_transaction_rolls_back(): void
    {
        Mail::fake();
        [$vendorId, $reservationId] = $this->createReservation('Rollback');

        DB::beginTransaction();

        try {
            $this->adminSession()
                ->post(route('admin.reservations.payments.store', $reservationId), $this->paymentData())
                ->assertSessionHas('success');

            $this->assertSame(1, DB::table('payment')->count());
            $this->assertSame(1, DB::table('rental_notification_deliveries')
                ->where('event_type', 'payment_recorded')
                ->count());
            $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
            Mail::assertNothingSent();
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame(0, DB::table('rental_notification_deliveries')
            ->where('event_type', 'payment_recorded')
            ->count());
        $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        Mail::assertNothingSent();
    }

    public function test_notification_storage_failure_does_not_undo_a_successful_payment(): void
    {
        Mail::fake();
        [$vendorId, $reservationId] = $this->createReservation('NotificationFailure');
        Schema::dropIfExists('notifications');

        $this->adminSession()
            ->post(route('admin.reservations.payments.store', $reservationId), $this->paymentData())
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertSame(1, DB::table('payment')->count());
        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'amount' => 500,
        ]);
        $this->assertDatabaseHas('rental_notification_deliveries', [
            'payment_id' => DB::table('payment')
                ->where('reservation_id', $reservationId)
                ->value('payment_id'),
            'event_type' => 'payment_recorded',
        ]);
        $this->assertFalse(Schema::hasTable('notifications'));
        Mail::assertSent(RentalPaymentNotificationMail::class, 1);
    }

    public function test_delinquency_payment_history_shows_the_actual_processor_or_safe_fallback(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');

        try {
            [, $reservationId] = $this->createReservation('ProcessorDisplay');
            $reservationStaffId = (int) DB::table('reservation')
                ->where('reservation_id', $reservationId)
                ->value('staff_id');
            $installmentId = $this->createInstallmentForReservation($reservationId);

            DB::table('installment_schedule_items')
                ->where('installment_id', $installmentId)
                ->update([
                    'due_date' => '2026-12-03',
                    'installment_status' => 'Overdue',
                ]);

            Artisan::call('rental:send-payment-notifications');
            $caseId = (int) DB::table('delinquency_cases')
                ->where('installment_id', $installmentId)
                ->value('case_id');
            $this->assertNotSame(0, $caseId);

            $processorStaffId = (int) DB::table('market_staff')->insertGetId([
                'first_name' => 'Processor',
                'last_name' => 'Staff',
                'status' => 'Active',
            ]);

            DB::table('payment')->insert([
                [
                    'reservation_id' => $reservationId,
                    'staff_id' => $reservationStaffId,
                    'admin_id' => 1,
                    'processed_by_staff_id' => null,
                    'payment_type' => 'Partial Payment',
                    'amount' => 10,
                    'payment_date' => '2026-12-09',
                    'payment_status' => 'Paid',
                    'official_receipt_no' => 'OR-ADMIN-PROCESSOR',
                ],
                [
                    'reservation_id' => $reservationId,
                    'staff_id' => $reservationStaffId,
                    'admin_id' => null,
                    'processed_by_staff_id' => $processorStaffId,
                    'payment_type' => 'Partial Payment',
                    'amount' => 10,
                    'payment_date' => '2026-12-10',
                    'payment_status' => 'Paid',
                    'official_receipt_no' => 'OR-STAFF-PROCESSOR',
                ],
                [
                    'reservation_id' => $reservationId,
                    'staff_id' => $reservationStaffId,
                    'admin_id' => null,
                    'processed_by_staff_id' => null,
                    'payment_type' => 'Partial Payment',
                    'amount' => 10,
                    'payment_date' => '2026-12-11',
                    'payment_status' => 'Paid',
                    'official_receipt_no' => 'OR-UNKNOWN-PROCESSOR',
                ],
            ]);

            $this->adminSession()
                ->get(route('admin.delinquency-cases.show', $caseId))
                ->assertOk()
                ->assertSeeInOrder([
                    'OR-UNKNOWN-PROCESSOR',
                    'Processor not recorded',
                    'OR-STAFF-PROCESSOR',
                    'Processor Staff',
                    'OR-ADMIN-PROCESSOR',
                    'Payment Administrator',
                ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function createReservation(
        string $vendorLabel,
        string $status = 'Confirmed'
    ): array {
        $staffId = (int) DB::table('market_staff')->insertGetId([
            'first_name' => 'Payment',
            'last_name' => 'Staff',
        ]);
        $vendorId = (int) DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => $vendorLabel,
            'last_name' => 'Vendor',
            'business_name' => "{$vendorLabel} Market Stall",
            'email' => strtolower($vendorLabel).'@profile.test',
        ]);
        DB::table('vendor_accounts')->insert([
            'vendor_id' => $vendorId,
            'email' => strtolower($vendorLabel).'@example.test',
            'email_verified_at' => now(),
        ]);
        $stallId = (int) DB::table('stall')->insertGetId([
            'stall_number' => $vendorLabel === 'First' ? 'G-01' : 'G-02',
            'stall_type' => 'GROUND',
        ]);
        $reservationId = (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'admin_id' => 1,
            'reservation_date' => '2026-12-10',
            'start_date' => '2027-01-01',
            'end_date' => '2027-02-01',
            'rental_months' => 1,
            'total_amount' => 500,
            'reservation_status' => $status,
            'contract_finalization_status' => 'Finalized',
        ]);

        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $staffId,
            'start_date' => '2027-01-01',
            'end_date' => '2027-02-01',
            'rental_months' => 1,
            'rental_amount' => 500,
        ]);

        return [$vendorId, $reservationId];
    }

    private function createInstallmentForReservation(int $reservationId): int
    {
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 500,
            'number_of_months' => 1,
            'monthly_amount' => 500,
            'first_due_date' => '2026-12-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2027-01-01',
            'amount_due' => 500,
            'amount_paid' => 0,
            'installment_status' => 'Upcoming',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function paymentData(
        string $token = 'c5e1b4a1-e035-41b8-8b5c-8685c7180e28'
    ): array {
        return [
            'payment_type' => 'Full Payment',
            'payment_date' => '2026-12-10',
            'submission_token' => $token,
        ];
    }

    private function adminSession(): static
    {
        return $this->withSession(['admin_id' => 1]);
    }
}
