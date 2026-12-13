<?php

namespace Tests\Feature;

use App\Models\MarketStaff;
use App\Notifications\MarketStaffNotification;
use App\Support\MarketStaffAssignmentNotifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AssignmentTransferNotificationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['vendor_documents.required' => ['Business Permit']]);
        DB::connection()->getPdo()->sqliteCreateFunction(
            'regexp',
            static fn (string $pattern, ?string $value): int => preg_match(
                '/'.$pattern.'/',
                (string) $value
            ) === 1 ? 1 : 0,
            2
        );

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('email', 100)->nullable()->unique();
            $table->string('contact_number', 11)->nullable();
            $table->string('status', 20)->default('Active');
            $table->timestamp('created_at')->nullable();
            $table->string('username', 50)->nullable()->unique();
            $table->string('password_hash', 255)->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->boolean('activation_required')->default(false);
        });

        Schema::create('market_staff_activation_tokens', function (Blueprint $table): void {
            $table->bigIncrements('activation_id');
            $table->integer('staff_id')->unique();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->string('delivery_status', 20)->default('queued');
            $table->unsignedSmallInteger('delivery_attempts')->default(0);
            $table->timestamp('last_attempted_at')->nullable();
            $table->string('last_delivery_error', 255)->nullable();
            $table->char('delivery_lease_owner', 36)->nullable();
            $table->char('delivery_lease_token_hash', 64)->nullable();
            $table->string('delivery_lease_recipient', 100)->nullable();
            $table->timestamp('delivery_lease_expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('first_name', 50);
            $table->string('middle_name', 50)->nullable();
            $table->string('last_name', 50);
            $table->string('business_name', 150);
            $table->string('business_type', 100)->nullable();
            $table->string('contact_number', 20)->unique();
            $table->string('email', 100)->nullable();
            $table->string('address', 255);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('access_code', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('vendor_document', function (Blueprint $table): void {
            $table->increments('document_id');
            $table->integer('vendor_id');
            $table->string('document_type', 100);
            $table->integer('quantity_required')->default(1);
            $table->integer('quantity_submitted')->default(0);
            $table->text('file_path')->nullable();
            $table->string('verification_status', 20)->default('Pending');
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->integer('staff_id');
            $table->string('stall_number', 20)->unique();
            $table->string('map_id', 100)->unique();
            $table->string('stall_location', 100)->nullable();
            $table->string('stall_type', 50)->nullable();
            $table->string('stall_status', 30)->nullable()->default('Available');
            $table->text('description')->nullable();
            $table->decimal('rental_price', 10, 2)->nullable();
            $table->boolean('is_archived')->default(false);
        });

        Schema::create('market_staff_blocks', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedTinyInteger('block_number')->unique();
            $table->integer('staff_id');
            $table->timestamps();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->date('reservation_date')->nullable();
            $table->string('reservation_status', 30)->default('Pending');
            $table->string('contract_finalization_status', 60)->nullable();
            $table->decimal('total_amount', 10, 2)->default(0);
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->string('staff_verification_status', 30)->default('Pending');
            $table->integer('staff_verified_by_id')->nullable();
            $table->string('staff_verified_by_name', 150)->nullable();
            $table->timestamp('staff_verified_at')->nullable();
            $table->text('staff_verification_remarks')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->primary(['reservation_id', 'stall_id']);
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->integer('staff_id')->nullable();
            $table->string('request_source', 20)->default('vendor');
            $table->integer('vendor_id');
            $table->string('request_status', 20)->default('Pending');
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->primary(['request_id', 'stall_id']);
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->integer('staff_id')->nullable();
            $table->integer('admin_id')->nullable();
            $table->integer('processed_by_staff_id')->nullable();
            $table->string('official_receipt_no')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
        });

        Schema::create('installment_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->integer('reservation_id');
            $table->decimal('total_amount', 10, 2)->default(0);
        });

        Schema::create('installment_schedule_items', function (Blueprint $table): void {
            $table->increments('installment_id');
            $table->integer('schedule_id');
            $table->decimal('amount_due', 10, 2)->default(0);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('installment_status', 30)->nullable();
        });

        Schema::create('additional_rental_charges', function (Blueprint $table): void {
            $table->increments('additional_charge_id');
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->decimal('rental_amount', 10, 2)->default(0);
            $table->decimal('amount_paid', 10, 2)->default(0);
        });

        Schema::create('additional_rental_charge_payments', function (Blueprint $table): void {
            $table->increments('additional_charge_payment_id');
            $table->integer('additional_charge_id');
            $table->integer('admin_id')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('official_receipt_no')->nullable();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->bigIncrements('audit_id');
            $table->string('actor_type', 20);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name', 150)->nullable();
            $table->string('action', 100);
            $table->string('module', 100);
            $table->text('description');
            $table->string('affected_record_id', 100)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $migration = require database_path('migrations/2026_12_08_160700_create_notifications_table.php');
        $migration->up();

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Test',
            'last_name' => 'Administrator',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('additional_rental_charge_payments');
        Schema::dropIfExists('additional_rental_charges');
        Schema::dropIfExists('installment_schedule_items');
        Schema::dropIfExists('installment_schedule');
        Schema::dropIfExists('payment');
        Schema::dropIfExists('reservation_request_stall');
        Schema::dropIfExists('reservation_requests');
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('market_staff_blocks');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('vendor_document');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('market_staff_activation_tokens');
        Schema::dropIfExists('market_staff');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_full_transfer_sends_one_aggregated_notification_to_each_staff_member(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createVendor($previous->staff_id, 'First');
        $this->createVendor($previous->staff_id, 'Second');
        $this->createStall($previous->staff_id, 'F-01', 'GF-BLOCK-01-STALL-01');
        $this->createStall($previous->staff_id, 'F-02', 'GF-BLOCK-02-STALL-02');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($previous->staff_id, 2);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertRedirect(route('admin.market-staff.show', $previous))
            ->assertSessionHas('success');

        $this->assertSame(1, $previous->notifications()->count());
        $this->assertSame(1, $replacement->notifications()->count());
        $this->assertSame('Inactive', $previous->fresh()->status);
        $this->assertSame('Active', $replacement->fresh()->status);

        $this->assertStringContainsString(
            '2 vendor(s), 2 stall(s), and 2 block(s)',
            $previous->notifications()->sole()->data['message']
        );
        $this->assertSame(
            'assignment.full_transfer.transferred_away',
            $previous->notifications()->sole()->data['event_type']
        );
        $this->assertSame(
            'assignment.full_transfer.received',
            $replacement->notifications()->sole()->data['event_type']
        );
        $this->assertNull($previous->notifications()->sole()->data['destination']);
        $this->assertNull($replacement->notifications()->sole()->data['destination']);
    }

    public function test_full_transfer_stores_the_previous_staff_notification_after_deactivation(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createBlock($previous->staff_id, 1);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('success');

        $this->assertSame('Inactive', $previous->fresh()->status);
        $this->assertSame(1, $previous->notifications()->count());
        $this->assertSame(
            'All responsibilities transferred',
            $previous->notifications()->sole()->data['title']
        );
    }

    public function test_full_transfer_moves_only_open_work_and_preserves_history_and_financial_records(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $other = $this->createStaff('Other');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $outgoingStall = $this->createStall(
            $previous->staff_id,
            'OPEN-01',
            'GF-BLOCK-01-STALL-01'
        );
        $otherStall = $this->createStall(
            $other->staff_id,
            'OPEN-02',
            'GF-BLOCK-02-STALL-02'
        );
        $finalizedStall = $this->createStall(
            $previous->staff_id,
            'FINAL-01',
            'GF-BLOCK-03-STALL-03'
        );

        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
            'total_amount' => 12000,
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => $reservationId,
                'stall_id' => $outgoingStall,
                'responsible_staff_id' => $previous->staff_id,
                'staff_verification_status' => 'Verified',
                'staff_verified_by_id' => $previous->staff_id,
                'staff_verified_by_name' => $previous->full_name,
                'staff_verified_at' => '2026-12-01 10:15:00',
                'staff_verification_remarks' => 'Previous verification remarks.',
            ],
            [
                'reservation_id' => $reservationId,
                'stall_id' => $otherStall,
                'responsible_staff_id' => $other->staff_id,
                'staff_verification_status' => 'Pending',
                'staff_verified_by_id' => null,
                'staff_verified_by_name' => null,
                'staff_verified_at' => null,
                'staff_verification_remarks' => null,
            ],
        ]);

        $finalizedReservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Finalized',
            'total_amount' => 24000,
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $finalizedReservationId,
            'stall_id' => $finalizedStall,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $previous->staff_id,
            'staff_verified_by_name' => $previous->full_name,
            'staff_verified_at' => '2026-12-02 10:15:00',
        ]);

        $pendingRequestId = DB::table('reservation_requests')->insertGetId([
            'staff_id' => $previous->staff_id,
            'request_source' => 'vendor',
            'vendor_id' => $vendorId,
            'request_status' => 'Pending',
        ]);
        DB::table('reservation_request_stall')->insert([
            [
                'request_id' => $pendingRequestId,
                'stall_id' => $outgoingStall,
                'responsible_staff_id' => $previous->staff_id,
            ],
            [
                'request_id' => $pendingRequestId,
                'stall_id' => $otherStall,
                'responsible_staff_id' => $other->staff_id,
            ],
        ]);
        $rejectedRequestId = DB::table('reservation_requests')->insertGetId([
            'staff_id' => $previous->staff_id,
            'request_source' => 'vendor',
            'vendor_id' => $vendorId,
            'request_status' => 'Rejected',
        ]);
        DB::table('reservation_request_stall')->insert([
            'request_id' => $rejectedRequestId,
            'stall_id' => $finalizedStall,
            'responsible_staff_id' => $previous->staff_id,
        ]);

        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => $previous->staff_id,
            'admin_id' => 1,
            'processed_by_staff_id' => $previous->staff_id,
            'official_receipt_no' => 'OR-TRANSFER-001',
            'amount' => 1250,
        ]);
        DB::table('installment_schedule')->insert([
            'reservation_id' => $reservationId,
            'total_amount' => 12000,
        ]);
        DB::table('installment_schedule_items')->insert([
            'schedule_id' => 1,
            'amount_due' => 1000,
            'amount_paid' => 250,
            'installment_status' => 'Partial',
        ]);
        $additionalChargeId = DB::table('additional_rental_charges')->insertGetId([
            'reservation_id' => $reservationId,
            'stall_id' => $finalizedStall,
            'rental_amount' => 500,
            'amount_paid' => 100,
        ]);
        DB::table('additional_rental_charge_payments')->insert([
            'additional_charge_id' => $additionalChargeId,
            'admin_id' => 1,
            'amount' => 100,
            'official_receipt_no' => 'OR-ADDITIONAL-001',
        ]);

        $this->adminSession()
            ->get(route('admin.market-staff.show', $previous))
            ->assertOk()
            ->assertSeeText('1 pending request-stall assignment(s)')
            ->assertSeeText('1 unfinalized reservation-stall assignment(s)');

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('success');

        $this->assertSame('Inactive', $previous->fresh()->status);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $outgoingStall,
            'staff_id' => $replacement->staff_id,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $otherStall,
            'staff_id' => $other->staff_id,
        ]);
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $reservationId,
            'staff_id' => $previous->staff_id,
            'total_amount' => 12000,
        ]);
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $finalizedReservationId,
            'staff_id' => $previous->staff_id,
            'total_amount' => 24000,
        ]);
        $this->assertDatabaseHas('reservation_requests', [
            'request_id' => $pendingRequestId,
            'staff_id' => $previous->staff_id,
            'request_status' => 'Pending',
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => $pendingRequestId,
            'stall_id' => $outgoingStall,
            'responsible_staff_id' => $replacement->staff_id,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => $pendingRequestId,
            'stall_id' => $otherStall,
            'responsible_staff_id' => $other->staff_id,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => $rejectedRequestId,
            'stall_id' => $finalizedStall,
            'responsible_staff_id' => $previous->staff_id,
        ]);

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $outgoingStall,
            'responsible_staff_id' => $replacement->staff_id,
            'staff_verification_status' => 'Pending',
            'staff_verified_by_id' => null,
            'staff_verified_by_name' => null,
            'staff_verified_at' => null,
            'staff_verification_remarks' => null,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $otherStall,
            'responsible_staff_id' => $other->staff_id,
            'staff_verification_status' => 'Pending',
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $finalizedReservationId,
            'stall_id' => $finalizedStall,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verified_by_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
        ]);

        $verificationAudit = DB::table('audit_logs')
            ->where('action', 'reservation_stall_responsibility_transferred')
            ->where('affected_record_id', (string) $reservationId)
            ->sole();
        $this->assertSame('admin', $verificationAudit->actor_type);
        $this->assertSame(1, (int) $verificationAudit->actor_id);
        $this->assertStringContainsString('Previous verification remarks.', $verificationAudit->description);
        $this->assertStringContainsString('2026-12-01T02:15:00.000000Z', $verificationAudit->description);
        $this->assertNotNull($verificationAudit->created_at);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'reservation_request_stall_responsibility_transferred',
            'affected_record_id' => (string) $pendingRequestId,
        ]);
        $this->assertStringContainsString(
            'Original request coordinator remains Market Staff ID #'.$previous->staff_id,
            DB::table('audit_logs')
                ->where('action', 'reservation_request_stall_responsibility_transferred')
                ->where('affected_record_id', (string) $pendingRequestId)
                ->value('description')
        );

        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'staff_id' => $previous->staff_id,
            'admin_id' => 1,
            'processed_by_staff_id' => $previous->staff_id,
            'official_receipt_no' => 'OR-TRANSFER-001',
            'amount' => 1250,
        ]);
        $this->assertSame(1, DB::table('payment')->count());
        $this->assertDatabaseHas('installment_schedule', [
            'reservation_id' => $reservationId,
            'total_amount' => 12000,
        ]);
        $this->assertDatabaseHas('installment_schedule_items', [
            'schedule_id' => 1,
            'amount_due' => 1000,
            'amount_paid' => 250,
            'installment_status' => 'Partial',
        ]);
        $this->assertDatabaseHas('additional_rental_charges', [
            'additional_charge_id' => $additionalChargeId,
            'amount_paid' => 100,
        ]);
        $this->assertDatabaseHas('additional_rental_charge_payments', [
            'additional_charge_id' => $additionalChargeId,
            'official_receipt_no' => 'OR-ADDITIONAL-001',
            'amount' => 100,
        ]);
    }

    public function test_missing_or_inactive_replacement_keeps_outgoing_staff_active(): void
    {
        $previous = $this->createStaff('Previous');
        $inactive = $this->createStaff('Inactive', 'Inactive');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous))
            ->assertSessionHasErrors('replacement_staff_id');

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $previous->staff_id,
            ])
            ->assertSessionHas('error');

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $inactive->staff_id,
            ])
            ->assertSessionHas('error');

        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertSame(0, DB::table('audit_logs')->count());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_failure_after_responsibility_updates_rolls_back_the_entire_transfer(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $stallId = $this->createStall(
            $previous->staff_id,
            'ROLLBACK-01',
            'GF-BLOCK-01-STALL-01'
        );
        $this->createBlock($previous->staff_id, 1);
        $requestId = DB::table('reservation_requests')->insertGetId([
            'staff_id' => $previous->staff_id,
            'request_source' => 'vendor',
            'vendor_id' => $vendorId,
            'request_status' => 'Pending',
        ]);
        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $previous->staff_id,
            'staff_verified_by_name' => $previous->full_name,
            'staff_verified_at' => '2026-12-01 10:15:00',
            'staff_verification_remarks' => 'Keep if rollback occurs.',
        ]);

        DB::unprepared(
            'CREATE TRIGGER reject_staff_deactivation BEFORE UPDATE OF status ON market_staff '
            ."WHEN OLD.staff_id = {$previous->staff_id} "
            ."BEGIN SELECT RAISE(ABORT, 'deactivation rejected'); END"
        );

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('error');

        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $previous->staff_id,
            'staff_verification_remarks' => 'Keep if rollback occurs.',
        ]);
        $this->assertSame(0, DB::table('audit_logs')->count());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_selected_block_transfer_notifies_both_staff_with_block_and_record_counts(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($previous->staff_id, 2);

        $firstStall = $this->createStall($previous->staff_id, 'S-01', 'GF-BLOCK-01-STALL-01');
        $secondStall = $this->createStall($previous->staff_id, 'S-02', 'GF-BLOCK-02-STALL-02');
        $thirdStall = $this->createStall($previous->staff_id, 'S-03', 'GF-BLOCK-02-STALL-03');
        $firstVendor = $this->createVendor($previous->staff_id, 'First');
        $secondVendor = $this->createVendor($previous->staff_id, 'Second');
        $this->attachVendorStalls($previous->staff_id, $firstVendor, [$firstStall, $secondStall]);
        $this->attachVendorStalls($previous->staff_id, $secondVendor, [$thirdStall]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [2, 1],
            ])
            ->assertRedirect(route('admin.market-staff.show', $previous))
            ->assertSessionHas('success');

        $this->assertSame(1, $previous->notifications()->count());
        $this->assertSame(1, $replacement->notifications()->count());

        foreach ([$previous, $replacement] as $staff) {
            $message = $staff->notifications()->sole()->data['message'];
            $this->assertStringContainsString('Blocks 1, 2', $message);
            $this->assertStringContainsString('3 stall(s)', $message);
            $this->assertStringContainsString('2 vendor(s)', $message);
            $this->assertNull($staff->notifications()->sole()->data['destination']);
        }

        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame('Active', $replacement->fresh()->status);
    }

    public function test_selected_block_transfer_moves_open_responsibilities_and_preserves_finalized_and_payment_history(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $this->createBlock($previous->staff_id, 1);
        $stallId = $this->createStall(
            $previous->staff_id,
            'OPEN-01',
            'GF-BLOCK-01-STALL-01'
        );

        $requestId = DB::table('reservation_requests')->insertGetId([
            'staff_id' => $previous->staff_id,
            'request_source' => 'vendor',
            'vendor_id' => $vendorId,
            'request_status' => 'Pending',
        ]);
        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);

        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
            'total_amount' => 12000,
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $previous->staff_id,
            'staff_verified_by_name' => $previous->full_name,
            'staff_verified_at' => '2026-12-01 10:15:00',
            'staff_verification_remarks' => 'Old verification must remain in audit history.',
        ]);
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => $previous->staff_id,
            'admin_id' => 1,
            'processed_by_staff_id' => $previous->staff_id,
            'official_receipt_no' => 'OR-SELECTED-001',
            'amount' => 1250,
        ]);
        DB::table('installment_schedule')->insert([
            'reservation_id' => $reservationId,
            'total_amount' => 12000,
        ]);
        DB::table('installment_schedule_items')->insert([
            'schedule_id' => 1,
            'amount_due' => 1000,
            'amount_paid' => 250,
            'installment_status' => 'Partial',
        ]);
        $additionalChargeId = DB::table('additional_rental_charges')->insertGetId([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'rental_amount' => 500,
            'amount_paid' => 100,
        ]);
        $additionalChargePaymentId = DB::table('additional_rental_charge_payments')->insertGetId([
            'additional_charge_id' => $additionalChargeId,
            'admin_id' => 1,
            'amount' => 100,
            'official_receipt_no' => 'OR-ADDITIONAL-001',
        ]);

        $finalizedReservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Finalized',
            'total_amount' => 24000,
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $finalizedReservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $previous->staff_id,
            'staff_verified_by_name' => $previous->full_name,
            'staff_verified_at' => '2026-12-02 10:15:00',
        ]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1],
            ])
            ->assertSessionHas('success');

        $transferNotification = $replacement->notifications()->sole()->data['message'];
        $this->assertStringContainsString('1 pending request-stall responsibility(ies)', $transferNotification);
        $this->assertStringContainsString('1 unfinalized reservation-stall responsibility(ies)', $transferNotification);

        $this->assertDatabaseHas('reservation_requests', [
            'request_id' => $requestId,
            'staff_id' => $previous->staff_id,
            'request_status' => 'Pending',
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $replacement->staff_id,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $replacement->staff_id,
            'staff_verification_status' => 'Pending',
            'staff_verified_by_id' => null,
            'staff_verified_by_name' => null,
            'staff_verified_at' => null,
            'staff_verification_remarks' => null,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $finalizedReservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
        ]);
        $this->assertStringContainsString(
            'Old verification must remain in audit history.',
            DB::table('audit_logs')
                ->where('action', 'reservation_stall_responsibility_transferred')
                ->where('affected_record_id', (string) $reservationId)
                ->value('description')
        );
        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'staff_id' => $previous->staff_id,
            'admin_id' => 1,
            'processed_by_staff_id' => $previous->staff_id,
            'official_receipt_no' => 'OR-SELECTED-001',
            'amount' => 1250,
        ]);
        $this->assertDatabaseHas('installment_schedule', [
            'reservation_id' => $reservationId,
            'total_amount' => 12000,
        ]);
        $this->assertDatabaseHas('installment_schedule_items', [
            'schedule_id' => 1,
            'amount_due' => 1000,
            'amount_paid' => 250,
            'installment_status' => 'Partial',
        ]);
        $this->assertDatabaseHas('additional_rental_charges', [
            'additional_charge_id' => $additionalChargeId,
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'rental_amount' => 500,
            'amount_paid' => 100,
        ]);
        $this->assertDatabaseHas('additional_rental_charge_payments', [
            'additional_charge_payment_id' => $additionalChargePaymentId,
            'additional_charge_id' => $additionalChargeId,
            'admin_id' => 1,
            'amount' => 100,
            'official_receipt_no' => 'OR-ADDITIONAL-001',
        ]);
        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame('Active', $replacement->fresh()->status);
    }

    public function test_selected_block_transfer_rolls_back_all_changes_when_a_late_responsibility_update_fails(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $this->createBlock($previous->staff_id, 1);
        $stallId = $this->createStall(
            $previous->staff_id,
            'ROLLBACK-01',
            'GF-BLOCK-01-STALL-01'
        );
        $requestId = DB::table('reservation_requests')->insertGetId([
            'staff_id' => $previous->staff_id,
            'request_source' => 'vendor',
            'vendor_id' => $vendorId,
            'request_status' => 'Pending',
        ]);
        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);

        DB::unprepared(
            'CREATE TRIGGER reject_selected_request_transfer BEFORE UPDATE ON reservation_request_stall '
            ."BEGIN SELECT RAISE(ABORT, 'request responsibility update rejected'); END"
        );

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1],
            ])
            ->assertSessionHas('error');

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('market_staff_blocks', [
            'staff_id' => $previous->staff_id,
            'block_number' => 1,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);
        $this->assertSame(0, DB::table('audit_logs')->count());
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame('Active', $replacement->fresh()->status);
    }

    public function test_selected_block_transfer_preserves_other_staff_assignments_on_a_multi_staff_reservation(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $otherStaff = $this->createStaff('Other');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($otherStaff->staff_id, 2);
        $selectedStallId = $this->createStall(
            $previous->staff_id,
            'SELECTED-01',
            'GF-BLOCK-01-STALL-01'
        );
        $unselectedStallId = $this->createStall(
            $otherStaff->staff_id,
            'UNSELECTED-01',
            'GF-BLOCK-02-STALL-01'
        );
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
            'total_amount' => 12000,
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => $reservationId,
                'stall_id' => $selectedStallId,
                'responsible_staff_id' => $previous->staff_id,
                'staff_verification_status' => 'Verified',
                'staff_verified_by_id' => $previous->staff_id,
            ],
            [
                'reservation_id' => $reservationId,
                'stall_id' => $unselectedStallId,
                'responsible_staff_id' => $otherStaff->staff_id,
                'staff_verification_status' => 'Verified',
                'staff_verified_by_id' => $otherStaff->staff_id,
            ],
        ]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1],
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $selectedStallId,
            'responsible_staff_id' => $replacement->staff_id,
            'staff_verification_status' => 'Pending',
            'staff_verified_by_id' => null,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $unselectedStallId,
            'responsible_staff_id' => $otherStaff->staff_id,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $otherStaff->staff_id,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $unselectedStallId,
            'staff_id' => $otherStaff->staff_id,
        ]);
        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
        ]);
    }

    public function test_selected_block_transfer_rejects_duplicate_and_unassigned_block_selections(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createBlock($previous->staff_id, 1);

        $route = route('admin.market-staff.transfer-selected-blocks', $previous);
        $this->adminSession()
            ->patch($route, [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1, 1],
            ])
            ->assertSessionHasErrors(['selected_blocks.1']);

        $this->adminSession()
            ->patch($route, [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [2],
            ])
            ->assertSessionHas('error');

        $this->assertDatabaseHas('market_staff_blocks', [
            'staff_id' => $previous->staff_id,
            'block_number' => 1,
        ]);
        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame('Active', $replacement->fresh()->status);
    }

    public function test_both_transfer_workflows_reject_a_replacement_who_has_not_activated_their_account(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $replacement->update(['activation_required' => true]);
        $this->createVendor($previous->staff_id, 'Vendor');
        $this->createBlock($previous->staff_id, 1);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('error');

        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame('Active', $replacement->fresh()->status);
        $this->assertSame(
            $previous->staff_id,
            DB::table('vendor')->value('staff_id')
        );

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1],
            ])
            ->assertSessionHas('error');

        $this->assertDatabaseHas('market_staff_blocks', [
            'staff_id' => $previous->staff_id,
            'block_number' => 1,
        ]);
        $this->assertSame('Active', $previous->fresh()->status);

        $replacement->update([
            'activation_required' => false,
            'status' => 'Inactive',
        ]);
        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('error');
        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1],
            ])
            ->assertSessionHas('error');

        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame('Inactive', $replacement->fresh()->status);
        $this->assertDatabaseHas('market_staff_blocks', [
            'staff_id' => $previous->staff_id,
            'block_number' => 1,
        ]);
    }

    public function test_vendor_reassignment_notifies_previous_and_new_staff(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $unrelated = $this->createStaff('Unrelated');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');

        $this->adminSession()
            ->put(route('admin.vendors.update', $vendorId), [
                ...$this->vendorData($replacement->staff_id),
                'notification_recipient_id' => $unrelated->staff_id,
            ])
            ->assertRedirect(route('admin.vendors.edit', $vendorId))
            ->assertSessionHas('success');

        $this->assertSame(
            'vendor.assignment.transferred_away',
            $previous->notifications()->sole()->data['event_type']
        );
        $this->assertSame(
            'vendor.assignment.received',
            $replacement->notifications()->sole()->data['event_type']
        );
        $this->assertStringContainsString(
            'VEN-',
            $replacement->notifications()->sole()->data['message']
        );
        $this->assertNull($replacement->notifications()->sole()->data['destination']);
        $this->assertSame(0, $unrelated->notifications()->count());
    }

    public function test_vendor_reassignment_from_null_only_notifies_the_new_staff_member(): void
    {
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor(null, 'Unassigned');

        $this->adminSession()
            ->put(route('admin.vendors.update', $vendorId), $this->vendorData($replacement->staff_id))
            ->assertRedirect(route('admin.vendors.edit', $vendorId))
            ->assertSessionHas('success');

        $this->assertSame(0, DB::table('notifications')
            ->where('notifiable_id', 0)
            ->count());
        $this->assertSame(1, $replacement->notifications()->count());
        $this->assertSame(
            'vendor.assignment.received',
            $replacement->notifications()->sole()->data['event_type']
        );
    }

    public function test_vendor_reassignment_to_the_same_staff_does_not_notify(): void
    {
        $staff = $this->createStaff('Assigned');
        $vendorId = $this->createVendor($staff->staff_id, 'Vendor');

        $this->adminSession()
            ->put(route('admin.vendors.update', $vendorId), $this->vendorData($staff->staff_id))
            ->assertRedirect(route('admin.vendors.edit', $vendorId))
            ->assertSessionHas('success');

        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_stall_reassignment_notifies_previous_and_new_staff_with_destination_block(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($replacement->staff_id, 2);
        $stallId = $this->createStall($previous->staff_id, 'STALL-01', 'GF-BLOCK-01-STALL-01');

        $this->adminSession()
            ->put(route('admin.stalls.update', $stallId), $this->stallData(
                'STALL-01',
                'GF-BLOCK-02-STALL-01'
            ))
            ->assertRedirect(route('admin.stalls.index'))
            ->assertSessionHas('success');

        $this->assertSame(
            'stall.assignment.transferred_away',
            $previous->notifications()->sole()->data['event_type']
        );
        $this->assertSame(
            'stall.assignment.received',
            $replacement->notifications()->sole()->data['event_type']
        );
        $this->assertStringContainsString('STALL-01', $replacement->notifications()->sole()->data['message']);
        $this->assertStringContainsString('Block 2', $replacement->notifications()->sole()->data['message']);
        $this->assertNull($replacement->notifications()->sole()->data['destination']);
    }

    public function test_stall_reassignment_rejects_an_active_but_unactivated_block_owner(): void
    {
        $previous = $this->createStaff('Previous');
        $unactivated = $this->createStaff('Unactivated');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($unactivated->staff_id, 2);
        DB::table('market_staff')
            ->where('staff_id', $unactivated->staff_id)
            ->update(['activation_required' => true]);
        $stallId = $this->createStall(
            $previous->staff_id,
            'STALL-UNACTIVATED',
            'GF-BLOCK-01-STALL-01'
        );

        $this->adminSession()
            ->from(route('admin.stalls.index'))
            ->put(route('admin.stalls.update', $stallId), $this->stallData(
                'STALL-UNACTIVATED',
                'GF-BLOCK-02-STALL-01'
            ))
            ->assertRedirect(route('admin.stalls.index'))
            ->assertSessionHasErrors('map_id');

        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => $previous->staff_id,
            'map_id' => 'GF-BLOCK-01-STALL-01',
        ]);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_stall_block_change_without_a_staff_assignment_change_does_not_notify(): void
    {
        $staff = $this->createStaff('Assigned');
        $this->createBlock($staff->staff_id, 1);
        $this->createBlock($staff->staff_id, 2);
        $stallId = $this->createStall($staff->staff_id, 'STALL-01', 'GF-BLOCK-01-STALL-01');

        $this->adminSession()
            ->put(route('admin.stalls.update', $stallId), $this->stallData(
                'STALL-01',
                'GF-BLOCK-02-STALL-01'
            ))
            ->assertRedirect(route('admin.stalls.index'))
            ->assertSessionHas('success');

        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_stall_block_change_is_blocked_when_linked_operational_responsibilities_would_become_stale(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($replacement->staff_id, 2);
        $stallId = $this->createStall(
            $previous->staff_id,
            'STALL-LINKED',
            'GF-BLOCK-01-STALL-01'
        );
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $requestId = DB::table('reservation_requests')->insertGetId([
            'staff_id' => $previous->staff_id,
            'request_source' => 'staff',
            'vendor_id' => $vendorId,
            'request_status' => 'Pending',
        ]);
        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Pending',
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);

        $this->adminSession()
            ->from(route('admin.stalls.index'))
            ->put(route('admin.stalls.update', $stallId), $this->stallData(
                'STALL-LINKED',
                'GF-BLOCK-02-STALL-01'
            ))
            ->assertRedirect(route('admin.stalls.index'))
            ->assertSessionHasErrors('map_id');

        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => $previous->staff_id,
            'map_id' => 'GF-BLOCK-01-STALL-01',
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_assignment_notifications_are_self_contained_and_have_no_record_destination(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createVendor($previous->staff_id, 'Vendor');

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('success');

        $response = $this->withSession(['market_staff_id' => $replacement->staff_id])
            ->get(route('market-staff.notifications.index'))
            ->assertOk()
            ->assertSeeText('All responsibilities received')
            ->assertSeeText('1 vendor(s), 0 stall(s), and 0 block(s)')
            ->assertDontSee('href="/market-staff/my-vendors/', false)
            ->assertDontSee('href="/market-staff/my-stalls/', false);

        $this->assertSame(1, $response->viewData('notifications')->total());
        $this->assertNull($replacement->notifications()->sole()->data['destination']);
    }

    public function test_failed_bulk_transfer_rolls_back_assignments_and_sends_no_notifications(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $stallId = $this->createStall($previous->staff_id, 'STALL-01', 'GF-BLOCK-01-STALL-01');
        $this->createBlock($previous->staff_id, 1);

        DB::unprepared(
            'CREATE TRIGGER reject_block_transfer BEFORE UPDATE ON market_staff_blocks '
            ."BEGIN SELECT RAISE(ABORT, 'block transfer rejected'); END"
        );

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('error');

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('market_staff_blocks', [
            'staff_id' => $previous->staff_id,
            'block_number' => 1,
        ]);
        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_after_commit_notifications_are_discarded_when_the_transaction_rolls_back(): void
    {
        $staff = $this->createStaff('Recipient');
        $notification = new MarketStaffNotification(
            eventType: 'assignment.test.received',
            title: 'Assignment received',
            message: 'A test assignment was received.',
        );

        try {
            DB::transaction(function () use ($staff, $notification): void {
                app(MarketStaffAssignmentNotifier::class)->afterCommit([
                    ['staff_id' => $staff->staff_id, 'notification' => $notification],
                ]);

                throw new \RuntimeException('Force transaction rollback.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $staff->notifications()->count());
    }

    public function test_duplicate_recipient_ids_only_receive_one_notification(): void
    {
        $staff = $this->createStaff('Recipient');
        $notification = new MarketStaffNotification(
            eventType: 'assignment.test.received',
            title: 'Assignment received',
            message: 'A test assignment was received.',
        );

        app(MarketStaffAssignmentNotifier::class)->afterCommit([
            ['staff_id' => $staff->staff_id, 'notification' => $notification],
            ['staff_id' => $staff->staff_id, 'notification' => $notification],
        ]);

        $this->assertSame(1, $staff->notifications()->count());
    }

    public function test_notification_storage_failure_does_not_fail_a_successful_transfer(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');

        DB::unprepared(
            'CREATE TRIGGER reject_notifications BEFORE INSERT ON notifications '
            ."BEGIN SELECT RAISE(ABORT, 'notification storage unavailable'); END"
        );

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertRedirect(route('admin.market-staff.show', $previous))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => $replacement->staff_id,
        ]);
        $this->assertSame('Inactive', $previous->fresh()->status);
    }

    public function test_inactive_previous_vendor_owner_receives_a_stored_notification(): void
    {
        $previous = $this->createStaff('Previous', 'Inactive');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');

        $this->adminSession()
            ->put(route('admin.vendors.update', $vendorId), $this->vendorData($replacement->staff_id))
            ->assertRedirect(route('admin.vendors.edit', $vendorId))
            ->assertSessionHas('success');

        $this->assertSame(1, $previous->notifications()->count());
        $this->assertSame(
            'vendor.assignment.transferred_away',
            $previous->notifications()->sole()->data['event_type']
        );
    }

    private function adminSession(): static
    {
        return $this->withSession(['admin_id' => 1]);
    }

    private function createStaff(string $firstName, string $status = 'Active'): MarketStaff
    {
        return MarketStaff::query()->create([
            'first_name' => $firstName,
            'last_name' => 'Staff',
            'status' => $status,
            'created_at' => now(),
        ]);
    }

    private function createVendor(?int $staffId, string $name): int
    {
        return (int) DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => $name,
            'last_name' => 'Merchant',
            'business_name' => $name.' Business',
            'contact_number' => '09'.str_pad((string) DB::table('vendor')->count(), 9, '0', STR_PAD_LEFT),
            'address' => 'Market address',
            'status' => 'Pending',
        ]);
    }

    private function createStall(int $staffId, string $number, string $mapId): int
    {
        return (int) DB::table('stall')->insertGetId([
            'staff_id' => $staffId,
            'stall_number' => $number,
            'map_id' => $mapId,
            'stall_type' => 'GROCERY',
            'stall_status' => 'Available',
        ]);
    }

    private function createBlock(int $staffId, int $blockNumber): void
    {
        DB::table('market_staff_blocks')->insert([
            'staff_id' => $staffId,
            'block_number' => $blockNumber,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<int>  $stallIds
     */
    private function attachVendorStalls(int $staffId, int $vendorId, array $stallIds): void
    {
        $reservationId = (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'reservation_date' => now()->toDateString(),
        ]);

        foreach ($stallIds as $stallId) {
            DB::table('reservation_stall')->insert([
                'reservation_id' => $reservationId,
                'stall_id' => $stallId,
            ]);
        }
    }

    private function vendorData(int $staffId): array
    {
        return [
            'staff_id' => $staffId,
            'first_name' => 'Vendor',
            'last_name' => 'Merchant',
            'business_name' => 'Vendor Business',
            'contact_number' => '09123456789',
            'address' => 'Market address',
            'status' => 'Pending',
        ];
    }

    private function stallData(string $stallNumber, string $mapId): array
    {
        return [
            'stall_number' => $stallNumber,
            'map_id' => $mapId,
            'stall_location' => 'Ground Floor',
            'stall_type' => 'GROCERY',
            'stall_status' => 'Available',
        ];
    }
}
