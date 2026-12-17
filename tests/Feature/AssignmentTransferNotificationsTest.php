<?php

namespace Tests\Feature;

use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Notifications\MarketStaffNotification;
use App\Services\RentalSummaryReviewService;
use App\Support\MarketStaffAssignmentNotifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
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
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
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
            $table->unsignedSmallInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->nullable();
            $table->primary(['reservation_id', 'stall_id']);
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->integer('staff_id')->nullable();
            $table->string('request_source', 20)->default('vendor');
            $table->integer('vendor_id');
            $table->string('request_status', 20)->default('Pending');
            $table->integer('reservation_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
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
            $table->string('payment_status', 30)->default('Recorded');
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

        Schema::create('vendor_approval_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->string('request_type', 20);
            $table->integer('staff_id');
            $table->integer('vendor_id')->nullable();
            $table->string('status', 20)->default('Pending');
        });

        Schema::create('delinquency_cases', function (Blueprint $table): void {
            $table->bigIncrements('case_id');
            $table->integer('vendor_id');
            $table->integer('reservation_id');
            $table->unsignedInteger('installment_id')->nullable();
            $table->string('case_status', 40)->default('Open');
            $table->integer('assigned_admin_id')->nullable();
            $table->integer('operational_staff_id')->nullable();
            $table->decimal('current_outstanding_balance', 12, 2)->default(0);
            $table->date('original_due_date')->nullable();
            $table->date('grace_period_expires_on')->nullable();
            $table->timestamps();
        });

        Schema::create('rental_summary_review_cycles', function (Blueprint $table): void {
            $table->bigIncrements('cycle_id');
            $table->integer('reservation_id');
            $table->unsignedInteger('cycle_number');
            $table->string('status', 50)->default('Awaiting Staff Endorsements');
            $table->integer('admin_id')->nullable();
            $table->string('admin_name', 150)->nullable();
            $table->text('admin_remarks')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('vendor_notification_status', 20)->default('Pending');
            $table->timestamp('vendor_notification_attempted_at')->nullable();
            $table->timestamp('vendor_notification_sent_at')->nullable();
            $table->text('vendor_notification_error')->nullable();
            $table->timestamps();
        });

        Schema::create('rental_summary_staff_endorsements', function (Blueprint $table): void {
            $table->bigIncrements('endorsement_id');
            $table->unsignedBigInteger('cycle_id');
            $table->integer('staff_id');
            $table->string('staff_name', 150);
            $table->unsignedInteger('version')->default(1);
            $table->text('remarks');
            $table->json('scope_snapshot');
            $table->timestamp('submitted_at');
            $table->timestamps();
        });

        Schema::create('rental_summary_endorsement_stalls', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('endorsement_id');
            $table->integer('stall_id');
            $table->string('stall_number', 20);
            $table->string('map_id', 100)->nullable();
            $table->timestamps();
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
        Schema::dropIfExists('rental_summary_endorsement_stalls');
        Schema::dropIfExists('rental_summary_staff_endorsements');
        Schema::dropIfExists('rental_summary_review_cycles');
        Schema::dropIfExists('delinquency_cases');
        Schema::dropIfExists('vendor_approval_requests');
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

    public function test_staff_details_render_one_transfer_section_with_isolated_mode_forms(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createBlock($previous->staff_id, 1);

        $response = $this->adminSession()
            ->get(route('admin.market-staff.show', $previous))
            ->assertOk()
            ->assertSeeText('Transfer Responsibilities')
            ->assertSeeText('Option A: Transfer All Responsibilities and Deactivate')
            ->assertSeeText('Option B: Transfer Selected Blocks')
            ->assertSeeText('deactivated only after the transfer succeeds')
            ->assertSeeText('Both the outgoing and destination staff accounts remain Active');

        $html = (string) $response->getContent();
        $this->assertSame(1, preg_match_all('/<section\b[^>]*data-responsibility-transfer/', $html));
        $this->assertSame(1, preg_match(
            '/<form\b(?=[^>]*data-transfer-form="full")[^>]*>.*?<\/form>/s',
            $html,
            $fullFormMatch
        ));
        $this->assertSame(1, preg_match(
            '/<form\b(?=[^>]*data-transfer-form="selected")[^>]*>.*?<\/form>/s',
            $html,
            $selectedFormMatch
        ));

        $fullForm = $fullFormMatch[0];
        $selectedForm = $selectedFormMatch[0];

        $this->assertStringContainsString(
            'action="'.route('admin.market-staff.transfer-responsibilities', $previous).'"',
            $fullForm
        );
        $this->assertStringContainsString(
            'action="'.route('admin.market-staff.transfer-selected-blocks', $previous).'"',
            $selectedForm
        );
        $this->assertStringContainsString('name="block_replacements[1]"', $fullForm);
        $this->assertStringNotContainsString('name="selected_blocks[]"', $fullForm);
        $this->assertStringContainsString('name="selected_blocks[]"', $selectedForm);
        $this->assertStringNotContainsString('name="block_replacements[1]"', $selectedForm);
        $this->assertStringNotContainsString('name="delinquency_replacements[', $selectedForm);
        $this->assertStringContainsString('name="transfer_scope" value="full"', $fullForm);
        $this->assertStringContainsString('name="transfer_scope" value="selected"', $selectedForm);
        $this->assertStringContainsString('data-confirm-message=', $fullForm);
        $this->assertStringContainsString('data-confirm-message=', $selectedForm);
        $this->assertSame(2, substr_count($html, 'window.confirm('));
        $this->assertMatchesRegularExpression('/<select id="transfer_scope"[^>]*disabled>/s', $html);

        $this->assertSame(1, preg_match(
            '/<div\b(?=[^>]*data-transfer-mode-panel="full")[^>]*>/',
            $html,
            $defaultFullPanelMatch
        ));
        $this->assertSame(1, preg_match(
            '/<div\b(?=[^>]*data-transfer-mode-panel="selected")[^>]*>/',
            $html,
            $defaultSelectedPanelMatch
        ));
        $this->assertStringNotContainsString('hidden', $defaultFullPanelMatch[0]);
        $this->assertStringContainsString('hidden', $defaultSelectedPanelMatch[0]);

        $selectedModeResponse = $this->withSession([
            'admin_id' => 1,
            '_old_input' => [
                'transfer_scope' => 'selected',
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => ['1'],
            ],
        ])->get(route('admin.market-staff.show', $previous))->assertOk();
        $selectedModeHtml = (string) $selectedModeResponse->getContent();
        $this->assertSame(1, preg_match(
            '/<form\b(?=[^>]*data-transfer-form="full")[^>]*>.*?<\/form>/s',
            $selectedModeHtml,
            $selectedModeFullFormMatch
        ));

        $this->assertSame(1, preg_match(
            '/<div\b(?=[^>]*data-transfer-mode-panel="full")[^>]*>/',
            $selectedModeHtml,
            $fullPanelMatch
        ));
        $this->assertSame(1, preg_match(
            '/<div\b(?=[^>]*data-transfer-mode-panel="selected")[^>]*>/',
            $selectedModeHtml,
            $selectedPanelMatch
        ));
        $this->assertStringContainsString('hidden', $fullPanelMatch[0]);
        $this->assertStringNotContainsString('hidden', $selectedPanelMatch[0]);
        $this->assertDoesNotMatchRegularExpression(
            '/<option value="'.$replacement->staff_id.'"\s+selected>/',
            $selectedModeFullFormMatch[0]
        );
        $this->assertMatchesRegularExpression(
            '/<option value="'.$replacement->staff_id.'"\s+selected>/',
            $selectedModeHtml
        );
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
            ->assertSeeText('1 pending reservation-request stall responsibility(ies)')
            ->assertSeeText('1 unfinalized reservation-stall responsibility(ies)');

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
        $this->assertSame('Test Administrator', $verificationAudit->actor_name);
        $this->assertSame('Market Staff Responsibility Transfer', $verificationAudit->module);
        $this->assertStringContainsString('Previous verification remarks.', $verificationAudit->description);
        $this->assertStringContainsString('2026-12-01T02:15:00.000000Z', $verificationAudit->description);
        $this->assertNotNull($verificationAudit->created_at);

        $requestAudit = DB::table('audit_logs')
            ->where('action', 'reservation_request_stall_responsibility_transferred')
            ->where('affected_record_id', (string) $pendingRequestId)
            ->sole();
        $this->assertSame('admin', $requestAudit->actor_type);
        $this->assertSame(1, (int) $requestAudit->actor_id);
        $this->assertSame('Test Administrator', $requestAudit->actor_name);
        $this->assertSame('Market Staff Responsibility Transfer', $requestAudit->module);
        $this->assertStringContainsString(
            'Original request coordinator remains Market Staff ID #'.$previous->staff_id,
            $requestAudit->description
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

    public function test_full_transfer_distributes_blocks_reservations_and_delinquency_cases_to_selected_replacements(): void
    {
        $previous = $this->createStaff('Previous');
        $firstReplacement = $this->createStaff('First');
        $secondReplacement = $this->createStaff('Second');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($previous->staff_id, 2);

        $firstVendorId = $this->createVendor($previous->staff_id, 'First Vendor');
        $secondVendorId = $this->createVendor($previous->staff_id, 'Second Vendor');
        $firstStallId = $this->createStall(
            $previous->staff_id,
            'MULTI-01',
            'GF-BLOCK-01-STALL-01'
        );
        $secondStallId = $this->createStall(
            $previous->staff_id,
            'MULTI-02',
            'GF-BLOCK-02-STALL-02'
        );
        $firstReservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $firstVendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
        ]);
        $secondReservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $secondVendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => $firstReservationId,
                'stall_id' => $firstStallId,
                'responsible_staff_id' => $previous->staff_id,
            ],
            [
                'reservation_id' => $secondReservationId,
                'stall_id' => $secondStallId,
                'responsible_staff_id' => $previous->staff_id,
            ],
        ]);
        DB::table('delinquency_cases')->insert([
            [
                'case_id' => 101,
                'vendor_id' => $firstVendorId,
                'reservation_id' => $firstReservationId,
                'assigned_admin_id' => 1,
                'case_status' => 'Open',
                'current_outstanding_balance' => 250,
                'original_due_date' => '2026-12-01',
                'grace_period_expires_on' => '2026-12-08',
            ],
            [
                'case_id' => 102,
                'vendor_id' => $secondVendorId,
                'reservation_id' => $secondReservationId,
                'assigned_admin_id' => 1,
                'case_status' => 'Open',
                'current_outstanding_balance' => 500,
                'original_due_date' => '2026-12-01',
                'grace_period_expires_on' => '2026-12-08',
            ],
            [
                'case_id' => 103,
                'vendor_id' => $secondVendorId,
                'reservation_id' => 999,
                'assigned_admin_id' => 1,
                'case_status' => 'Open',
                'current_outstanding_balance' => 100,
                'original_due_date' => '2026-12-01',
                'grace_period_expires_on' => '2026-12-08',
            ],
        ]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $firstReplacement->staff_id,
                'block_replacements' => [
                    1 => $firstReplacement->staff_id,
                    2 => $secondReplacement->staff_id,
                ],
            ])
            ->assertSessionHas('success');

        foreach ([
            [$firstStallId, $firstVendorId, $firstReservationId, 101, $firstReplacement->staff_id],
            [$secondStallId, $secondVendorId, $secondReservationId, 102, $secondReplacement->staff_id],
        ] as [$stallId, $vendorId, $reservationId, $caseId, $replacementId]) {
            $this->assertDatabaseHas('stall', [
                'stall_id' => $stallId,
                'staff_id' => $replacementId,
            ]);
            $this->assertDatabaseHas('vendor', [
                'vendor_id' => $vendorId,
                'staff_id' => $replacementId,
            ]);
            $this->assertDatabaseHas('reservation_stall', [
                'reservation_id' => $reservationId,
                'stall_id' => $stallId,
                'responsible_staff_id' => $replacementId,
            ]);
            $this->assertDatabaseHas('delinquency_cases', [
                'case_id' => $caseId,
                'operational_staff_id' => $replacementId,
                'assigned_admin_id' => 1,
            ]);
        }

        $this->assertDatabaseHas('market_staff_blocks', [
            'block_number' => 1,
            'staff_id' => $firstReplacement->staff_id,
        ]);
        $this->assertDatabaseHas('market_staff_blocks', [
            'block_number' => 2,
            'staff_id' => $secondReplacement->staff_id,
        ]);

        $this->withSession(['market_staff_id' => $secondReplacement->staff_id])
            ->get(route('market-staff.delinquency-cases.index'))
            ->assertOk()
            ->assertViewHas('cases', fn ($cases): bool => $cases->total() === 1);

        $this->adminSession()
            ->get(route('admin.delinquency-cases.index'))
            ->assertOk()
            ->assertViewHas('cases', fn ($cases): bool => $cases->total() === 3);
    }

    public function test_transferred_rental_summary_requires_a_new_endorsement_without_rewriting_history(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $stallId = $this->createStall(
            $previous->staff_id,
            'REVIEW-01',
            'GF-BLOCK-01-STALL-01'
        );
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
            'total_amount' => 1000,
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);
        $cycleId = DB::table('rental_summary_review_cycles')->insertGetId([
            'reservation_id' => $reservationId,
            'cycle_number' => 1,
            'status' => 'Awaiting Staff Endorsements',
        ]);
        $endorsementId = DB::table('rental_summary_staff_endorsements')->insertGetId([
            'cycle_id' => $cycleId,
            'staff_id' => $previous->staff_id,
            'staff_name' => $previous->full_name,
            'version' => 1,
            'remarks' => 'Historical endorsement by outgoing staff.',
            'scope_snapshot' => json_encode(['historical' => true], JSON_THROW_ON_ERROR),
            'submitted_at' => now(),
        ]);
        DB::table('rental_summary_endorsement_stalls')->insert([
            'endorsement_id' => $endorsementId,
            'stall_id' => $stallId,
            'stall_number' => 'REVIEW-01',
            'map_id' => 'GF-BLOCK-01-STALL-01',
        ]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('success');

        $reviewService = $this->app->make(RentalSummaryReviewService::class);
        $reservation = Reservation::query()->findOrFail($reservationId);
        $pendingState = $reviewService->state($reservation, $replacement->staff_id);

        $this->assertTrue($pendingState['can_endorse']);
        $this->assertSame('Outstanding', $pendingState['own_status']);
        $this->assertDatabaseHas('rental_summary_staff_endorsements', [
            'endorsement_id' => $endorsementId,
            'staff_id' => $previous->staff_id,
            'staff_name' => $previous->full_name,
            'remarks' => 'Historical endorsement by outgoing staff.',
            'scope_snapshot' => json_encode(['historical' => true], JSON_THROW_ON_ERROR),
        ]);

        $reviewService->endorse(
            Request::create('/rental-summary', 'POST'),
            $reservation,
            $replacement->fresh(),
            'Replacement reviewed the transferred stall.'
        );

        $this->assertDatabaseHas('rental_summary_staff_endorsements', [
            'cycle_id' => $cycleId,
            'staff_id' => $replacement->staff_id,
            'remarks' => 'Replacement reviewed the transferred stall.',
        ]);
        $completedState = $reviewService->state($reservation->fresh(), $replacement->staff_id);
        $this->assertSame('Submitted', $completedState['own_status']);
        $this->assertFalse($completedState['can_endorse']);
    }

    public function test_pending_vendor_approval_requests_block_full_transfer_without_changing_submitter_attribution(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');
        $requestId = DB::table('vendor_approval_requests')->insertGetId([
            'request_type' => 'registration',
            'staff_id' => $previous->staff_id,
            'vendor_id' => $vendorId,
            'status' => 'Pending',
        ]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
            ])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'pending vendor approval requests')
            );

        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('vendor_approval_requests', [
            'request_id' => $requestId,
            'staff_id' => $previous->staff_id,
            'status' => 'Pending',
        ]);
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_full_transfer_rejects_an_outgoing_staff_member_as_a_block_replacement(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createBlock($previous->staff_id, 1);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'block_replacements' => [1 => $previous->staff_id],
            ])
            ->assertSessionHas('error');

        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertDatabaseHas('market_staff_blocks', [
            'block_number' => 1,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_unauthorized_user_cannot_execute_a_full_responsibility_transfer(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Vendor');

        $this->patch(route('admin.market-staff.transfer-responsibilities', $previous), [
            'replacement_staff_id' => $replacement->staff_id,
        ])->assertRedirect();

        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_unauthorized_user_cannot_execute_a_selected_block_transfer(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $this->createBlock($previous->staff_id, 1);

        $this->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
            'replacement_staff_id' => $replacement->staff_id,
            'selected_blocks' => [1],
        ])->assertRedirect();

        $this->assertDatabaseHas('market_staff_blocks', [
            'staff_id' => $previous->staff_id,
            'block_number' => 1,
        ]);
        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame('Active', $replacement->fresh()->status);
        $this->assertSame(0, DB::table('audit_logs')->count());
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
        DB::table('delinquency_cases')->insert([
            'case_id' => 1,
            'vendor_id' => $vendorId,
            'reservation_id' => $reservationId,
            'assigned_admin_id' => 1,
            'case_status' => 'Open',
            'current_outstanding_balance' => 800,
            'original_due_date' => '2026-12-01',
            'grace_period_expires_on' => '2026-12-08',
        ]);
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => $previous->staff_id,
            'admin_id' => 1,
            'processed_by_staff_id' => $previous->staff_id,
            'official_receipt_no' => 'OR-SELECTED-001',
            'amount' => 1250,
        ]);
        $scheduleId = DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 12000,
        ]);
        $installmentId = DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'amount_due' => 1000,
            'amount_paid' => 250,
            'installment_status' => 'Partial',
        ]);
        DB::table('delinquency_cases')
            ->where('case_id', 1)
            ->update([
                'installment_id' => $installmentId,
                'operational_staff_id' => $previous->staff_id,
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
        $requestAudit = DB::table('audit_logs')
            ->where('action', 'reservation_request_stall_responsibility_transferred')
            ->where('affected_record_id', (string) $requestId)
            ->sole();
        $this->assertSame('admin', $requestAudit->actor_type);
        $this->assertSame(1, (int) $requestAudit->actor_id);
        $this->assertSame('Test Administrator', $requestAudit->actor_name);
        $this->assertSame('Market Staff Responsibility Transfer', $requestAudit->module);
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
        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => 1,
            'operational_staff_id' => $replacement->staff_id,
            'assigned_admin_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $finalizedReservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
        ]);
        $verificationAudit = DB::table('audit_logs')
            ->where('action', 'reservation_stall_responsibility_transferred')
            ->where('affected_record_id', (string) $reservationId)
            ->sole();
        $this->assertSame('admin', $verificationAudit->actor_type);
        $this->assertSame(1, (int) $verificationAudit->actor_id);
        $this->assertSame('Test Administrator', $verificationAudit->actor_name);
        $this->assertSame('Market Staff Responsibility Transfer', $verificationAudit->module);
        $this->assertStringContainsString(
            'Old verification must remain in audit history.',
            $verificationAudit->description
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

    public function test_selected_block_transfer_leaves_unrelated_delinquency_cases_unchanged(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Unrelated Case Vendor');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($previous->staff_id, 2);
        $selectedStallId = $this->createStall(
            $previous->staff_id,
            'SELECTED-01',
            'GF-BLOCK-01-STALL-01'
        );
        $unselectedStallId = $this->createStall(
            $previous->staff_id,
            'UNSELECTED-02',
            'GF-BLOCK-02-STALL-02'
        );
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $unselectedStallId,
            'responsible_staff_id' => $previous->staff_id,
        ]);
        $scheduleId = DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 1200,
        ]);
        $installmentId = DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'amount_due' => 1200,
            'amount_paid' => 0,
        ]);
        $caseId = DB::table('delinquency_cases')->insertGetId([
            'vendor_id' => $vendorId,
            'reservation_id' => $reservationId,
            'installment_id' => $installmentId,
            'operational_staff_id' => $previous->staff_id,
            'case_status' => 'Open',
            'current_outstanding_balance' => 1200,
            'original_due_date' => '2026-12-01',
            'grace_period_expires_on' => '2026-12-08',
        ]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1],
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('market_staff_blocks', [
            'block_number' => 1,
            'staff_id' => $replacement->staff_id,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $selectedStallId,
            'staff_id' => $replacement->staff_id,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $unselectedStallId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $caseId,
            'operational_staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'delinquency_operational_assignment_transferred',
            'affected_record_id' => (string) $caseId,
        ]);
    }

    public function test_selected_block_transfer_rejects_a_delinquency_case_spanning_selected_and_unselected_blocks(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Cross-Scope Vendor');
        $this->createBlock($previous->staff_id, 1);
        $this->createBlock($previous->staff_id, 2);
        $selectedStallId = $this->createStall(
            $previous->staff_id,
            'CROSS-01',
            'GF-BLOCK-01-STALL-01'
        );
        $unselectedStallId = $this->createStall(
            $previous->staff_id,
            'CROSS-02',
            'GF-BLOCK-02-STALL-02'
        );
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $previous->staff_id,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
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
                'responsible_staff_id' => $previous->staff_id,
                'staff_verification_status' => 'Verified',
                'staff_verified_by_id' => $previous->staff_id,
            ],
        ]);
        $scheduleId = DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 1200,
        ]);
        $installmentId = DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'amount_due' => 1200,
            'amount_paid' => 0,
        ]);
        $caseId = DB::table('delinquency_cases')->insertGetId([
            'vendor_id' => $vendorId,
            'reservation_id' => $reservationId,
            'installment_id' => $installmentId,
            'operational_staff_id' => $previous->staff_id,
            'case_status' => 'Open',
            'current_outstanding_balance' => 1200,
            'original_due_date' => '2026-12-01',
            'grace_period_expires_on' => '2026-12-08',
        ]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1],
            ])
            ->assertSessionHas(
                'error',
                fn (string $message): bool => str_contains(
                    $message,
                    'spans selected and unselected reservation-stall responsibilities'
                )
            );

        $this->assertDatabaseHas('market_staff_blocks', [
            'block_number' => 1,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $selectedStallId,
            'staff_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $selectedStallId,
            'responsible_staff_id' => $previous->staff_id,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $previous->staff_id,
        ]);
        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $caseId,
            'operational_staff_id' => $previous->staff_id,
        ]);
        $this->assertSame(0, DB::table('audit_logs')->count());
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertSame('Active', $previous->fresh()->status);
        $this->assertSame('Active', $replacement->fresh()->status);
    }

    public function test_selected_block_transfer_leaves_legacy_unassigned_delinquency_cases_unchanged(): void
    {
        $previous = $this->createStaff('Previous');
        $replacement = $this->createStaff('Replacement');
        $vendorId = $this->createVendor($previous->staff_id, 'Legacy Case Vendor');
        $this->createBlock($previous->staff_id, 1);
        $stallId = $this->createStall(
            $previous->staff_id,
            'LEGACY-01',
            'GF-BLOCK-01-STALL-01'
        );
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
        ]);
        $scheduleId = DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 1200,
        ]);
        $installmentId = DB::table('installment_schedule_items')->insertGetId([
            'schedule_id' => $scheduleId,
            'amount_due' => 1200,
            'amount_paid' => 0,
        ]);
        $caseId = DB::table('delinquency_cases')->insertGetId([
            'vendor_id' => $vendorId,
            'reservation_id' => $reservationId,
            'installment_id' => $installmentId,
            'operational_staff_id' => null,
            'case_status' => 'Open',
            'current_outstanding_balance' => 1200,
            'original_due_date' => '2026-12-01',
            'grace_period_expires_on' => '2026-12-08',
        ]);

        $this->adminSession()
            ->patch(route('admin.market-staff.transfer-selected-blocks', $previous), [
                'replacement_staff_id' => $replacement->staff_id,
                'selected_blocks' => [1],
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => $replacement->staff_id,
        ]);
        $this->assertDatabaseHas('delinquency_cases', [
            'case_id' => $caseId,
            'operational_staff_id' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'delinquency_operational_assignment_transferred',
            'affected_record_id' => (string) $caseId,
        ]);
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
                'responsible_staff_id' => $staffId,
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
