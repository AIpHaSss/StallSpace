<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminStallDirectoryTest extends TestCase
{
    private const SECTIONS = [
        'GROCERY',
        'TAILORING',
        'FOOTWEAR',
        'GLASSWARE',
        'RICE',
        'COMMERCIAL',
        'RTW',
        'NATIVE',
        'NOVELTY',
        'SCHOOL/OFFICE SUPPLIES',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status')->default('Active');
            $table->boolean('activation_required')->default(false);
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->unsignedInteger('staff_id')->nullable();
            $table->string('stall_number')->unique();
            $table->string('stall_location')->nullable();
            $table->string('stall_type')->nullable();
            $table->string('stall_status')->default('Available');
            $table->string('map_id')->nullable()->unique();
            $table->decimal('rental_price', 10, 2)->nullable();
            $table->boolean('is_archived')->default(false);
        });

        Schema::create('market_staff_blocks', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedTinyInteger('block_number')->unique();
            $table->unsignedInteger('staff_id');
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->string('reservation_status');
            $table->date('reservation_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('vendor_id')->nullable();
            $table->unsignedInteger('stall_id')->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('contract_finalization_status', 60)->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->unsignedInteger('reservation_id');
            $table->unsignedInteger('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 12, 2)->nullable();
            $table->decimal('rental_amount', 12, 2)->nullable();
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->string('request_status');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->unsignedInteger('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        Schema::create('installment_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->unsignedInteger('reservation_id');
        });

        Schema::create('installment_schedule_items', function (Blueprint $table): void {
            $table->increments('installment_id');
            $table->unsignedInteger('schedule_id');
            $table->date('due_date')->nullable();
            $table->decimal('amount_due', 12, 2)->default(0);
            $table->decimal('amount_paid', 12, 2)->default(0);
        });

        Schema::create('delinquency_cases', function (Blueprint $table): void {
            $table->increments('case_id');
            $table->unsignedInteger('reservation_id');
            $table->string('case_status')->default('Open');
            $table->decimal('current_outstanding_balance', 12, 2)->default(0);
        });

        Schema::create('rental_contract_requirements', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('reservation_id');
            $table->string('requirement_type');
            $table->string('status')->default('Verified');
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->bigIncrements('audit_id');
            $table->string('actor_type');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('action');
            $table->string('module');
            $table->text('description');
            $table->string('affected_record_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->string('first_name')->default('Test');
            $table->string('last_name')->default('Vendor');
            $table->string('business_name')->nullable();
            $table->string('status')->default('Active');
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->unsignedInteger('reservation_id')->nullable();
            $table->string('payment_status')->default('Paid');
            $table->string('payment_type')->nullable();
            $table->date('payment_date')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('official_receipt_no')->nullable();
        });

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Test',
            'last_name' => 'Administrator',
        ]);

        DB::table('market_staff')->insert([
            'staff_id' => 1,
            'first_name' => 'Market',
            'last_name' => 'Staff',
            'status' => 'Active',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'payment',
            'vendor',
            'audit_logs',
            'delinquency_cases',
            'installment_schedule_items',
            'installment_schedule',
            'rental_contract_requirements',
            'reservation_request_stall',
            'reservation_requests',
            'reservation_stall',
            'reservation',
            'market_staff_blocks',
            'stall',
            'market_staff',
            'administrator',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_directory_offers_and_filters_by_every_market_section(): void
    {
        foreach (self::SECTIONS as $index => $section) {
            $this->createStall('Section-'.($index + 1), $section);
        }

        foreach (self::SECTIONS as $section) {
            $response = $this->adminSession()
                ->get(route('admin.stalls.index', ['stall_type' => $section]))
                ->assertOk();

            $this->assertSame(
                [$section],
                $response->viewData('stalls')->pluck('stall_type')->all()
            );
        }

        $response->assertSee('value="">All Sections</option>', false)
            ->assertSee('class="portal-nav-link is-active"', false)
            ->assertSee('Market Operations', false)
            ->assertSee('Rental &amp; Financial Management', false)
            ->assertSee('Reports &amp; Monitoring', false)
            ->assertSee('href="'.route('admin.stalls.index').'"', false)
            ->assertDontSeeText('Market Administrator Portal')
            ->assertSee('value="SCHOOL/OFFICE SUPPLIES"', false)
            ->assertSeeText('School/Office Supplies');

        foreach ([
            'Grocery',
            'Tailoring',
            'Footwear',
            'Glassware',
            'Rice',
            'Commercial',
            'RTW',
            'Native',
            'Novelty',
            'School/Office Supplies',
        ] as $label) {
            $response->assertSeeText($label);
        }

        $this->assertMatchesRegularExpression(
            '/<details class="portal-nav-group"[^>]*\bopen\b[^>]*>/',
            $response->getContent()
        );
    }

    public function test_directory_hides_registration_form_and_keeps_stall_management_actions(): void
    {
        $stallId = $this->createStall('Manage-01', 'GROCERY');

        $response = $this->adminSession()
            ->get(route('admin.stalls.index'))
            ->assertOk()
            ->assertSeeText('Manage-01')
            ->assertSeeText('Search stalls')
            ->assertSeeText('Edit')
            ->assertSeeText('Archive')
            ->assertSeeText('Reactivate Selected')
            ->assertSee('formaction="'.route('admin.stalls.maintenance').'"', false)
            ->assertSee('formaction="'.route('admin.stalls.reactivate').'"', false)
            ->assertSee('action="'.route('admin.stalls.destroy', $stallId).'"', false)
            ->assertDontSeeText('Register A Stall')
            ->assertDontSeeText('Add stall')
            ->assertDontSee('name="stall_number"', false);

        $response->assertSee('name="q"', false)
            ->assertSee('name="status"', false)
            ->assertSee('name="stall_type"', false);

        $this->adminSession()
            ->get(route('admin.stalls.index', ['edit' => $stallId]))
            ->assertOk()
            ->assertSeeText('Edit stall Manage-01')
            ->assertSeeText('Save changes')
            ->assertSee('action="'.route('admin.stalls.update', $stallId).'"', false)
            ->assertDontSeeText('Register A Stall')
            ->assertDontSeeText('Add stall');
    }

    public function test_active_directory_excludes_archived_stalls(): void
    {
        $activeId = $this->createStall('Visible-01', 'GROCERY');
        $archivedId = $this->createStall('Hidden-01', 'GROCERY');
        DB::table('stall')
            ->where('stall_id', $archivedId)
            ->update(['is_archived' => true]);

        $this->adminSession()
            ->get(route('admin.stalls.index'))
            ->assertOk()
            ->assertSeeText('Visible-01')
            ->assertDontSeeText('Hidden-01')
            ->assertViewHas('stalls', fn ($stalls) => $stalls->pluck('stall_id')->all() === [$activeId]);
    }

    public function test_archive_preserves_stall_assignments_and_historical_reservations(): void
    {
        $this->assignBlock(1);
        $stallId = $this->createStall(
            'Archive-01',
            'GROCERY',
            mapId: 'GF-BLOCK-01-STALL-01'
        );
        $vendorId = DB::table('vendor')->insertGetId(['status' => 'Active']);
        $reservationId = $this->createReservation(
            'Completed',
            '2025-01-01',
            '2025-12-31',
            'Finalized'
        );
        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update(['vendor_id' => $vendorId]);
        $this->attachReservation($reservationId, $stallId, '2025-01-01', '2025-12-31');
        DB::table('rental_contract_requirements')->insert([
            'reservation_id' => $reservationId,
            'requirement_type' => 'Test contract',
            'status' => 'Verified',
        ]);
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'payment_status' => 'Paid',
            'payment_date' => '2025-12-01',
            'amount' => 100,
            'official_receipt_no' => 'TEST-RECEIPT-001',
        ]);

        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $stallId))
            ->assertRedirect(route('admin.stalls.index'));

        $this->assertSame(1, DB::table('stall')->where('stall_id', $stallId)->count());
        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => 1,
            'is_archived' => true,
        ]);
        $this->assertDatabaseHas('market_staff_blocks', [
            'block_number' => 1,
            'staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
        ]);
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $reservationId,
            'vendor_id' => $vendorId,
            'contract_finalization_status' => 'Finalized',
        ]);
        $this->assertDatabaseHas('rental_contract_requirements', [
            'reservation_id' => $reservationId,
            'requirement_type' => 'Test contract',
            'status' => 'Verified',
        ]);
        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'official_receipt_no' => 'TEST-RECEIPT-001',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'archived',
            'module' => 'Stalls',
            'affected_record_id' => (string) $stallId,
        ]);
    }

    public function test_archiving_locks_the_stall_before_checking_reservation_obligations(): void
    {
        $stallId = $this->createStall('Lock-Order-01', 'GROCERY');
        $transactionQueries = [];

        DB::listen(function (QueryExecuted $query) use (&$transactionQueries): void {
            if ($query->connection->transactionLevel() > 0) {
                $transactionQueries[] = strtolower($query->sql);
            }
        });

        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $stallId))
            ->assertRedirect(route('admin.stalls.index'));

        $stallLockIndex = null;
        $reservationCheckIndex = null;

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
                $reservationCheckIndex === null
                && str_contains($sql, 'reservation_stall')
            ) {
                $reservationCheckIndex = $index;
            }
        }

        $this->assertNotNull($stallLockIndex);
        $this->assertNotNull($reservationCheckIndex);
        $this->assertLessThan($reservationCheckIndex, $stallLockIndex);
    }

    public function test_pending_requests_block_archiving(): void
    {
        $stallId = $this->createStall('Pending-Request', 'GROCERY');
        $requestId = DB::table('reservation_requests')->insertGetId([
            'request_status' => 'Pending',
        ]);
        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
        ]);

        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $stallId))
            ->assertSessionHasErrors('stall');

        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'is_archived' => false,
        ]);
    }

    public function test_active_and_upcoming_per_stall_reservations_block_archiving(): void
    {
        $activeStallId = $this->createStall('Active-Reservation', 'GROCERY');
        $upcomingStallId = $this->createStall('Upcoming-Reservation', 'GROCERY');
        $today = today();

        $activeReservationId = $this->createReservation(
            'Confirmed',
            '2020-01-01',
            '2020-02-01'
        );
        $this->attachReservation(
            $activeReservationId,
            $activeStallId,
            $today->copy()->subDays(5)->toDateString(),
            $today->copy()->addDays(5)->toDateString()
        );

        $upcomingReservationId = $this->createReservation(
            'Confirmed',
            '2020-01-01',
            '2020-02-01'
        );
        $this->attachReservation(
            $upcomingReservationId,
            $upcomingStallId,
            $today->copy()->addDays(20)->toDateString(),
            $today->copy()->addDays(30)->toDateString()
        );

        foreach ([$activeStallId, $upcomingStallId] as $stallId) {
            $this->adminSession()
                ->delete(route('admin.stalls.destroy', $stallId))
                ->assertSessionHasErrors('stall');

            $this->assertDatabaseHas('stall', [
                'stall_id' => $stallId,
                'is_archived' => false,
            ]);
        }
    }

    public function test_parent_reservation_dates_are_used_when_per_stall_dates_are_null(): void
    {
        $stallId = $this->createStall('Parent-Date-Fallback', 'GROCERY');
        $reservationId = $this->createReservation(
            'Confirmed',
            today()->toDateString(),
            today()->copy()->addDays(30)->toDateString()
        );
        $this->attachReservation($reservationId, $stallId, null, null);

        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $stallId))
            ->assertSessionHasErrors('stall');
    }

    public function test_ongoing_finalized_rental_contracts_block_archiving(): void
    {
        $stallId = $this->createStall('Ongoing-Contract', 'GROCERY');
        $reservationId = $this->createReservation(
            'Confirmed',
            '2020-01-01',
            '2020-02-01',
            'Finalized'
        );
        $this->attachReservation(
            $reservationId,
            $stallId,
            today()->toDateString(),
            today()->copy()->addDays(30)->toDateString()
        );

        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $stallId))
            ->assertSessionHasErrors([
                'stall' => 'Cannot archive Ongoing-Contract. It is linked to an ongoing finalized rental contract.',
            ]);
    }

    public function test_outstanding_installments_and_delinquency_cases_block_archiving(): void
    {
        $installmentStallId = $this->createStall('Unpaid-Installment', 'GROCERY');
        $installmentReservationId = $this->createReservation(
            'Completed',
            '2020-01-01',
            '2020-02-01'
        );
        $this->attachReservation(
            $installmentReservationId,
            $installmentStallId,
            '2020-01-01',
            '2020-02-01'
        );
        $scheduleId = DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $installmentReservationId,
        ]);
        DB::table('installment_schedule_items')->insert([
            'schedule_id' => $scheduleId,
            'amount_due' => 1000,
            'amount_paid' => 250,
        ]);

        $delinquencyStallId = $this->createStall('Open-Delinquency', 'GROCERY');
        $delinquencyReservationId = $this->createReservation(
            'Completed',
            '2020-01-01',
            '2020-02-01'
        );
        $this->attachReservation(
            $delinquencyReservationId,
            $delinquencyStallId,
            '2020-01-01',
            '2020-02-01'
        );
        DB::table('delinquency_cases')->insert([
            'reservation_id' => $delinquencyReservationId,
            'case_status' => 'Open',
            'current_outstanding_balance' => 500,
        ]);

        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $installmentStallId))
            ->assertSessionHasErrors('stall');
        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $delinquencyStallId))
            ->assertSessionHasErrors('stall');

        $this->assertDatabaseHas('stall', [
            'stall_id' => $installmentStallId,
            'is_archived' => false,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $delinquencyStallId,
            'is_archived' => false,
        ]);
    }

    public function test_unpaid_legacy_reservation_without_installment_schedule_blocks_archiving(): void
    {
        $stallId = $this->createStall('Unpaid-Legacy-Balance', 'GROCERY');
        $reservationId = $this->createReservation(
            'Completed',
            '2020-01-01',
            '2020-02-01',
            totalAmount: 1000
        );
        $this->attachReservation(
            $reservationId,
            $stallId,
            '2020-01-01',
            '2020-02-01'
        );
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'payment_status' => 'Recorded',
            'amount' => 250,
        ]);

        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $stallId))
            ->assertSessionHasErrors([
                'stall' => 'Cannot archive Unpaid-Legacy-Balance. It has an outstanding rental balance.',
            ]);

        $this->assertDatabaseMissing('installment_schedule', [
            'reservation_id' => $reservationId,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'is_archived' => false,
        ]);
    }

    public function test_fully_settled_legacy_reservation_without_installment_schedule_allows_archiving(): void
    {
        $stallId = $this->createStall('Settled-Legacy-Balance', 'GROCERY');
        $reservationId = $this->createReservation(
            'Completed',
            '2020-01-01',
            '2020-02-01',
            totalAmount: 1000
        );
        $this->attachReservation(
            $reservationId,
            $stallId,
            '2020-01-01',
            '2020-02-01'
        );
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'payment_status' => 'Paid',
            'amount' => 1000,
        ]);

        $this->adminSession()
            ->delete(route('admin.stalls.destroy', $stallId))
            ->assertRedirect(route('admin.stalls.index'));

        $this->assertDatabaseMissing('installment_schedule', [
            'reservation_id' => $reservationId,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'is_archived' => true,
        ]);
    }

    public function test_archived_stall_can_be_viewed_and_restored_without_changing_its_identity_or_status(): void
    {
        $this->assignBlock(1);
        $stallId = $this->createStall(
            'Restore-01',
            'GROCERY',
            'Under Maintenance',
            'GF-BLOCK-01-STALL-01'
        );
        DB::table('stall')->where('stall_id', $stallId)->update(['is_archived' => true]);
        $reservationId = $this->createReservation(
            'Completed',
            '2025-01-01',
            '2025-12-31'
        );
        $this->attachReservation($reservationId, $stallId, '2025-01-01', '2025-12-31');
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'payment_status' => 'Paid',
            'payment_date' => '2025-12-01',
            'amount' => 100,
            'official_receipt_no' => 'RESTORE-RECEIPT-001',
        ]);
        DB::table('audit_logs')->insert([
            'actor_type' => 'admin',
            'actor_id' => 1,
            'actor_name' => 'Test Administrator',
            'action' => 'archived',
            'module' => 'Stalls',
            'description' => 'Archived a stall.',
            'affected_record_id' => (string) $stallId,
            'created_at' => now(),
        ]);

        $this->adminSession()
            ->get(route('admin.stalls.archived'))
            ->assertOk()
            ->assertSeeText('Restore-01')
            ->assertSeeText('Test Administrator')
            ->assertSee(route('admin.stalls.archived.show', $stallId), false);

        $this->adminSession()
            ->get(route('admin.stalls.archived.show', $stallId))
            ->assertOk()
            ->assertSeeText('Restore-01')
            ->assertSeeText('Stall record ID');

        $this->adminSession()
            ->patch(route('admin.stalls.restore', $stallId))
            ->assertRedirect(route('admin.stalls.archived'));

        $this->assertSame(1, DB::table('stall')->where('stall_id', $stallId)->count());
        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => 1,
            'stall_status' => 'Under Maintenance',
            'is_archived' => false,
        ]);
        $this->assertDatabaseHas('market_staff_blocks', [
            'block_number' => 1,
            'staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
        ]);
        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'official_receipt_no' => 'RESTORE-RECEIPT-001',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'restored',
            'module' => 'Stalls',
            'affected_record_id' => (string) $stallId,
        ]);
    }

    public function test_restore_rejects_a_changed_block_assignment(): void
    {
        $this->assignBlock(1, 2);
        $stallId = $this->createStall(
            'Restore-Mismatch',
            'GROCERY',
            mapId: 'GF-BLOCK-01-STALL-01'
        );
        DB::table('stall')->where('stall_id', $stallId)->update(['is_archived' => true]);

        $this->adminSession()
            ->patch(route('admin.stalls.restore', $stallId))
            ->assertSessionHasErrors('stall');

        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'staff_id' => 1,
            'is_archived' => true,
        ]);
    }

    public function test_restore_requires_an_eligible_market_staff_assignment(): void
    {
        $this->assignBlock(1);
        $stallId = $this->createStall(
            'Restore-Inactive-Staff',
            'GROCERY',
            mapId: 'GF-BLOCK-01-STALL-01'
        );
        DB::table('stall')->where('stall_id', $stallId)->update(['is_archived' => true]);
        DB::table('market_staff')->where('staff_id', 1)->update(['activation_required' => true]);

        $this->adminSession()
            ->patch(route('admin.stalls.restore', $stallId))
            ->assertSessionHasErrors('stall');

        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'is_archived' => true,
        ]);
    }

    public function test_unauthorized_users_cannot_archive_or_restore_stalls(): void
    {
        $stallId = $this->createStall('Protected-01', 'GROCERY');

        $this->delete(route('admin.stalls.destroy', $stallId))
            ->assertRedirect(route('admin.login'));
        $this->patch(route('admin.stalls.restore', $stallId))
            ->assertRedirect(route('admin.login'));

        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'is_archived' => false,
        ]);
    }

    public function test_reactivate_selected_does_not_restore_archived_stalls(): void
    {
        $stallId = $this->createStall('Archived-Maintenance', 'GROCERY');
        DB::table('stall')->where('stall_id', $stallId)->update(['is_archived' => true]);

        $this->adminSession()
            ->patch(route('admin.stalls.reactivate'), ['stall_ids' => [$stallId]])
            ->assertSessionHasErrors('stall_ids');

        $this->assertDatabaseHas('stall', [
            'stall_id' => $stallId,
            'is_archived' => true,
        ]);
    }

    public function test_archived_map_positions_remain_registered_and_cannot_be_reused(): void
    {
        $this->assignBlock(1);
        $mapId = 'GF-BLOCK-01-STALL-01';
        $stallId = $this->createStall('Archived-Map', 'GROCERY', mapId: $mapId);
        DB::table('stall')->where('stall_id', $stallId)->update(['is_archived' => true]);

        $this->adminSession()
            ->getJson(route('admin.stalls.map-details', $mapId))
            ->assertOk()
            ->assertJsonPath('registered', true)
            ->assertJsonPath('is_archived', true)
            ->assertJsonPath('stall_status', 'Archived');

        $this->adminSession()
            ->post(route('admin.stalls.store'), [
                'stall_number' => 'Replacement-01',
                'map_id' => $mapId,
                'stall_location' => 'Ground Floor',
                'stall_type' => 'GROCERY',
                'stall_status' => 'Available',
            ])
            ->assertSessionHasErrors('map_id');

        $this->assertSame(1, DB::table('stall')->where('map_id', $mapId)->count());
    }

    public function test_dashboard_and_report_assigned_stall_counts_exclude_archived_stalls(): void
    {
        $activeStallId = $this->createStall('Count-Active', 'GROCERY');
        $archivedStallId = $this->createStall('Count-Archived', 'GROCERY');
        DB::table('stall')->where('stall_id', $archivedStallId)->update(['is_archived' => true]);

        foreach ([$activeStallId, $archivedStallId] as $stallId) {
            $reservationId = $this->createReservation(
                'Confirmed',
                '2020-01-01',
                '2020-12-31'
            );
            $this->attachReservation($reservationId, $stallId, '2020-01-01', '2020-12-31');
        }

        $this->adminSession()
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('assignedStalls', 1);

        $this->adminSession()
            ->get(route('admin.reports.index'))
            ->assertOk()
            ->assertViewHas('assignedStalls', 1);
    }

    public function test_search_status_and_section_filters_work_together_and_start_on_page_one(): void
    {
        $this->createStall('RTW-02', 'RTW', 'Under Maintenance');
        $this->createStall('RTW-02-other-status', 'RTW', 'Available');
        $this->createStall('Grocery-02', 'GROCERY', 'Under Maintenance');

        $response = $this->adminSession()
            ->get(route('admin.stalls.index', [
                'q' => 'RTW-02',
                'status' => 'Under Maintenance',
                'stall_type' => 'RTW',
            ]))
            ->assertOk()
            ->assertViewHas('stalls', fn ($stalls) => $stalls->total() === 1
                && $stalls->currentPage() === 1
                && $stalls->first()->stall_number === 'RTW-02');

        $response->assertSee('value="RTW-02"', false)
            ->assertSee('value="Under Maintenance"', false)
            ->assertSee('value="RTW"', false);
    }

    public function test_directory_paginates_ten_stalls_and_preserves_filters_in_compact_links(): void
    {
        for ($number = 1; $number <= 51; $number++) {
            $this->createStall(
                'Page-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                'GROCERY'
            );
        }
        $this->createStall('Unmatched', 'RTW', 'Under Maintenance');

        $response = $this->adminSession()
            ->get(route('admin.stalls.index', [
                'q' => 'Page',
                'status' => 'Available',
                'stall_type' => 'GROCERY',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('stalls', fn ($stalls) => $stalls->total() === 51
                && $stalls->currentPage() === 2
                && $stalls->count() === 10);

        $content = $response->getContent();

        $this->assertSame(10, substr_count($content, 'class="stall-checkbox"'));
        $response->assertSeeText('Showing 11–20 of 51 stalls')
            ->assertSee('q=Page', false)
            ->assertSee('status=Available', false)
            ->assertSee('stall_type=GROCERY', false)
            ->assertSee('page=3', false)
            ->assertSee('&hellip;', false);
    }

    public function test_submitting_a_changed_filter_starts_at_page_one(): void
    {
        for ($number = 1; $number <= 12; $number++) {
            $this->createStall(
                'Filter-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                'GROCERY'
            );
        }

        $this->adminSession()
            ->get(route('admin.stalls.index', [
                'q' => 'Filter',
                'status' => 'Available',
                'stall_type' => 'GROCERY',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('stalls', fn ($stalls) => $stalls->currentPage() === 2);

        $this->adminSession()
            ->get(route('admin.stalls.index', [
                'q' => 'Filter-01',
                'status' => 'Available',
                'stall_type' => 'GROCERY',
            ]))
            ->assertOk()
            ->assertViewHas('stalls', fn ($stalls) => $stalls->currentPage() === 1
                && $stalls->total() === 1);
    }

    public function test_pagination_shows_adjacent_pages_when_only_one_page_is_omitted(): void
    {
        for ($number = 1; $number <= 31; $number++) {
            $this->createStall(
                'Short-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                'GROCERY'
            );
        }

        $response = $this->adminSession()
            ->get(route('admin.stalls.index'))
            ->assertOk();

        $response->assertSee('aria-label="Page 3"', false)
            ->assertDontSee('&hellip;', false);
    }

    public function test_clear_filters_link_returns_to_the_unfiltered_directory(): void
    {
        $this->createStall('Clear-01', 'RTW');
        $this->createStall('Clear-02', 'GROCERY');
        $this->createStall('Clear-03', 'GROCERY', 'Under Maintenance');

        $filtered = $this->adminSession()
            ->get(route('admin.stalls.index', [
                'q' => 'Clear-01',
                'status' => 'Available',
                'stall_type' => 'RTW',
            ]))
            ->assertOk();

        $filtered->assertSeeText('Clear filters')
            ->assertSee('href="'.route('admin.stalls.index').'"', false);

        $this->adminSession()
            ->get(route('admin.stalls.index'))
            ->assertOk()
            ->assertViewHas('stalls', fn ($stalls) => $stalls->total() === 3);
    }

    public function test_bulk_actions_use_only_the_selected_visible_page_ids(): void
    {
        $stallIds = [];
        for ($number = 1; $number <= 12; $number++) {
            $stallIds[] = $this->createStall(
                'Bulk-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                'GROCERY',
                mapId: sprintf(
                    'GF-BLOCK-%02d-STALL-%02d',
                    $number <= 6 ? 1 : 2,
                    (($number - 1) % 6) + 1
                )
            );
        }

        $page = $this->adminSession()
            ->get(route('admin.stalls.index'))
            ->assertOk();

        $visibleIds = $page->viewData('stalls')->pluck('stall_id')->all();
        $content = $page->getContent();

        $this->assertCount(10, $visibleIds);
        $this->assertSame(10, substr_count($content, 'class="stall-checkbox"'));
        $page->assertSeeText('Selections apply only to stalls shown on this page.')
            ->assertSee("Array.from(document.querySelectorAll('.stall-checkbox'))", false)
            ->assertSee('stallCheckboxes.forEach', false)
            ->assertSee('checkbox.checked = checkbox.dataset.block === block;', false);

        $selectedIds = array_slice($visibleIds, 0, 2);

        $this->adminSession()
            ->patch(route('admin.stalls.maintenance'), ['stall_ids' => $selectedIds])
            ->assertRedirect(route('admin.stalls.index'));

        $this->assertSame(
            2,
            DB::table('stall')
                ->whereIn('stall_id', $selectedIds)
                ->where('stall_status', 'Under Maintenance')
                ->count()
        );
        $this->assertSame(
            8,
            DB::table('stall')
                ->whereIn('stall_id', $visibleIds)
                ->where('stall_status', 'Available')
                ->count()
        );
        $this->assertSame(
            2,
            DB::table('stall')
                ->whereIn('stall_id', array_slice($stallIds, 10))
                ->where('stall_status', 'Available')
                ->count()
        );

        $this->adminSession()
            ->patch(route('admin.stalls.reactivate'), ['stall_ids' => $selectedIds])
            ->assertRedirect(route('admin.stalls.index'));

        $this->assertSame(
            2,
            DB::table('stall')
                ->whereIn('stall_id', $selectedIds)
                ->where('stall_status', 'Available')
                ->count()
        );
    }

    public function test_map_positions_and_details_remain_available_outside_filtered_pages(): void
    {
        $this->createStall('Map-Target', 'RTW', mapId: 'GF-BLOCK-28-STALL-01');
        for ($number = 1; $number <= 12; $number++) {
            $this->createStall('Grocery-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT), 'GROCERY');
        }

        $response = $this->adminSession()
            ->get(route('admin.stalls.index', [
                'stall_type' => 'GROCERY',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertSee('id="GF-BLOCK-28-STALL-01"', false)
            ->assertSee('data-details-url="'.route('admin.stalls.map-details', [
                'mapId' => '__MAP_ID__',
            ]).'"', false)
            ->assertDontSeeText('Map-Target');

        $this->assertSame(
            331,
            substr_count($response->getContent(), 'id="GF-BLOCK-')
        );

        $this->adminSession()
            ->get(route('admin.stalls.map-details', 'GF-BLOCK-28-STALL-01'))
            ->assertOk()
            ->assertJsonFragment([
                'registered' => true,
                'stall_number' => 'Map-Target',
            ]);
    }

    private function adminSession(): static
    {
        return $this->withSession(['admin_id' => 1]);
    }

    private function createStall(
        string $stallNumber,
        string $section,
        string $status = 'Available',
        ?string $mapId = null
    ): int {
        return (int) DB::table('stall')->insertGetId([
            'staff_id' => 1,
            'stall_number' => $stallNumber,
            'stall_location' => 'Ground Floor',
            'stall_type' => $section,
            'stall_status' => $status,
            'map_id' => $mapId,
            'rental_price' => 6500,
            'is_archived' => false,
        ]);
    }

    private function assignBlock(int $blockNumber, int $staffId = 1): void
    {
        DB::table('market_staff_blocks')->insert([
            'block_number' => $blockNumber,
            'staff_id' => $staffId,
        ]);
    }

    private function createReservation(
        string $status,
        ?string $startDate,
        ?string $endDate,
        ?string $contractStatus = null,
        float $totalAmount = 0
    ): int {
        return (int) DB::table('reservation')->insertGetId([
            'reservation_status' => $status,
            'reservation_date' => '2000-01-01',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'contract_finalization_status' => $contractStatus,
            'total_amount' => $totalAmount,
        ]);
    }

    private function attachReservation(
        int $reservationId,
        int $stallId,
        ?string $startDate,
        ?string $endDate
    ): void {
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);
    }
}
