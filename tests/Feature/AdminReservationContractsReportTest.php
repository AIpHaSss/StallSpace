<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\ReservationRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminReservationContractsReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.timezone' => 'Asia/Manila',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username')->nullable();
            $table->string('password_hash')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
        });
        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status')->default('Active');
        });
        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('business_name')->nullable();
            $table->string('email')->nullable();
            $table->string('status')->default('Active');
        });
        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->string('stall_number');
            $table->string('stall_location')->nullable();
            $table->string('map_id')->nullable();
            $table->string('stall_status')->nullable();
            $table->boolean('is_archived')->default(false);
        });
        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->unsignedInteger('vendor_id')->nullable();
            $table->unsignedInteger('staff_id')->nullable();
            $table->unsignedInteger('admin_id')->nullable();
            $table->date('reservation_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('reservation_status')->nullable();
            $table->string('contract_finalization_status')->nullable();
            $table->timestamp('requirements_submitted_at')->nullable();
            $table->string('contract_finalized_by_type')->nullable();
            $table->unsignedInteger('contract_finalized_by_id')->nullable();
            $table->string('contract_finalized_by_name')->nullable();
            $table->timestamp('contract_finalized_at')->nullable();
        });
        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->unsignedInteger('reservation_id');
            $table->unsignedInteger('stall_id');
            $table->unsignedInteger('responsible_staff_id')->nullable();
            $table->string('staff_verification_status')->nullable();
            $table->unsignedInteger('staff_verified_by_id')->nullable();
            $table->string('staff_verified_by_name')->nullable();
            $table->timestamp('staff_verified_at')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 12, 2)->nullable();
            $table->decimal('rental_amount', 12, 2)->nullable();
            $table->primary(['reservation_id', 'stall_id']);
        });
        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->string('request_source')->default('staff');
            $table->unsignedInteger('staff_id');
            $table->unsignedInteger('vendor_id');
            $table->date('reservation_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('request_status')->nullable();
            $table->unsignedInteger('reviewer_admin_id')->nullable();
            $table->text('review_remarks')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedInteger('reservation_id')->nullable();
            $table->timestamps();
        });
        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->unsignedInteger('stall_id');
            $table->unsignedInteger('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 12, 2)->nullable();
            $table->decimal('rental_amount', 12, 2)->nullable();
            $table->primary(['request_id', 'stall_id']);
        });
        Schema::create('rental_contract_requirements', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('reservation_id');
            $table->string('requirement_type');
            $table->string('status')->nullable();
            $table->string('verified_by_type')->nullable();
            $table->timestamp('verified_at')->nullable();
        });
        Schema::create('rental_summary_review_cycles', function (Blueprint $table): void {
            $table->bigIncrements('cycle_id');
            $table->unsignedInteger('reservation_id');
            $table->unsignedInteger('cycle_number');
            $table->string('status')->nullable();
            $table->unsignedInteger('admin_id')->nullable();
            $table->string('admin_name')->nullable();
            $table->timestamp('decided_at')->nullable();
        });
        Schema::create('rental_summary_staff_endorsements', function (Blueprint $table): void {
            $table->bigIncrements('endorsement_id');
            $table->unsignedInteger('cycle_id');
            $table->unsignedInteger('staff_id');
            $table->string('staff_name');
            $table->unsignedInteger('version')->default(1);
            $table->text('remarks')->nullable();
            $table->json('scope_snapshot')->nullable();
            $table->timestamp('submitted_at')->nullable();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->bigIncrements('audit_id');
            $table->string('actor_type')->nullable();
            $table->unsignedInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('action');
            $table->string('module');
            $table->text('description');
            $table->string('affected_record_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Report',
            'last_name' => 'Administrator',
            'username' => 'reports',
            'is_active' => true,
        ]);
        DB::table('market_staff')->insert([
            'staff_id' => 1,
            'first_name' => 'Casey',
            'last_name' => 'Staff',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'audit_logs',
            'rental_summary_staff_endorsements',
            'rental_summary_review_cycles',
            'rental_contract_requirements',
            'reservation_request_stall',
            'reservation_requests',
            'reservation_stall',
            'reservation',
            'stall',
            'vendor',
            'market_staff',
            'administrator',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_report_distinguishes_period_events_from_current_contract_and_verification_snapshots(): void
    {
        $vendorId = $this->createVendor('Alex', 'Multi Stall Business');
        $reservationId = $this->createReservation(
            $vendorId,
            'Confirmed',
            '2026-12-10',
            Reservation::CONTRACT_UNDER_VERIFICATION
        );
        $firstStall = $this->createStall('A-01', 'North');
        $secondStall = $this->createStall('A-02', 'North');
        $this->attachReservation($reservationId, $firstStall, 1, 'Verified', 1);
        $this->attachReservation($reservationId, $secondStall, 1, 'Pending');

        $requestId = $this->createRequest(
            $vendorId,
            $reservationId,
            'Approved',
            '2026-12-12 10:00:00',
            '2026-12-13 12:00:00'
        );
        $this->attachRequest($requestId, $firstStall, 1);
        $this->attachRequest($requestId, $secondStall, 1);
        DB::table('rental_contract_requirements')->insert([
            'reservation_id' => $reservationId,
            'requirement_type' => 'Signed Rental Contract',
            'status' => 'Pending',
        ]);
        DB::table('rental_summary_review_cycles')->insert([
            'reservation_id' => $reservationId,
            'cycle_number' => 1,
            'status' => 'Approved',
            'admin_id' => 1,
            'admin_name' => 'Report Administrator',
            'decided_at' => '2026-12-15 10:00:00',
        ]);
        DB::table('audit_logs')->insert([
            'actor_type' => 'market_staff',
            'actor_id' => 1,
            'actor_name' => 'Casey Staff',
            'action' => 'status_updated',
            'module' => 'Reservations',
            'description' => 'Changed reservation status to Confirmed.',
            'affected_record_id' => (string) $reservationId,
            'created_at' => '2026-12-14 08:00:00',
        ]);
        DB::table('audit_logs')->insert([
            'actor_type' => 'market_staff',
            'actor_id' => 1,
            'actor_name' => 'Casey Staff',
            'action' => 'reservation_stall_verification_updated',
            'module' => 'Rental Stall Verification',
            'description' => 'Verification status changed from Pending to Verified.',
            'affected_record_id' => (string) $reservationId,
            'created_at' => '2026-12-14 09:00:00',
        ]);

        $response = $this->adminSession()->get(route('admin.reports.index', [
            'category' => 'reservations-contracts',
            'period' => 'custom',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]));

        $response->assertOk()
            ->assertViewHas('summary', function (array $summary): bool {
                return $summary['metrics']['total_reservations'] === 1
                    && $summary['metrics']['multi_stall_reservations'] === 1
                    && $summary['metrics']['requests_submitted_in_period'] === 1
                    && $summary['metrics']['requests_approved_in_period'] === 1
                    && $summary['metrics']['confirmations_in_period'] === 1
                    && $summary['metrics']['verified_stall_responsibilities'] === 1
                    && $summary['metrics']['pending_stall_verifications'] === 1
                    && $summary['metrics']['awaiting_signed_contract'] === 1
                    && $summary['metrics']['requirements_outstanding'] === 1
                    && $summary['metrics']['admin_summary_approvals'] === 1
                    && $summary['admin_review_activity_by_admin'][0]['name']
                        === 'Report Administrator';
            })
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 1
                && $reservations->first()['stall_count'] === 2
            )
            ->assertViewHas('requests', fn ($requests): bool =>
                $requests->total() === 1
                && $requests->first()['stall_count'] === 2
            )
            ->assertSeeText('Reservations & Contracts')
            ->assertSeeText('Print report')
            ->assertSeeText('Current status snapshot')
            ->assertSeeText('A-01')
            ->assertSeeText('A-02')
            ->assertSeeText('Casey Staff');

        $this->assertStringNotContainsString('alex@example.test', $response->getContent());
    }

    public function test_directory_filters_by_section_status_staff_and_search_and_validates_date_range(): void
    {
        $northVendor = $this->createVendor('North Search', 'Business North');
        $northReservation = $this->createReservation(
            $northVendor,
            'Confirmed',
            '2026-12-10',
            Reservation::CONTRACT_AWAITING_FINALIZATION
        );
        $northStall = $this->createStall('N-01', 'North');
        $this->attachReservation($northReservation, $northStall, 1, 'Pending');

        $southVendor = $this->createVendor('South Search', 'Business South');
        $southReservation = $this->createReservation(
            $southVendor,
            'Cancelled',
            '2026-12-10',
            Reservation::CONTRACT_REQUIREMENTS_INCOMPLETE
        );
        $southStall = $this->createStall('S-01', 'South');
        $this->attachReservation($southReservation, $southStall, 1, 'Rejected');

        $response = $this->adminSession()->get(route('admin.reports.index', [
            'category' => 'reservations-contracts',
            'period' => 'custom',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'search' => 'North Search',
            'section' => 'North',
            'reservation_status' => 'Confirmed',
            'staff_id' => 1,
            'contract_status' => Reservation::CONTRACT_AWAITING_FINALIZATION,
        ]));
        $response->assertOk()
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 1
                && $reservations->first()['reservation_id'] === $northReservation
            )
            ->assertSeeText('North Search')
            ->assertDontSeeText('South Search');

        $this->adminSession()->get(route('admin.reports.index', [
            'category' => 'reservations-contracts',
            'period' => 'custom',
            'date_from' => '2026-12-31',
            'date_to' => '2026-12-01',
        ]))->assertRedirect()->assertSessionHasErrors('date_to');

        $this->adminSession()->get(route('admin.reports.index', [
            'category' => 'reservations-contracts',
            'period' => 'custom',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'section' => 'Unknown',
        ]))->assertRedirect()->assertSessionHasErrors('section');
    }

    public function test_request_submission_period_is_independent_from_scheduled_reservation_date(): void
    {
        $vendorId = $this->createVendor('Date Basis', 'Date Basis Business');
        $reservationId = $this->createReservation(
            $vendorId,
            'Confirmed',
            '2026-12-10',
            Reservation::CONTRACT_AWAITING_FINALIZATION
        );
        $stallId = $this->createStall('DATE-01', 'North');
        $this->attachReservation($reservationId, $stallId, 1, 'Pending');
        $requestId = $this->createRequest(
            $vendorId,
            $reservationId,
            ReservationRequest::STATUS_APPROVED,
            '2026-12-12 10:00:00',
            '2026-12-13 12:00:00'
        );
        $this->attachRequest($requestId, $stallId, 1);

        $this->adminSession()->get(route('admin.reports.index', [
            'category' => 'reservations-contracts',
            'period' => 'custom',
            'date_from' => '2026-12-12',
            'date_to' => '2026-12-12',
        ]))->assertOk()
            ->assertViewHas('summary', fn (array $summary): bool =>
                $summary['metrics']['requests_submitted_in_period'] === 1
                && $summary['metrics']['reservations_by_date_in_period'] === 0
            )
            ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 1)
            ->assertViewHas('reservations', fn ($reservations): bool => $reservations->total() === 0)
            ->assertSeeText('No reservations match the selected date range and filters');
    }

    public function test_request_and_reservation_directories_sort_filter_and_paginate_independently(): void
    {
        $vendorId = $this->createVendor('Paged', 'Paged Business');
        for ($number = 1; $number <= 26; $number++) {
            $reservationId = $this->createReservation(
                $vendorId,
                'Confirmed',
                '2026-12-10',
                Reservation::CONTRACT_AWAITING_FINALIZATION
            );
            $requestId = $this->createRequest(
                $vendorId,
                $reservationId,
                $number === 26
                    ? ReservationRequest::STATUS_REJECTED
                    : ReservationRequest::STATUS_PENDING,
                '2026-12-12 10:00:00',
                $number === 26 ? '2026-12-13 12:00:00' : null
            );
        }

        $this->adminSession()->get(route('admin.reports.index', [
            'category' => 'reservations-contracts',
            'period' => 'custom',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'request_page' => 2,
            'reservation_page' => 2,
            'sort' => 'reservation_id',
            'request_sort' => 'request_id',
            'direction' => 'desc',
        ]))->assertOk()
            ->assertViewHas('requests', fn ($requests): bool =>
                $requests->total() === 26
                && $requests->currentPage() === 2
                && $requests->count() === 1
            )
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 26
                && $reservations->currentPage() === 2
                && $reservations->count() === 1
            );

        $this->adminSession()->get(route('admin.reports.index', [
            'category' => 'reservations-contracts',
            'period' => 'custom',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'request_status' => ReservationRequest::STATUS_REJECTED,
        ]))->assertOk()
            ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 1)
            ->assertViewHas('reservations', fn ($reservations): bool => $reservations->total() === 1);
    }

    public function test_csv_export_respects_report_filters_and_prevents_formula_injection(): void
    {
        $vendorId = $this->createVendor('Formula', '=HYPERLINK("https://example.test","open")');
        $reservationId = $this->createReservation(
            $vendorId,
            'Confirmed',
            '2026-12-10',
            Reservation::CONTRACT_AWAITING_FINALIZATION
        );
        $stallId = $this->createStall('CSV-01', 'North');
        $this->attachReservation($reservationId, $stallId, 1, 'Pending');
        $requestId = $this->createRequest(
            $vendorId,
            $reservationId,
            ReservationRequest::STATUS_PENDING,
            '2026-12-12 10:00:00',
            null
        );
        $this->attachRequest($requestId, $stallId, 1);

        $response = $this->adminSession()->get(route('admin.reports.reservations-contracts.export', [
            'category' => 'reservations-contracts',
            'period' => 'custom',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'section' => 'North',
        ]))->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Reservations & Contracts report', $csv);
        $this->assertStringContainsString('Reporting period', $csv);
        $this->assertStringContainsString('North', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('vendor@example.test', $csv);
    }

    public function test_reservations_contract_report_requires_an_administrator_session(): void
    {
        $this->get(route('admin.reports.index', ['category' => 'reservations-contracts']))
            ->assertRedirect(route('admin.login'));

        $this->get(route('admin.reports.reservations-contracts.export'))
            ->assertRedirect(route('admin.login'));
    }

    private function adminSession(): static
    {
        return $this->withSession(['admin_id' => 1]);
    }

    private function createVendor(string $firstName, string $businessName): int
    {
        return (int) DB::table('vendor')->insertGetId([
            'first_name' => $firstName,
            'last_name' => 'Report',
            'business_name' => $businessName,
            'email' => 'vendor@example.test',
            'status' => 'Active',
        ]);
    }

    private function createReservation(
        int $vendorId,
        string $status,
        string $reservationDate,
        string $contractStatus
    ): int {
        return (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'reservation_status' => $status,
            'reservation_date' => $reservationDate,
            'start_date' => $reservationDate,
            'end_date' => '2027-12-31',
            'rental_months' => 12,
            'total_amount' => 24000,
            'contract_finalization_status' => $contractStatus,
        ]);
    }

    private function createStall(string $number, string $section): int
    {
        return (int) DB::table('stall')->insertGetId([
            'stall_number' => $number,
            'stall_location' => $section,
            'map_id' => 'BLOCK-1-'.$number,
            'stall_status' => 'Reserved',
        ]);
    }

    private function attachReservation(
        int $reservationId,
        int $stallId,
        ?int $staffId,
        string $verificationStatus,
        ?int $verifiedById = null
    ): void {
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $staffId,
            'staff_verification_status' => $verificationStatus,
            'staff_verified_by_id' => $verifiedById,
            'staff_verified_by_name' => $verifiedById === null ? null : 'Casey Staff',
            'staff_verified_at' => $verifiedById === null ? null : '2026-12-14 09:00:00',
            'monthly_rental_rate' => 2000,
            'rental_amount' => 24000,
        ]);
    }

    private function createRequest(
        int $vendorId,
        int $reservationId,
        string $status,
        string $submittedAt,
        ?string $reviewedAt
    ): int {
        return (int) DB::table('reservation_requests')->insertGetId([
            'request_source' => 'staff',
            'staff_id' => 1,
            'vendor_id' => $vendorId,
            'reservation_date' => '2026-12-10',
            'start_date' => '2026-12-10',
            'end_date' => '2027-12-31',
            'request_status' => $status,
            'reviewer_admin_id' => $reviewedAt === null ? null : 1,
            'submitted_at' => $submittedAt,
            'reviewed_at' => $reviewedAt,
            'reservation_id' => $reservationId,
        ]);
    }

    private function attachRequest(int $requestId, int $stallId, ?int $staffId): void
    {
        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $staffId,
            'monthly_rental_rate' => 2000,
            'rental_amount' => 24000,
        ]);
    }
}
