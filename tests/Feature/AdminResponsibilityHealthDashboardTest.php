<?php

namespace Tests\Feature;

use App\Models\Reservation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminResponsibilityHealthDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username');
            $table->string('password_hash');
            $table->boolean('is_active')->default(true);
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
            $table->integer('staff_id')->nullable();
            $table->string('stall_number');
            $table->string('map_id')->nullable();
            $table->string('section')->nullable();
            $table->integer('block_number')->nullable();
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->increments('request_id');
            $table->integer('staff_id')->nullable();
            $table->string('request_source')->nullable();
            $table->integer('vendor_id')->nullable();
            $table->date('reservation_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('request_status')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->integer('reservation_id')->nullable();
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->integer('request_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->primary(['request_id', 'stall_id']);
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id')->nullable();
            $table->integer('staff_id')->nullable();
            $table->integer('admin_id')->nullable();
            $table->date('reservation_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->default(1);
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->string('reservation_status')->nullable();
            $table->string('contract_finalization_status')->nullable();
            $table->timestamp('contract_finalized_at')->nullable();
            $table->string('contract_finalized_by_name')->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->string('staff_verification_status')->nullable();
            $table->integer('staff_verified_by_id')->nullable();
            $table->string('staff_verified_by_name')->nullable();
            $table->timestamp('staff_verified_at')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);
            $table->primary(['reservation_id', 'stall_id']);
        });

        Schema::create('additional_rental_charges', function (Blueprint $table): void {
            $table->increments('additional_charge_id');
            $table->integer('reservation_id');
            $table->integer('stall_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('payment_status')->nullable();
        });

        Schema::create('rental_summary_review_cycles', function (Blueprint $table): void {
            $table->increments('cycle_id');
            $table->integer('reservation_id');
            $table->unsignedInteger('cycle_number');
            $table->string('status');
            $table->integer('admin_id')->nullable();
            $table->string('admin_name')->nullable();
            $table->text('admin_remarks')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('vendor_notification_attempted_at')->nullable();
        });

        Schema::create('rental_summary_staff_endorsements', function (Blueprint $table): void {
            $table->increments('endorsement_id');
            $table->integer('cycle_id');
            $table->integer('staff_id');
            $table->string('staff_name');
            $table->unsignedInteger('version')->default(1);
            $table->text('remarks')->nullable();
            $table->json('scope_snapshot')->nullable();
            $table->timestamp('submitted_at')->nullable();
        });

        Schema::create('rental_summary_endorsement_stalls', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('endorsement_id');
            $table->integer('stall_id');
            $table->string('stall_number');
        });

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Market',
            'last_name' => 'Admin',
            'username' => 'admin',
            'password_hash' => 'test-hash',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'rental_summary_review_cycles',
            'rental_summary_endorsement_stalls',
            'rental_summary_staff_endorsements',
            'payment',
            'additional_rental_charges',
            'reservation_stall',
            'reservation',
            'reservation_request_stall',
            'reservation_requests',
            'stall',
            'market_staff',
            'administrator',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_dashboard_is_admin_only_and_does_not_flag_historical_coordinator_identity(): void
    {
        $this->get(route('admin.responsibility-health.index'))
            ->assertRedirect(route('admin.login'));

        $inactiveCoordinatorId = $this->staff('Inactive', false, 'Coordinator');
        $eligibleStaffId = $this->staff('Active', false, 'Current');
        $this->stall(10, $eligibleStaffId, 'A-10');
        $this->request(100, $inactiveCoordinatorId, 'Pending');
        $this->requestStall(100, 10, $eligibleStaffId);
        $validReservationId = $this->reservation('Confirmed', null, $inactiveCoordinatorId);
        $this->reservationStall($validReservationId, 10, $eligibleStaffId, 'Verified');
        DB::table('reservation_stall')
            ->where('reservation_id', $validReservationId)
            ->where('stall_id', 10)
            ->update([
                'staff_verified_by_id' => $eligibleStaffId,
                'staff_verified_by_name' => 'Current Staff',
                'staff_verified_at' => now(),
            ]);

        $response = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index'));

        $response->assertOk()
            ->assertSee('Responsibility health')
            ->assertDontSee('Request #100')
            ->assertDontSee('Reservation #'.$validReservationId)
            ->assertViewHas('counts', fn (array $counts): bool => $counts['actionable_assignment_keys'] === 0);
    }

    public function test_actionable_rows_use_per_stall_staff_and_finalized_rows_are_history_only(): void
    {
        $adminId = $this->staff('Active', false, 'Admin');
        $inactiveStaffId = $this->staff('Inactive', false, 'Inactive');
        $eligibleStaffId = $this->staff('Active', false, 'Eligible');
        $this->stall(20, $inactiveStaffId, 'B-20');
        $this->stall(21, $eligibleStaffId, 'B-21');

        $this->request(200, $adminId, 'Pending');
        $this->requestStall(200, 20, $inactiveStaffId);

        $actionableReservationId = $this->reservation('Confirmed', null, $adminId);
        $this->reservationStall($actionableReservationId, 21, $inactiveStaffId, 'Pending');

        $finalizedReservationId = $this->reservation('Confirmed', 'Finalized', $adminId);
        $this->reservationStall($finalizedReservationId, 21, $inactiveStaffId, 'Verified');

        $actionable = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index'));

        $actionable->assertOk()
            ->assertSee('Request #200')
            ->assertSee('Staff inactive')
            ->assertSee('Reservation #'.$actionableReservationId)
            ->assertDontSee('Reservation #'.$finalizedReservationId);
        $actionable->assertViewHas('counts', fn (array $counts): bool => (
            $counts['actionable_assignment_keys'] === 2
            && $counts['inactive_staff'] === 2
            && $counts['owner_mismatch'] === 1
        ));

        $history = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', ['scope' => 'history']));

        $history->assertOk()
            ->assertSee('Reservation #'.$finalizedReservationId)
            ->assertSee('Finalized historical assignment')
            ->assertSee('Staff inactive')
            ->assertSee('Assignment differs from current Stall owner');
    }

    public function test_stale_requests_and_closed_reservations_have_separate_scopes(): void
    {
        $coordinatorId = $this->staff('Active', false, 'Coordinator');
        $inactiveStaffId = $this->staff('Inactive', false, 'Inactive');
        $this->stall(40, $inactiveStaffId, 'D-40');
        $this->request(400, $coordinatorId, 'Pending');
        DB::table('reservation_requests')
            ->where('request_id', 400)
            ->update([
                'start_date' => now()->subMonths(2)->toDateString(),
                'end_date' => now()->subDay()->toDateString(),
            ]);

        $closedReservationId = $this->reservation('Cancelled', null, $coordinatorId);
        $this->reservationStall($closedReservationId, 40, $inactiveStaffId, 'Pending');

        $stale = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'stale_dates',
            ]));

        $stale->assertOk()
            ->assertSee('Stale Dates — Needs Review')
            ->assertSee('Request #400')
            ->assertDontSee('Reservation #'.$closedReservationId);

        $closed = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', ['scope' => 'closed']));

        $closed->assertOk()
            ->assertSee('Closed Reservation Exception')
            ->assertSee('Reservation #'.$closedReservationId);
    }

    public function test_active_but_unactivated_operational_staff_are_reported(): void
    {
        $staffId = $this->staff('Active', true, 'NeedsActivation');
        $this->stall(50, $staffId, 'F-50');
        $this->request(500, $staffId, 'Pending');
        $this->requestStall(500, 50, $staffId);

        $response = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'activation_pending',
            ]));

        $response->assertOk()
            ->assertSee('Request #500')
            ->assertSee('Staff activation pending')
            ->assertViewHas('counts', fn (array $counts): bool => $counts['activation_pending'] === 1);
    }

    public function test_issue_table_is_paginated_and_category_filters_are_applied(): void
    {
        $inactiveStaffId = $this->staff('Inactive', false, 'Inactive');
        $eligibleStaffId = $this->staff('Active', false, 'Current');

        for ($index = 1; $index <= 26; $index++) {
            $stallId = 100 + $index;
            $requestId = 1000 + $index;
            $this->stall($stallId, $eligibleStaffId, 'E-'.$stallId);
            $this->request($requestId, $eligibleStaffId, 'Pending');
            $this->requestStall($requestId, $stallId, $inactiveStaffId);
        }

        $response = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'inactive_staff',
                'page' => 2,
            ]));

        $response->assertOk()
            ->assertViewHas('issues', fn ($issues): bool => $issues->total() === 26
                && $issues->count() === 1);
    }

    public function test_approved_request_source_exposes_missing_pivot_and_summary_workflow_separately(): void
    {
        $coordinatorId = $this->staff('Inactive', true, 'Historical');
        $eligibleStaffId = $this->staff('Active', false, 'Current');
        $this->stall(30, $eligibleStaffId, 'C-30');

        $reservationId = $this->reservation(
            'Confirmed',
            Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            $coordinatorId
        );
        $this->request(300, $coordinatorId, 'Approved', $reservationId);
        $this->requestStall(300, 30, $eligibleStaffId);
        $unknownSourceReservationId = $this->reservation(
            'Confirmed',
            Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            $coordinatorId
        );

        $response = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'missing_pivot',
            ]));

        $response->assertOk()
            ->assertSee('Reservation #'.$reservationId)
            ->assertSee('Missing expected reservation-stall row')
        ->assertSee('Reservations — Awaiting Staff Endorsements')
            ->assertViewHas('counts', fn (array $counts): bool => $counts['missing_pivot'] === 1);

        $unknownSource = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'unresolved_stall_source',
            ]));

        $unknownSource->assertOk()
            ->assertSee('Reservation #'.$unknownSourceReservationId)
            ->assertSee('Reservation Stall source unavailable')
            ->assertSee('Manual Admin investigation required');
    }

    public function test_null_finalization_status_is_manual_review_not_operational_workflow(): void
    {
        $staffId = $this->staff('Active', false, 'Assigned');
        $coordinatorId = $this->staff('Inactive', false, 'Coordinator');
        $this->stall(60, $staffId, 'G-60');

        $uninitializedReservationId = $this->reservation('Confirmed', null, $coordinatorId);
        $this->reservationStall($uninitializedReservationId, 60, null, 'Pending');
        DB::table('rental_summary_review_cycles')->insert([
            'reservation_id' => $uninitializedReservationId,
            'cycle_number' => 1,
            'status' => 'Approved',
        ]);

        $activeReservationId = $this->reservation(
            'Confirmed',
            Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            $coordinatorId
        );
        $this->reservationStall($activeReservationId, 60, $staffId, 'Pending');

        $finalizedReservationId = $this->reservation(
            'Confirmed',
            Reservation::CONTRACT_FINALIZED,
            $coordinatorId
        );
        $this->reservationStall($finalizedReservationId, 60, $staffId, 'Pending');

        $response = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'unassigned',
            ]));

        $response->assertOk()
            ->assertSee('Reservation #'.$uninitializedReservationId)
            ->assertSee('Reservations — Uninitialized Finalization Status')
            ->assertSee('Stall Assignments — Verification Pending')
            ->assertSee('Stall Assignments — Verification Rejected')
            ->assertSee('Reservations — Awaiting Staff Endorsements')
            ->assertSee('Reservations — Awaiting Admin Review')
            ->assertSee('Reservations — Returned for Correction')
            ->assertSee('Reservations — Stale Rental Summary Approval')
            ->assertDontSee('Reservation #'.$activeReservationId)
            ->assertViewHas('counts', fn (array $counts): bool => (
                $counts['actionable_assignment_keys'] === 1
                && $counts['unassigned'] === 1
            ))
            ->assertViewHas('summaryIndicators', fn (array $indicators): bool => (
                $indicators['uninitialized_finalization_status'] === 1
                && $indicators['pending_verification'] === 1
                && $indicators['missing_endorsements'] === 1
                && $indicators['awaiting_admin_review'] === 0
                && $indicators['approved_but_stale'] === 0
            ));

        $finalized = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index'));
        $finalized->assertDontSee('Reservation #'.$finalizedReservationId)
            ->assertViewHas('summaryIndicators', fn (array $indicators): bool => (
                $indicators['pending_verification'] === 1
                && $indicators['uninitialized_finalization_status'] === 1
            ));
    }

    public function test_missing_pivot_dates_prefer_stall_dates_then_fall_back_to_request_dates(): void
    {
        $staffId = $this->staff('Active', false, 'Current');
        $coordinatorId = $this->staff('Active', false, 'Coordinator');
        foreach ([61, 62, 63] as $stallId) {
            $this->stall($stallId, $staffId, 'G-'.$stallId);
        }

        $stallDateReservationId = $this->reservation(
            'Confirmed',
            Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            $coordinatorId
        );
        $this->request(610, $coordinatorId, 'Approved', $stallDateReservationId);
        DB::table('reservation_requests')
            ->where('request_id', 610)
            ->update([
                'start_date' => '2027-01-10',
                'end_date' => '2027-01-20',
            ]);
        $this->requestStall(610, 61, $staffId);
        DB::table('reservation_request_stall')
            ->where('request_id', 610)
            ->where('stall_id', 61)
            ->update([
                'start_date' => '2027-02-01',
                'end_date' => '2027-02-10',
            ]);

        $fallbackReservationId = $this->reservation(
            'Confirmed',
            Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            $coordinatorId
        );
        $this->request(620, $coordinatorId, 'Approved', $fallbackReservationId);
        DB::table('reservation_requests')
            ->where('request_id', 620)
            ->update([
                'start_date' => '2027-03-01',
                'end_date' => '2027-03-10',
            ]);
        $this->requestStall(620, 62, $staffId);

        $unknownDateReservationId = $this->reservation(
            'Confirmed',
            Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            $coordinatorId
        );
        $this->request(630, $coordinatorId, 'Approved', $unknownDateReservationId);
        $this->requestStall(630, 63, $staffId);

        $stallDateResult = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'missing_pivot',
                'rental_from' => '2027-02-01',
                'rental_to' => '2027-02-10',
            ]));
        $stallDateResult->assertOk()
            ->assertSee('Reservation #'.$stallDateReservationId)
            ->assertDontSee('Reservation #'.$fallbackReservationId)
            ->assertDontSee('Reservation #'.$unknownDateReservationId)
            ->assertViewHas('issues', fn ($issues): bool => $issues->total() === 1)
            ->assertViewHas('counts', fn (array $counts): bool => $counts['missing_pivot'] === 1);

        $fallbackResult = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'missing_pivot',
                'rental_from' => '2027-03-01',
                'rental_to' => '2027-03-10',
            ]));
        $fallbackResult->assertOk()
            ->assertSee('Reservation #'.$fallbackReservationId)
            ->assertDontSee('Reservation #'.$stallDateReservationId)
            ->assertDontSee('Reservation #'.$unknownDateReservationId)
            ->assertViewHas('issues', fn ($issues): bool => $issues->total() === 1)
            ->assertViewHas('counts', fn (array $counts): bool => $counts['missing_pivot'] === 1);

        $unknownDateResult = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'missing_pivot',
                'rental_from' => '2027-04-01',
                'rental_to' => '2027-04-10',
            ]));
        $unknownDateResult->assertOk()
            ->assertDontSee('Reservation #'.$unknownDateReservationId)
            ->assertViewHas('issues', fn ($issues): bool => $issues->total() === 0)
            ->assertViewHas('counts', fn (array $counts): bool => $counts['missing_pivot'] === 0);

        $unfiltered = $this->withSession(['admin_id' => 1])
            ->get(route('admin.responsibility-health.index', [
                'issue_category' => 'missing_pivot',
            ]));
        $unfiltered->assertOk()
            ->assertSee('Reservation #'.$unknownDateReservationId)
            ->assertSee('Rental dates unavailable')
            ->assertViewHas('issues', fn ($issues): bool => $issues->total() === 3);
    }

    private function staff(string $status, bool $activationRequired, string $firstName): int
    {
        return (int) DB::table('market_staff')->insertGetId([
            'first_name' => $firstName,
            'last_name' => 'Staff',
            'status' => $status,
            'activation_required' => $activationRequired,
        ]);
    }

    private function stall(int $stallId, int $staffId, string $number): void
    {
        DB::table('stall')->insert([
            'stall_id' => $stallId,
            'staff_id' => $staffId,
            'stall_number' => $number,
        ]);
    }

    private function request(
        int $requestId,
        int $coordinatorId,
        string $status,
        ?int $reservationId = null
    ): void {
        DB::table('reservation_requests')->insert([
            'request_id' => $requestId,
            'staff_id' => $coordinatorId,
            'request_source' => 'staff',
            'request_status' => $status,
            'submitted_at' => now(),
            'reservation_id' => $reservationId,
        ]);
    }

    private function requestStall(int $requestId, int $stallId, int $responsibleStaffId): void
    {
        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $responsibleStaffId,
        ]);
    }

    private function reservation(string $status, ?string $finalizationStatus, int $coordinatorId): int
    {
        return (int) DB::table('reservation')->insertGetId([
            'staff_id' => $coordinatorId,
            'reservation_date' => now()->toDateString(),
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonths(2)->toDateString(),
            'reservation_status' => $status,
            'contract_finalization_status' => $finalizationStatus,
        ]);
    }

    private function reservationStall(
        int $reservationId,
        int $stallId,
        ?int $responsibleStaffId,
        string $verificationStatus
    ): void {
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $responsibleStaffId,
            'staff_verification_status' => $verificationStatus,
        ]);
    }
}
