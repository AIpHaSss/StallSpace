<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminMarketStallReportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Manila']);
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Asia/Manila'));

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status')->default('Active');
            $table->boolean('activation_required')->default(false);
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('business_name')->nullable();
            $table->string('status')->default('Active');
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->unsignedInteger('staff_id')->nullable();
            $table->string('stall_number')->unique();
            $table->string('stall_location')->nullable();
            $table->string('stall_status')->nullable();
            $table->string('map_id')->nullable()->unique();
            $table->boolean('is_archived')->default(false);
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->unsignedInteger('vendor_id')->nullable();
            $table->string('reservation_status');
            $table->date('reservation_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('contract_finalization_status')->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->unsignedInteger('reservation_id');
            $table->unsignedInteger('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 12, 2)->nullable();
            $table->decimal('rental_amount', 12, 2)->nullable();
            $table->unsignedInteger('responsible_staff_id')->nullable();
            $table->string('staff_verification_status')->nullable();
            $table->unsignedInteger('staff_verified_by_id')->nullable();
            $table->string('staff_verified_by_name')->nullable();
            $table->timestamp('staff_verified_at')->nullable();
            $table->text('staff_verification_remarks')->nullable();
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

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Report',
            'last_name' => 'Administrator',
        ]);
        DB::table('market_staff')->insert([
            ['staff_id' => 1, 'first_name' => 'Assigned', 'last_name' => 'Staff'],
            ['staff_id' => 2, 'first_name' => 'Reservation', 'last_name' => 'Staff'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        foreach ([
            'audit_logs',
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

    public function test_inventory_and_occupancy_use_unique_active_stalls_and_exclude_pending_and_archived(): void
    {
        $confirmed = $this->createReservation('Confirmed', '2026-12-01', '2026-12-31');
        $pending = $this->createReservation('Pending', '2026-12-01', '2026-12-31');
        $stallOne = $this->createStall('A-01', 'Section A', 'Occupied', 'GF-BLOCK-1-STALL-01');
        $stallTwo = $this->createStall('A-02', 'Section A', 'Occupied', 'GF-BLOCK-1-STALL-02');
        $stallThree = $this->createStall('B-01', 'Section B', 'Reserved', 'GF-BLOCK-2-STALL-01');
        $stallFour = $this->createStall('B-02', 'Section B', 'Available', 'GF-BLOCK-2-STALL-02');
        $staleOccupied = $this->createStall('B-03', 'Section B', 'Occupied');
        $archived = $this->createStall('A-03', 'Section A', 'Occupied', 'GF-BLOCK-1-STALL-03', true);

        $this->attachReservation($confirmed, $stallOne, '2026-12-01', '2026-12-31');
        $this->attachReservation($confirmed, $stallTwo, '2026-12-01', '2026-12-31');
        $this->attachReservation($confirmed, $archived, '2026-12-01', '2026-12-31');
        $this->attachReservation($pending, $stallThree, '2026-12-01', '2026-12-31');

        $this->adminSession()
            ->get($this->reportUrl())
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary): bool =>
                $summary['metrics']['total_stalls'] === 6
                && $summary['metrics']['active_stalls'] === 5
                && $summary['metrics']['archived_stalls'] === 1
                && $summary['metrics']['occupied_stalls'] === 2
                && $summary['metrics']['available_stalls'] === 1
                && $summary['metrics']['other_active_stalls'] === 2
                && $summary['metrics']['occupancy_rate'] === 40.0
                && $summary['by_section'][0]['total'] === 2
                && $summary['by_section'][0]['occupied'] === 2
            )
            ->assertSeeText('Pending requests are not occupied')
            ->assertSeeText('A-01')
            ->assertSeeText('A-02')
            ->assertSeeText('Other (saved status: Occupied)')
            ->assertSeeText('A-03');
    }

    public function test_filters_search_by_stall_or_vendor_and_staff_assignment(): void
    {
        $vendorId = $this->createVendor('North Market Goods');
        $reservation = $this->createReservation(
            'Confirmed',
            '2026-12-01',
            '2026-12-31',
            $vendorId
        );
        $stall = $this->createStall('Searchable-01', 'Section A');
        $this->attachReservation(
            $reservation,
            $stall,
            '2026-12-01',
            '2026-12-31',
            2
        );
        $this->createStall('Other-01', 'Section B', 'Available', 'GF-BLOCK-2-STALL-01');

        $this->adminSession()
            ->get($this->reportUrl(['search' => 'North Market']))
            ->assertOk()
            ->assertSeeText('Searchable-01')
            ->assertSeeText('North Market Goods')
            ->assertDontSeeText('Other-01');

        $this->adminSession()
            ->get($this->reportUrl(['search' => 'Searchable-01']))
            ->assertOk()
            ->assertSeeText('Searchable-01')
            ->assertDontSeeText('Other-01');

        $this->adminSession()
            ->get($this->reportUrl(['staff_id' => 2]))
            ->assertOk()
            ->assertSeeText('Searchable-01')
            ->assertSeeText('Reservation: Reservation Staff')
            ->assertDontSeeText('Other-01');

        $this->adminSession()
            ->get($this->reportUrl(['section' => 'Section B']))
            ->assertOk()
            ->assertSeeText('Other-01')
            ->assertDontSeeText('Searchable-01');
    }

    public function test_stall_status_occupancy_and_block_filters_are_applied(): void
    {
        $reservation = $this->createReservation('Confirmed', '2026-12-01', '2026-12-31');
        $occupied = $this->createStall('Occupied-01', 'Ground Floor', 'Available', 'GF-BLOCK-4-STALL-01');
        $available = $this->createStall('Available-01', 'Ground Floor', 'Available', 'GF-BLOCK-4-STALL-02');
        $archived = $this->createStall('Archived-01', 'Ground Floor', 'Available', 'GF-BLOCK-4-STALL-03', true);
        $this->attachReservation($reservation, $occupied, '2026-12-01', '2026-12-31');

        $this->adminSession()
            ->get($this->reportUrl([
                'block' => '4',
                'occupancy_status' => 'occupied',
                'stall_status' => 'Available',
            ]))
            ->assertOk()
            ->assertSeeText('Occupied-01')
            ->assertDontSeeText('Available-01')
            ->assertDontSeeText('Archived-01');

        $this->adminSession()
            ->get($this->reportUrl(['occupancy_status' => 'archived']))
            ->assertOk()
            ->assertSeeText('Archived-01');
    }

    public function test_activity_uses_audit_timestamps_and_custom_period_validation(): void
    {
        $this->createStall('Archived-01', 'Section A', 'Available', null, true);
        foreach ([
            ['Stalls', 'archived', 'Archived stall.', 'STALL-1', '2026-12-10 10:00:00'],
            ['Stalls', 'archived', 'Archived stall again.', 'STALL-1', '2026-12-11 10:00:00'],
            ['Stalls', 'restored', 'Restored stall.', 'STALL-2', '2026-11-30 10:00:00'],
            ['Reservations', 'status_updated', 'Changed reservation status to Confirmed.', 'RES-1001', '2026-12-15 10:00:00'],
            ['Reservations', 'status_updated', 'Changed reservation status to Cancelled.', 'RES-1002', '2026-12-20 10:00:00'],
        ] as [$module, $action, $description, $affectedRecordId, $createdAt]) {
            DB::table('audit_logs')->insert([
                'actor_type' => 'admin',
                'action' => $action,
                'module' => $module,
                'description' => $description,
                'affected_record_id' => $affectedRecordId,
                'created_at' => $createdAt,
            ]);
        }

        $this->adminSession()
            ->get($this->reportUrl([
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertViewHas('activity', fn (array $activity): bool =>
                $activity['archived'] === 1
                && $activity['restored'] === 0
                && $activity['confirmed_status_updates'] === 1
                && $activity['cancelled_status_updates'] === 1
            )
            ->assertSeeText('Confirmed-status events were logged')
            ->assertSeeText('unique stall set are not recorded');

        $this->adminSession()
            ->get($this->reportUrl([
                'period' => 'custom',
                'date_from' => '2026-12-31',
                'date_to' => '2026-12-01',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('date_to');
    }

    public function test_directory_sorting_pagination_and_empty_state_preserve_filters(): void
    {
        for ($index = 1; $index <= 27; $index++) {
            $this->createStall(
                sprintf('Page-%02d', $index),
                'Section A',
                'Available'
            );
        }

        $this->adminSession()
            ->get($this->reportUrl([
                'section' => 'Section A',
                'sort' => 'stall_number',
                'direction' => 'desc',
                'stall_page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('stalls', fn ($stalls): bool =>
                $stalls->total() === 27
                && $stalls->currentPage() === 2
                && $stalls->count() === 2
            )
            ->assertSee('section=Section')
            ->assertSee('direction=desc');

        $this->adminSession()
            ->get($this->reportUrl(['search' => 'no matching stall']))
            ->assertOk()
            ->assertSeeText('No stalls match these filters.');
    }

    public function test_custom_range_export_and_authorization_are_protected(): void
    {
        $stall = $this->createStall('Export-01', 'Section A');
        $response = $this->adminSession()
            ->get(route('admin.reports.markets-stalls.export', [
                'category' => 'markets-stalls',
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $content = $response->streamedContent();
        $this->assertStringContainsString('Markets & Stalls report', $content);
        $this->assertStringContainsString('Export-01', $content);
        $this->assertStringContainsString('Reporting period', $content);

        $this->assertDatabaseHas('stall', ['stall_id' => $stall]);
    }

    public function test_unauthorized_market_report_access_redirects_to_admin_login(): void
    {
        $this->get($this->reportUrl())->assertRedirect(route('admin.login'));
    }

    private function reportUrl(array $filters = []): string
    {
        return route('admin.reports.index', array_merge([
            'category' => 'markets-stalls',
            'period' => 'monthly',
            'date' => '2026-12-15',
        ], $filters));
    }

    private function adminSession(): static
    {
        return $this->withSession(['admin_id' => 1]);
    }

    private function createVendor(string $businessName): int
    {
        return (int) DB::table('vendor')->insertGetId([
            'first_name' => 'Private',
            'last_name' => 'Vendor',
            'business_name' => $businessName,
            'status' => 'Active',
        ]);
    }

    private function createStall(
        string $number,
        string $section,
        string $status = 'Available',
        ?string $mapId = null,
        bool $archived = false
    ): int {
        return (int) DB::table('stall')->insertGetId([
            'staff_id' => 1,
            'stall_number' => $number,
            'stall_location' => $section,
            'stall_status' => $status,
            'map_id' => $mapId,
            'is_archived' => $archived,
        ]);
    }

    private function createReservation(
        string $status,
        string $startDate,
        string $endDate,
        ?int $vendorId = null
    ): int {
        return (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'reservation_status' => $status,
            'reservation_date' => $startDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'total_amount' => 1000,
            'contract_finalization_status' => 'Finalized',
        ]);
    }

    private function attachReservation(
        int $reservationId,
        int $stallId,
        ?string $startDate,
        ?string $endDate,
        ?int $responsibleStaffId = null
    ): void {
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'responsible_staff_id' => $responsibleStaffId,
        ]);
    }
}
