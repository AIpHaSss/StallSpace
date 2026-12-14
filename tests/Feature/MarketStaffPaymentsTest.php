<?php

namespace Tests\Feature;

use App\Services\DelinquencyCaseService;
use App\Services\RentalPaymentNotificationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketStaffPaymentsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('status', 20)->default('Active');
            $table->string('username', 50)->nullable();
            $table->string('password_hash', 255)->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->boolean('activation_required')->default(false);
        });

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
        });
        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Payment',
            'last_name' => 'Administrator',
        ]);

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('first_name', 50);
            $table->string('middle_name', 50)->nullable();
            $table->string('last_name', 50);
            $table->string('business_name', 150)->nullable();
            $table->string('status', 20)->default('Active');
            $table->string('access_code', 255)->nullable();
        });

        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->integer('vendor_id')->primary();
            $table->string('email', 100)->unique();
            $table->string('password_hash', 255);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->integer('staff_id');
            $table->string('stall_number', 20);
            $table->string('stall_type', 50)->nullable();
            $table->string('stall_location', 100)->nullable();
            $table->string('map_id', 100)->nullable();
            $table->boolean('is_archived')->default(false);
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id');
            $table->date('reservation_date');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->string('reservation_status', 30)->default('Confirmed');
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
            $table->decimal('rental_amount', 10, 2)->default(0);
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->integer('staff_id');
            $table->integer('admin_id')->nullable();
            $table->integer('processed_by_staff_id')->nullable();
            $table->string('payment_type', 50)->nullable();
            $table->decimal('amount', 10, 2);
            $table->date('payment_date');
            $table->string('payment_status', 30)->default('Recorded');
            $table->string('official_receipt_no', 100)->nullable();
            $table->uuid('submission_token')->nullable();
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
            $table->integer('reservation_id');
            $table->decimal('total_amount', 12, 2);
            $table->unsignedSmallInteger('number_of_months');
            $table->decimal('monthly_amount', 12, 2);
            $table->date('first_due_date');
            $table->string('schedule_status', 20)->default('Active');
            $table->timestamps();
        });

        Schema::create('installment_schedule_items', function (Blueprint $table): void {
            $table->increments('installment_id');
            $table->unsignedInteger('schedule_id');
            $table->unsignedSmallInteger('installment_number');
            $table->date('due_date');
            $table->decimal('amount_due', 12, 2);
            $table->decimal('amount_paid', 12, 2)->default(0);
            $table->string('installment_status', 20)->default('Pending');
            $table->timestamps();
        });

        Schema::create('additional_rental_charges', function (Blueprint $table): void {
            $table->increments('additional_charge_id');
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('rental_months');
            $table->decimal('rental_amount', 10, 2);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('payment_status', 30)->default('Unpaid');
            $table->timestamps();
        });

        Schema::create('rental_notification_deliveries', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('event_key', 191)->unique();
            $table->unsignedInteger('vendor_id')->index();
            $table->unsignedInteger('installment_id')->nullable()->index();
            $table->unsignedInteger('payment_id')->nullable()->index();
            $table->string('event_type', 60);
            $table->json('payload');
            $table->timestamp('in_system_sent_at')->nullable();
            $table->string('email_status', 20)->default('pending');
            $table->string('email_recipient', 255)->nullable();
            $table->unsignedInteger('email_attempts')->default(0);
            $table->timestamp('email_last_attempt_at')->nullable();
            $table->timestamp('email_sent_at')->nullable();
            $table->text('email_last_error')->nullable();
            $table->timestamps();
            $table->index(
                ['email_status', 'email_last_attempt_at'],
                'rnd_email_status_last_attempt_idx'
            );
        });

        Schema::create('rental_admin_email_deliveries', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('event_key', 191)->unique('raed_event_key_unique');
            $table->integer('payment_id');
            $table->string('recipient_email', 255);
            $table->json('payload');
            $table->string('email_status', 20)->default('pending');
            $table->unsignedInteger('email_attempts')->default(0);
            $table->timestamp('email_last_attempt_at')->nullable();
            $table->char('email_lease_owner', 36)->nullable();
            $table->timestamp('email_lease_expires_at')->nullable();
            $table->timestamp('email_smtp_started_at')->nullable();
            $table->timestamp('email_sent_at')->nullable();
            $table->text('email_last_error')->nullable();
            $table->timestamps();
            $table->index('payment_id', 'raed_payment_id_idx');
            $table->foreign('payment_id', 'raed_payment_id_foreign')
                ->references('payment_id')
                ->on('payment')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->index(
                ['email_status', 'email_last_attempt_at'],
                'raed_status_attempt_idx'
            );
            $table->index(
                ['email_status', 'email_lease_expires_at'],
                'raed_status_lease_idx'
            );
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'rental_admin_email_deliveries',
            'rental_notification_deliveries',
            'additional_rental_charges',
            'installment_schedule_items',
            'installment_schedule',
            'payment_receipt_sequence',
            'payment',
            'reservation_stall',
            'reservation',
            'stall',
            'vendor_accounts',
            'vendor',
            'administrator',
            'market_staff',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_staff_only_sees_payments_for_reservations_with_their_stall_responsibility(): void
    {
        $staffId = $this->createStaff('Casey', 'Assigned');
        $otherStaffId = $this->createStaff('Jordan', 'Other');
        $vendorId = $this->createVendor($staffId, 'Current');
        $otherVendorId = $this->createVendor($otherStaffId, 'Private');
        $stallId = $this->createStall($staffId, 'A-01');
        $otherStallId = $this->createStall($otherStaffId, 'B-99');
        $reservationId = $this->createReservation($vendorId, $staffId, 1200);
        $otherReservationId = $this->createReservation($otherVendorId, $otherStaffId, 900);
        $this->attachStall($reservationId, $stallId);
        $this->attachStall($otherReservationId, $otherStallId);
        $this->createPayment($reservationId, $staffId, 200, 'Paid', 'OR-CURRENT-1');
        $this->createPayment($otherReservationId, $otherStaffId, 900, 'Paid', 'OR-PRIVATE-1');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.index'))
            ->assertOk()
            ->assertSeeText('Current Merchant')
            ->assertSeeText('RES-'.(1000 + $reservationId))
            ->assertSeeText('A-01')
            ->assertSeeText('OR-CURRENT-1')
            ->assertDontSeeText('Private Merchant')
            ->assertDontSeeText('B-99')
            ->assertDontSeeText('OR-PRIVATE-1')
            ->assertViewHas('payments', fn ($payments) => $payments->total() === 1);
    }

    public function test_historical_payment_visibility_follows_saved_stall_responsibility_after_transfers(): void
    {
        $previousStaffId = $this->createStaff('Previous', 'Staff');
        $newStaffId = $this->createStaff('New', 'Staff');
        $vendorId = $this->createVendor($previousStaffId, 'Transferred');
        $stallId = $this->createStall($previousStaffId, 'T-01');
        $reservationId = $this->createReservation($vendorId, $previousStaffId, 700);
        $this->attachStall($reservationId, $stallId);
        $paymentId = $this->createPayment($reservationId, $previousStaffId, 250, 'Paid', 'OR-TRANSFER');

        DB::table('vendor')->where('vendor_id', $vendorId)->update(['staff_id' => $newStaffId]);
        DB::table('stall')->where('stall_id', $stallId)->update(['staff_id' => $newStaffId]);

        $this->withSession(['market_staff_id' => $newStaffId])
            ->get(route('market-staff.payments.index'))
            ->assertOk()
            ->assertDontSeeText('Transferred Merchant')
            ->assertDontSeeText('OR-TRANSFER')
            ->assertViewHas('payments', fn ($payments) => $payments->total() === 0);

        $this->withSession(['market_staff_id' => $previousStaffId])
            ->get(route('market-staff.payments.index'))
            ->assertOk()
            ->assertSeeText('Transferred Merchant')
            ->assertSeeText('OR-TRANSFER')
            ->assertViewHas('payments', fn ($payments) => $payments->total() === 1);

        $this->withSession(['market_staff_id' => $previousStaffId])
            ->get(route('market-staff.payments.show', $paymentId))
            ->assertOk()
            ->assertSeeText('OR-TRANSFER');

        $this->assertDatabaseHas('payment', [
            'payment_id' => $paymentId,
            'staff_id' => $previousStaffId,
        ]);
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $reservationId,
            'staff_id' => $previousStaffId,
        ]);
    }

    public function test_vendor_assignment_and_coordinator_attribution_alone_do_not_grant_payment_access(): void
    {
        $vendorStaffId = $this->createStaff('Vendor', 'Assigned');
        $responsibleStaffId = $this->createStaff('Stall', 'Responsible');
        $coordinatorId = $this->createStaff('Coordinator', 'Only');
        $vendorId = $this->createVendor($vendorStaffId, 'Assigned');
        $stallId = $this->createStall($responsibleStaffId, 'R-01');
        $reservationId = $this->createReservation($vendorId, $coordinatorId, 700);
        $this->attachStall($reservationId, $stallId);
        $paymentId = $this->createPayment(
            $reservationId,
            $coordinatorId,
            250,
            'Paid',
            'OR-RESPONSIBLE'
        );

        $this->withSession(['market_staff_id' => $responsibleStaffId])
            ->get(route('market-staff.payments.index'))
            ->assertOk()
            ->assertSeeText('OR-RESPONSIBLE')
            ->assertViewHas('payments', fn ($payments) => $payments->total() === 1);
        $this->withSession(['market_staff_id' => $responsibleStaffId])
            ->get(route('market-staff.payments.show', $paymentId))
            ->assertOk()
            ->assertSeeText('OR-RESPONSIBLE');

        foreach ([$vendorStaffId, $coordinatorId] as $unauthorizedStaffId) {
            $this->withSession(['market_staff_id' => $unauthorizedStaffId])
                ->get(route('market-staff.payments.index'))
                ->assertOk()
                ->assertDontSeeText('OR-RESPONSIBLE')
                ->assertViewHas('payments', fn ($payments) => $payments->total() === 0);

            $this->withSession(['market_staff_id' => $unauthorizedStaffId])
                ->get(route('market-staff.payments.show', $paymentId))
                ->assertNotFound();
        }

        $unassignedVendorId = $this->createVendor(null, 'Unassigned');
        $unassignedStallId = $this->createStall($responsibleStaffId, 'R-02');
        $unassignedReservationId = $this->createReservation(
            $unassignedVendorId,
            $coordinatorId,
            500
        );
        $this->attachStall($unassignedReservationId, $unassignedStallId);
        DB::table('reservation_stall')
            ->where('reservation_id', $unassignedReservationId)
            ->update(['responsible_staff_id' => null]);
        $nullResponsibilityPaymentId = $this->createPayment(
            $unassignedReservationId,
            $coordinatorId,
            100,
            'Paid',
            'OR-NULL-RESPONSIBILITY'
        );

        foreach ([$vendorStaffId, $responsibleStaffId, $coordinatorId] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->get(route('market-staff.payments.show', $nullResponsibilityPaymentId))
                ->assertNotFound();
        }
    }

    public function test_search_status_and_payment_date_filters_work(): void
    {
        $staffId = $this->createStaff('Filter', 'Member');
        $vendorId = $this->createVendor($staffId, 'Searchable');
        $stallId = $this->createStall($staffId, 'S-44');
        $reservationId = $this->createReservation($vendorId, $staffId, 1000);
        $this->attachStall($reservationId, $stallId);
        $paidId = $this->createPayment($reservationId, $staffId, 350, 'Paid', 'OR-FILTER-PAID', '2026-12-02');
        $this->createPayment($reservationId, $staffId, 150, 'Recorded', 'OR-FILTER-RECORDED', '2026-12-01');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.index', ['q' => 'Searchable']))
            ->assertOk()
            ->assertSeeText('OR-FILTER-PAID')
            ->assertSeeText('OR-FILTER-RECORDED');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.index', ['q' => 'RES-'.(1000 + $reservationId)]))
            ->assertOk()
            ->assertSeeText('OR-FILTER-PAID')
            ->assertSeeText('OR-FILTER-RECORDED');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.index', ['q' => 'S-44']))
            ->assertOk()
            ->assertSeeText('OR-FILTER-PAID')
            ->assertSeeText('OR-FILTER-RECORDED');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.index', ['q' => 'OR-FILTER-PAID']))
            ->assertOk()
            ->assertSeeText('OR-FILTER-PAID')
            ->assertDontSeeText('OR-FILTER-RECORDED');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.index', ['status' => 'Paid']))
            ->assertOk()
            ->assertSeeText('OR-FILTER-PAID')
            ->assertDontSeeText('OR-FILTER-RECORDED')
            ->assertViewHas('payments', fn ($payments) => $payments->total() === 1
                && (int) $payments->first()->payment_id === $paidId);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.index', [
                'date_from' => '2026-12-02',
                'date_to' => '2026-12-02',
            ]))
            ->assertOk()
            ->assertSeeText('OR-FILTER-PAID')
            ->assertDontSeeText('OR-FILTER-RECORDED');
    }

    public function test_payment_details_show_reservation_level_totals_stalls_and_existing_installments_only(): void
    {
        $staffId = $this->createStaff('Details', 'Member');
        $otherStaffId = $this->createStaff('Other', 'Member');
        $vendorId = $this->createVendor(null, 'Detail Vendor');
        $firstStallId = $this->createStall($staffId, 'D-01');
        $secondStallId = $this->createStall($otherStaffId, 'D-02');
        $reservationId = $this->createReservation($vendorId, $staffId, 1000);
        $this->attachStall($reservationId, $firstStallId);
        $this->attachStall($reservationId, $secondStallId);
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $firstStallId)
            ->update([
                'monthly_rental_rate' => 777,
                'rental_amount' => 7777,
            ]);
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $secondStallId)
            ->update([
                'monthly_rental_rate' => 888,
                'rental_amount' => 8888,
            ]);
        $paymentId = $this->createPayment($reservationId, $staffId, 200, 'Paid', 'OR-DETAIL');
        $this->createPayment($reservationId, $staffId, 300, 'Recorded', 'OR-RECORDED');

        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 1000,
            'number_of_months' => 2,
            'monthly_amount' => 500,
            'first_due_date' => '2026-12-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('installment_schedule_items')->insert([
            [
                'schedule_id' => $scheduleId,
                'installment_number' => 1,
                'due_date' => '2027-01-01',
                'amount_due' => 500,
                'amount_paid' => 300,
                'installment_status' => 'Partial',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'schedule_id' => $scheduleId,
                'installment_number' => 2,
                'due_date' => '2027-02-01',
                'amount_due' => 500,
                'amount_paid' => 0,
                'installment_status' => 'Pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('additional_rental_charges')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $secondStallId,
            'start_date' => '2027-01-01',
            'end_date' => '2027-02-01',
            'rental_months' => 1,
            'rental_amount' => 800,
            'amount_paid' => 100,
            'payment_status' => 'Partial',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.show', $paymentId))
            ->assertOk()
            ->assertSeeText('Detail Vendor Merchant')
            ->assertSeeText('RES-'.(1000 + $reservationId))
            ->assertSeeText('D-01')
            ->assertDontSeeText('D-02')
            ->assertSeeText('Reservation total')
            ->assertSeeText('Total paid')
            ->assertSeeText('Remaining balance')
            ->assertSee('₱1,000.00', false)
            ->assertSee('₱500.00', false)
            ->assertSee('₱200.00', false)
            ->assertSeeText('Installment schedule')
            ->assertSeeText('Jan 01, 2027')
            ->assertSeeText('Outstanding balance')
            ->assertSeeText('Partially Paid')
            ->assertSeeText('Upcoming')
            ->assertDontSee('₱800.00', false)
            ->assertDontSee('₱100.00', false)
            ->assertDontSee('₱777.00', false)
            ->assertDontSee('₱888.00', false)
            ->assertDontSee('₱7,777.00', false)
            ->assertDontSee('₱8,888.00', false)
            ->assertDontSeeText('Additional rental charge')
            ->assertDontSeeText('Record payment')
            ->assertDontSeeText('Edit payment')
            ->assertDontSeeText('Delete payment')
            ->assertDontSee('name="payment.staff_id"', false)
            ->assertViewHas('paidTotal', 500.0)
            ->assertViewHas('balance', 500.0);

        $this->assertSame(1, substr_count($response->getContent(), 'D-01'));

        $otherStaffResponse = $this->withSession(['market_staff_id' => $otherStaffId])
            ->get(route('market-staff.payments.show', $paymentId))
            ->assertOk()
            ->assertSeeText('OR-DETAIL')
            ->assertSeeText('D-02')
            ->assertDontSeeText('D-01')
            ->assertSeeText('Reservation total')
            ->assertSee('₱1,000.00', false)
            ->assertSee('₱500.00', false)
            ->assertSee('₱200.00', false)
            ->assertDontSee('₱800.00', false)
            ->assertDontSee('₱100.00', false)
            ->assertDontSee('₱777.00', false)
            ->assertDontSee('₱888.00', false)
            ->assertDontSee('₱7,777.00', false)
            ->assertDontSee('₱8,888.00', false)
            ->assertViewHas('paidTotal', 500.0)
            ->assertViewHas('balance', 500.0);
        $this->assertSame(1, substr_count($otherStaffResponse->getContent(), 'D-02'));

        $this->withSession(['market_staff_id' => $otherStaffId])
            ->get(route('market-staff.payments.index', ['q' => 'D-01']))
            ->assertOk()
            ->assertDontSeeText('OR-DETAIL')
            ->assertViewHas('payments', fn ($payments) => $payments->total() === 0);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.index', ['q' => 'D-02']))
            ->assertOk()
            ->assertDontSeeText('OR-DETAIL')
            ->assertViewHas('payments', fn ($payments) => $payments->total() === 0);
    }

    public function test_payment_details_are_404_for_a_vendor_currently_assigned_to_another_staff_member(): void
    {
        $staffId = $this->createStaff('Unauthorized', 'Staff');
        $otherStaffId = $this->createStaff('Owner', 'Staff');
        $vendorId = $this->createVendor($otherStaffId, 'Owned');
        $reservationId = $this->createReservation($vendorId, $otherStaffId, 500);
        $paymentId = $this->createPayment($reservationId, $otherStaffId, 100, 'Paid', 'OR-OWNED');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.payments.show', $paymentId))
            ->assertNotFound();
    }

    public function test_unauthenticated_and_inactive_staff_cannot_access_payments(): void
    {
        $this->get(route('market-staff.payments.index'))
            ->assertRedirect(route('market-staff.login'));
        $this->get(route('market-staff.payments.show', 1))
            ->assertRedirect(route('market-staff.login'));

        $inactiveStaffId = $this->createStaff('Inactive', 'Staff', 'Inactive');
        $this->withSession(['market_staff_id' => $inactiveStaffId])
            ->get(route('market-staff.payments.index'))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionMissing('market_staff_id');
    }

    public function test_market_staff_payment_routes_allow_read_and_record_actions(): void
    {
        $paymentRouteMethods = collect(Route::getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'market-staff/payments'))
            ->flatMap(fn ($route) => $route->methods())
            ->unique()
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['GET', 'HEAD', 'POST'], $paymentRouteMethods);
    }

    public function test_authorized_staff_can_record_full_payment_with_staff_processor_attribution(): void
    {
        $processorStaffId = $this->createStaff('Alex', 'Processor');
        $reservationStaffId = $this->createStaff('Riley', 'Assigned');
        $vendorId = $this->createVendor($processorStaffId, 'FullPay');
        $stallId = $this->createStall($processorStaffId, 'F-01');
        $reservationId = $this->createReservation($vendorId, $reservationStaffId, 750);
        $this->attachStall($reservationId, $stallId);
        $this->mockPaymentSideEffects();

        $this->withSession(['market_staff_id' => $processorStaffId])
            ->get(route('market-staff.payments.reservation', $reservationId))
            ->assertOk()
            ->assertSeeText('Record a payment')
            ->assertDontSee('name="processed_by_staff_id"', false)
            ->assertDontSee('name="staff_id"', false);

        $this->withSession(['market_staff_id' => $processorStaffId])
            ->post(
                route('market-staff.payments.store', $reservationId),
                [
                    'payment_type' => 'Full Payment',
                    'payment_date' => '2026-12-12',
                    'submission_token' => '8f1d9a13-d8d6-4d10-9c95-32147916a1f2',
                ]
            )
            ->assertRedirect(route('market-staff.payments.reservation', $reservationId))
            ->assertSessionHas('success');

        $paymentId = (int) DB::table('payment')->value('payment_id');
        $this->assertDatabaseHas('payment', [
            'payment_id' => $paymentId,
            'reservation_id' => $reservationId,
            'staff_id' => $reservationStaffId,
            'admin_id' => null,
            'processed_by_staff_id' => $processorStaffId,
            'payment_type' => 'Full Payment',
            'amount' => 750,
            'payment_status' => 'Paid',
        ]);
        $this->assertNotNull(DB::table('payment')->where('payment_id', $paymentId)->value('official_receipt_no'));

        $this->withSession(['market_staff_id' => $processorStaffId])
            ->get(route('market-staff.payments.show', $paymentId))
            ->assertOk()
            ->assertSeeText('Reservation Staff')
            ->assertSeeText('Riley Assigned')
            ->assertSeeText('Processed by')
            ->assertSeeText('Alex Processor');

        $this->withSession(['market_staff_id' => $processorStaffId])
            ->get(route('market-staff.payments.reservation', $reservationId))
            ->assertOk()
            ->assertSeeText('This reservation is fully paid')
            ->assertViewHas('balance', 0.0);
    }

    public function test_authorized_staff_cannot_record_payment_for_reservation_with_archived_stall(): void
    {
        Mail::fake();
        $staffId = $this->createStaff('Morgan', 'Archived');
        $vendorId = $this->createVendor($staffId, 'ArchivedPay');
        $stallId = $this->createStall($staffId, 'AR-01');
        $reservationId = $this->createReservation($vendorId, $staffId, 1000);
        $this->attachStall($reservationId, $stallId);

        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 1000,
            'number_of_months' => 2,
            'monthly_amount' => 500,
            'first_due_date' => '2027-01-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $installmentId = (int) DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2027-02-01',
            'amount_due' => 500,
            'amount_paid' => 0,
            'installment_status' => 'Upcoming',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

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

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.payments.store', $reservationId), [
                'payment_type' => 'Installment Payment',
                'payment_date' => '2026-12-12',
                'submission_token' => 'c82f7c36-5c0c-4c65-9e83-a872d018c395',
            ])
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

    public function test_installment_payment_creates_one_schedule_after_locking_the_stall(): void
    {
        $processorStaffId = $this->createStaff('Alex', 'Processor');
        $reservationStaffId = $this->createStaff('Riley', 'Assigned');
        $vendorId = $this->createVendor($processorStaffId, 'Schedule');
        $stallId = $this->createStall($processorStaffId, 'S-01');
        $reservationId = $this->createReservation($vendorId, $reservationStaffId, 12000);
        $this->attachStall($reservationId, $stallId);
        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update([
                'start_date' => '2027-01-01',
                'end_date' => '2028-01-01',
                'total_amount' => 12000,
            ]);
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallId)
            ->update([
                'rental_months' => 12,
                'monthly_rental_rate' => 1000,
                'rental_amount' => 12000,
            ]);
        $this->mockPaymentSideEffects();
        $transactionQueries = [];

        DB::listen(function (QueryExecuted $query) use (&$transactionQueries): void {
            if ($query->connection->transactionLevel() > 0) {
                $transactionQueries[] = strtolower($query->sql);
            }
        });

        $this->withSession(['market_staff_id' => $processorStaffId])
            ->post(route('market-staff.payments.store', $reservationId), [
                'payment_type' => 'Installment Payment',
                'payment_date' => '2026-12-12',
                'submission_token' => 'd251936d-55f5-4b1f-befa-b62859dfe871',
            ])
            ->assertRedirect(route('market-staff.payments.reservation', $reservationId))
            ->assertSessionHas('success');

        $stallLockIndex = null;
        $reservationLockIndex = null;

        foreach ($transactionQueries as $index => $sql) {
            if (
                $stallLockIndex === null
                && str_contains($sql, 'from "stall"')
                && str_contains($sql, 'stall_id')
                && str_contains($sql, '= ?')
                && str_contains($sql, 'limit 1')
            ) {
                $stallLockIndex = $index;
            }

            if (
                $reservationLockIndex === null
                && str_contains($sql, 'from "reservation"')
                && str_contains($sql, 'reservation_id')
                && str_contains($sql, '= ?')
            ) {
                $reservationLockIndex = $index;
            }
        }

        $this->assertNotNull($stallLockIndex);
        $this->assertNotNull($reservationLockIndex);
        $this->assertLessThan($reservationLockIndex, $stallLockIndex);
        $this->assertSame(1, DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame(12, DB::table('installment_schedule_items')->count());
        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'payment_type' => 'Installment Payment',
            'amount' => 1000,
        ]);
    }

    public function test_authorized_staff_can_record_partial_payment_for_shared_multi_staff_reservation(): void
    {
        $firstStaffId = $this->createStaff('Casey', 'First');
        $secondStaffId = $this->createStaff('Jordan', 'Second');
        $reservationStaffId = $this->createStaff('Taylor', 'Assigned');
        $vendorId = $this->createVendor($firstStaffId, 'SharedPay');
        $firstStallId = $this->createStall($firstStaffId, 'M-01');
        $secondStallId = $this->createStall($secondStaffId, 'M-02');
        $reservationId = $this->createReservation($vendorId, $reservationStaffId, 1000);
        $this->attachStall($reservationId, $firstStallId);
        $this->attachStall($reservationId, $secondStallId);
        DB::table('market_staff')
            ->where('staff_id', $reservationStaffId)
            ->update([
                'status' => 'Inactive',
                'activation_required' => true,
            ]);
        $this->mockPaymentSideEffects();

        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 1000,
            'number_of_months' => 2,
            'monthly_amount' => 500,
            'first_due_date' => '2027-01-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $firstInstallmentId = (int) DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2027-02-01',
            'amount_due' => 500,
            'amount_paid' => 0,
            'installment_status' => 'Upcoming',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('installment_schedule_items')->insert([
            'schedule_id' => $scheduleId,
            'installment_number' => 2,
            'due_date' => '2027-03-01',
            'amount_due' => 500,
            'amount_paid' => 0,
            'installment_status' => 'Upcoming',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withSession(['market_staff_id' => $firstStaffId])
            ->post(
                route('market-staff.payments.store', $reservationId),
                [
                    'payment_type' => 'Partial Payment',
                    'amount' => 200,
                    'payment_date' => '2026-12-12',
                    'submission_token' => 'd55c6934-f13d-4802-9dd4-0839ce1a102e',
                ]
            )
            ->assertRedirect(route('market-staff.payments.reservation', $reservationId))
            ->assertSessionHas('success');

        $paymentId = (int) DB::table('payment')->value('payment_id');
        $this->assertDatabaseHas('payment', [
            'payment_id' => $paymentId,
            'staff_id' => $reservationStaffId,
            'admin_id' => null,
            'processed_by_staff_id' => $firstStaffId,
            'payment_type' => 'Partial Payment',
            'amount' => 200,
            'official_receipt_no' => 'DRY GOODS-2026-12-0001',
        ]);
        $this->assertDatabaseHas('installment_schedule_items', [
            'installment_id' => $firstInstallmentId,
            'amount_paid' => 200,
            'installment_status' => 'Partially Paid',
        ]);

        $this->withSession(['market_staff_id' => $firstStaffId])
            ->get(route('market-staff.payments.reservation', $reservationId))
            ->assertOk()
            ->assertSeeText('M-01')
            ->assertDontSeeText('M-02')
            ->assertSeeText('DRY GOODS-2026-12-0001')
            ->assertSeeText('Casey First')
            ->assertViewHas('balance', 800.0);

        $this->withSession(['market_staff_id' => $secondStaffId])
            ->get(route('market-staff.payments.reservation', $reservationId))
            ->assertOk()
            ->assertSeeText('M-02')
            ->assertDontSeeText('M-01')
            ->assertSeeText('Casey First')
            ->assertViewHas('balance', 800.0);

        $this->withSession(['market_staff_id' => $secondStaffId])
            ->get(route('market-staff.payments.show', $paymentId))
            ->assertOk()
            ->assertSeeText('DRY GOODS-2026-12-0001');
    }

    public function test_unauthorized_staff_cannot_view_or_record_reservation_payments(): void
    {
        $ownerStaffId = $this->createStaff('Owner', 'Staff');
        $unauthorizedStaffId = $this->createStaff('Other', 'Staff');
        $vendorId = $this->createVendor($ownerStaffId, 'PrivatePay');
        $stallId = $this->createStall($ownerStaffId, 'P-01');
        $reservationId = $this->createReservation($vendorId, $ownerStaffId, 500);
        $this->attachStall($reservationId, $stallId);

        $this->withSession(['market_staff_id' => $unauthorizedStaffId])
            ->get(route('market-staff.payments.reservation', $reservationId))
            ->assertNotFound();

        $this->withSession(['market_staff_id' => $unauthorizedStaffId])
            ->post(
                route('market-staff.payments.store', $reservationId),
                [
                    'payment_type' => 'Full Payment',
                    'payment_date' => '2026-12-12',
                    'submission_token' => 'f91bc577-7dd2-4f4f-9f22-800e498bdc19',
                ]
            )
            ->assertNotFound();

        $this->assertSame(0, DB::table('payment')->count());
    }

    public function test_submitted_processor_or_assigned_staff_ids_are_rejected(): void
    {
        $processorStaffId = $this->createStaff('Verified', 'Processor');
        $reservationStaffId = $this->createStaff('Reservation', 'Staff');
        $vendorId = $this->createVendor($processorStaffId, 'ForgedPay');
        $stallId = $this->createStall($processorStaffId, 'X-01');
        $reservationId = $this->createReservation($vendorId, $reservationStaffId, 500);
        $this->attachStall($reservationId, $stallId);

        $this->withSession(['market_staff_id' => $processorStaffId])
            ->post(
                route('market-staff.payments.store', $reservationId),
                [
                    'payment_type' => 'Full Payment',
                    'payment_date' => '2026-12-12',
                    'submission_token' => '4588c07e-158d-40fd-99b5-fb2cb1f6c6d8',
                    'staff_id' => $reservationStaffId,
                    'processed_by_staff_id' => $reservationStaffId,
                ]
            )
            ->assertSessionHasErrors(['staff_id', 'processed_by_staff_id']);

        $this->assertSame(0, DB::table('payment')->count());
    }

    private function createStaff(string $firstName, string $lastName, string $status = 'Active'): int
    {
        return (int) DB::table('market_staff')->insertGetId([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'status' => $status,
            'username' => strtolower($firstName.'.'.$lastName),
            'password_hash' => 'not-displayed-hash',
            'must_change_password' => false,
        ]);
    }

    private function createVendor(?int $staffId, string $firstName): int
    {
        return (int) DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => $firstName,
            'last_name' => 'Merchant',
            'business_name' => $firstName.' Business',
            'status' => 'Active',
            'access_code' => 'secret-'.$firstName,
        ]);
    }

    private function createStall(int $staffId, string $stallNumber): int
    {
        return (int) DB::table('stall')->insertGetId([
            'staff_id' => $staffId,
            'stall_number' => $stallNumber,
            'stall_type' => 'Dry Goods',
            'stall_location' => 'East wing',
            'map_id' => 'GF-BLOCK-01-STALL-01',
        ]);
    }

    private function createReservation(int $vendorId, int $staffId, float $totalAmount): int
    {
        return (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'reservation_date' => '2026-12-01',
            'start_date' => '2026-12-01',
            'end_date' => null,
            'total_amount' => $totalAmount,
            'reservation_status' => 'Confirmed',
        ]);
    }

    private function attachStall(int $reservationId, int $stallId): void
    {
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => DB::table('stall')
                ->where('stall_id', $stallId)
                ->value('staff_id'),
            'start_date' => '2026-12-01',
            'end_date' => null,
            'rental_months' => 1,
            'rental_amount' => 500,
        ]);
    }

    private function createPayment(
        int $reservationId,
        int $staffId,
        float $amount,
        string $status,
        string $receipt,
        string $paymentDate = '2026-12-01'
    ): int {
        return (int) DB::table('payment')->insertGetId([
            'reservation_id' => $reservationId,
            'staff_id' => $staffId,
            'admin_id' => 1,
            'payment_type' => 'Installment Payment',
            'amount' => $amount,
            'payment_date' => $paymentDate,
            'payment_status' => $status,
            'official_receipt_no' => $receipt,
        ]);
    }

    private function mockPaymentSideEffects(): void
    {
        $this->mock(RentalPaymentNotificationService::class)
            ->shouldReceive('notifyPaymentAfterCommit')
            ->once();
        $this->mock(DelinquencyCaseService::class)
            ->shouldReceive('recordPaymentUpdatesAfterCommit')
            ->once();
    }
}
