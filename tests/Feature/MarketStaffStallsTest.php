<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketStaffStallsTest extends TestCase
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
        });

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

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->integer('staff_id');
            $table->string('stall_number', 20);
            $table->string('stall_location', 100)->nullable();
            $table->string('stall_type', 50)->nullable();
            $table->string('stall_status', 30)->nullable()->default('Available');
            $table->string('map_id', 100)->nullable();
            $table->decimal('rental_price', 10, 2)->nullable();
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
            $table->string('reservation_status', 30)->default('Pending');
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->integer('staff_id');
            $table->integer('vendor_id');
            $table->date('reservation_date');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('request_status', 20)->default('Pending');
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        Schema::create('market_staff_blocks', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('staff_id');
            $table->unsignedTinyInteger('block_number')->unique();
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'market_staff_blocks',
            'reservation_request_stall',
            'reservation_requests',
            'reservation_stall',
            'reservation',
            'stall',
            'vendor',
            'market_staff',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_directory_only_lists_non_archived_stalls_assigned_to_the_authenticated_staff_member(): void
    {
        $staffId = $this->createStaff('Alex', 'Assigned');
        $otherStaffId = $this->createStaff('Taylor', 'Other');
        $assignedStallId = $this->createStall($staffId, 'A-01');
        $archivedStallId = $this->createStall($staffId, 'A-02', archived: true);
        $this->createStall($otherStaffId, 'B-01');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index'))
            ->assertOk()
            ->assertSeeText('A-01')
            ->assertDontSeeText('A-02')
            ->assertDontSeeText('B-01')
            ->assertSeeText('Read-only')
            ->assertViewHas('stalls', fn ($stalls) => $stalls->total() === 1
                && (int) $stalls->first()->stall_id === $assignedStallId);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.show', $archivedStallId))
            ->assertNotFound();
    }

    public function test_directory_searches_stall_number_location_and_map_id(): void
    {
        $staffId = $this->createStaff('Search', 'Member');
        $this->createStall($staffId, 'S-101', location: 'North aisle');
        $this->createStall($staffId, 'S-102', location: 'South aisle');
        $this->createStall($staffId, 'S-103', mapId: 'GF-BLOCK-03-STALL-17');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', ['q' => 'S-101']))
            ->assertOk()
            ->assertSeeText('S-101')
            ->assertDontSeeText('S-102');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', ['q' => 'North aisle']))
            ->assertOk()
            ->assertSeeText('S-101')
            ->assertDontSeeText('S-102');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', ['q' => 'GF-BLOCK-03']))
            ->assertOk()
            ->assertSeeText('S-103')
            ->assertDontSeeText('S-101');
    }

    public function test_directory_filters_by_status_and_assigned_block(): void
    {
        $staffId = $this->createStaff('Filter', 'Member');
        $otherStaffId = $this->createStaff('Other', 'Member');
        DB::table('market_staff_blocks')->insert([
            ['staff_id' => $staffId, 'block_number' => 3],
            ['staff_id' => $otherStaffId, 'block_number' => 8],
        ]);
        $this->createStall($staffId, 'A-01', status: 'Available', mapId: 'GF-BLOCK-03-STALL-01');
        $this->createStall($staffId, 'A-02', status: 'Under Maintenance', mapId: 'GF-BLOCK-03-STALL-02');
        $this->createStall($staffId, 'B-01', status: 'Available', mapId: 'GF-BLOCK-08-STALL-01');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', ['status' => 'Available']))
            ->assertOk()
            ->assertSeeText('A-01')
            ->assertSeeText('B-01')
            ->assertDontSeeText('A-02');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', ['block' => 3]))
            ->assertOk()
            ->assertSeeText('A-01')
            ->assertSeeText('A-02')
            ->assertDontSeeText('B-01');
    }

    public function test_directory_paginates_and_preserves_filters_in_pagination_links(): void
    {
        $staffId = $this->createStaff('Page', 'Member');

        for ($number = 1; $number <= 37; $number++) {
            $this->createStall($staffId, 'Paged-'.$number, status: 'Available');
        }

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', [
                'q' => 'Paged-',
                'status' => 'Available',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('stalls', fn ($stalls) => $stalls->total() === 37
                && $stalls->currentPage() === 2
                && $stalls->count() === 12)
            ->assertSee('q=Paged-&amp;status=Available', false)
            ->assertSeeText('Showing 13–24 of 37 stalls')
            ->assertSee('aria-label="Pagination"', false)
            ->assertSee('class="current" aria-current="page">2</span>', false)
            ->assertSee('rel="prev"', false)
            ->assertSee('rel="next"', false);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', [
                'q' => 'Paged-',
                'status' => 'Available',
                'page' => 1,
            ]))
            ->assertOk()
            ->assertSeeText('Showing 1–12 of 37 stalls')
            ->assertSee('class="disabled" aria-disabled="true">Previous</span>', false)
            ->assertSee('class="current" aria-current="page">1</span>', false);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', [
                'q' => 'Paged-',
                'status' => 'Available',
                'page' => 4,
            ]))
            ->assertOk()
            ->assertSeeText('Showing 37–37 of 37 stalls')
            ->assertSee('class="current" aria-current="page">4</span>', false)
            ->assertSee('class="disabled" aria-disabled="true">Next</span>', false);
    }

    public function test_directory_shows_zero_range_for_empty_results_without_pagination_controls(): void
    {
        $staffId = $this->createStaff('Empty', 'Results');
        $this->createStall($staffId, 'Existing-01');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.index', ['q' => 'No matching stall']))
            ->assertOk()
            ->assertSeeText('Showing 0–0 of 0 stalls')
            ->assertDontSee('aria-label="Pagination"', false)
            ->assertViewHas('stalls', fn ($stalls) => $stalls->total() === 0
                && $stalls->firstItem() === null
                && $stalls->lastItem() === null);
    }

    public function test_staff_can_view_scoped_stall_details_and_associated_reservation_history_without_mutation(): void
    {
        $staffId = $this->createStaff('Detail', 'Member');
        $otherStaffId = $this->createStaff('Other', 'Member');
        $stallId = $this->createStall(
            $staffId,
            'D-01',
            status: 'Occupied',
            location: 'East wing',
            mapId: 'GF-BLOCK-03-STALL-01'
        );
        $vendorId = $this->createVendor($staffId, 'Assigned Vendor', 'assigned-secret-code');
        $otherVendorId = $this->createVendor($otherStaffId, 'Private Vendor', 'private-secret-code');
        $reservationDate = now()->toDateString();
        $reservationId = $this->createReservation(
            $staffId,
            $vendorId,
            $reservationDate,
            'Confirmed',
            $reservationDate,
            null
        );
        $this->attachReservation($reservationId, $stallId, $reservationDate);
        $otherReservationId = $this->createReservation(
            $otherStaffId,
            $otherVendorId,
            $reservationDate,
            'Pending',
            $reservationDate,
            null
        );
        $this->attachReservation(
            $otherReservationId,
            $stallId,
            $reservationDate,
            $otherStaffId
        );
        $this->createPendingRequest(
            $otherStaffId,
            $otherVendorId,
            $stallId,
            $reservationDate,
            $otherStaffId
        );

        $stallBefore = DB::table('stall')->where('stall_id', $stallId)->first();

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.show', $stallId))
            ->assertOk()
            ->assertSeeText('D-01')
            ->assertSeeText('East wing')
            ->assertSeeText('Current stall status')
            ->assertSeeText('Occupied')
            ->assertSeeText('Assigned Vendor Merchant')
            ->assertSeeText('Reservation history')
            ->assertSeeText("#{$reservationId}")
            ->assertDontSeeText('Private Vendor')
            ->assertDontSee('assigned-secret-code', false)
            ->assertDontSee('private-secret-code', false)
            ->assertDontSee('password_hash', false)
            ->assertDontSee('Edit stall', false)
            ->assertDontSee('Transfer stall', false)
            ->assertDontSee('Archive stall', false)
            ->assertViewHas('hasAllocationConflictToday', true);

        $this->assertEquals(
            $stallBefore,
            DB::table('stall')->where('stall_id', $stallId)->first()
        );
    }

    public function test_staff_cannot_view_another_staff_members_stall_by_changing_the_url(): void
    {
        $staffId = $this->createStaff('Assigned', 'Member');
        $otherStaffId = $this->createStaff('Other', 'Member');
        $otherStallId = $this->createStall($otherStaffId, 'Private-01');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.show', $otherStallId))
            ->assertNotFound();
    }

    public function test_pending_request_conflict_does_not_replace_or_mutate_under_maintenance_status(): void
    {
        $staffId = $this->createStaff('Maintenance', 'Member');
        $stallId = $this->createStall($staffId, 'M-01', status: 'Under Maintenance');
        $vendorId = $this->createVendor($staffId, 'Requesting', 'request-secret');
        $this->createPendingRequest($staffId, $vendorId, $stallId, now()->toDateString());
        $stallBefore = DB::table('stall')->where('stall_id', $stallId)->first();

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stalls.show', $stallId))
            ->assertOk()
            ->assertSeeText('Under Maintenance')
            ->assertSeeText('An overlapping reservation or pending request exists')
            ->assertViewHas('hasAllocationConflictToday', true);

        $this->assertEquals(
            $stallBefore,
            DB::table('stall')->where('stall_id', $stallId)->first()
        );
    }

    public function test_unauthenticated_users_are_redirected_from_stall_directory_and_details(): void
    {
        $this->get(route('market-staff.stalls.index'))
            ->assertRedirect(route('market-staff.login'));

        $this->get(route('market-staff.stalls.show', 1))
            ->assertRedirect(route('market-staff.login'));
    }

    private function createStaff(string $firstName, string $lastName): int
    {
        return (int) DB::table('market_staff')->insertGetId([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'status' => 'Active',
            'username' => strtolower($firstName.'.'.$lastName),
            'password_hash' => 'not-displayed-hash',
            'must_change_password' => false,
        ]);
    }

    private function createStall(
        int $staffId,
        string $stallNumber,
        string $status = 'Available',
        bool $archived = false,
        ?string $location = null,
        ?string $mapId = null
    ): int {
        return (int) DB::table('stall')->insertGetId([
            'staff_id' => $staffId,
            'stall_number' => $stallNumber,
            'stall_location' => $location,
            'stall_type' => 'Dry Goods',
            'stall_status' => $status,
            'map_id' => $mapId,
            'rental_price' => 1500,
            'is_archived' => $archived,
        ]);
    }

    private function createVendor(int $staffId, string $firstName, string $accessCode): int
    {
        return (int) DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => $firstName,
            'last_name' => 'Merchant',
            'business_name' => $firstName.' Business',
            'status' => 'Active',
            'access_code' => $accessCode,
        ]);
    }

    private function createReservation(
        int $staffId,
        int $vendorId,
        string $reservationDate,
        string $status,
        string $startDate,
        ?string $endDate
    ): int {
        return (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'reservation_date' => $reservationDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'reservation_status' => $status,
            'total_amount' => 1500,
        ]);
    }

    private function attachReservation(
        int $reservationId,
        int $stallId,
        string $startDate,
        ?int $responsibleStaffId = null
    ): void
    {
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $responsibleStaffId
                ?? DB::table('stall')->where('stall_id', $stallId)->value('staff_id'),
            'start_date' => $startDate,
            'end_date' => null,
            'rental_months' => 1,
            'rental_amount' => 1500,
        ]);
    }

    private function createPendingRequest(
        int $staffId,
        int $vendorId,
        int $stallId,
        string $startDate,
        ?int $responsibleStaffId = null
    ): void {
        $requestId = (int) DB::table('reservation_requests')->insertGetId([
            'staff_id' => $staffId,
            'vendor_id' => $vendorId,
            'reservation_date' => $startDate,
            'start_date' => $startDate,
            'end_date' => null,
            'request_status' => 'Pending',
        ]);

        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $responsibleStaffId
                ?? DB::table('stall')->where('stall_id', $stallId)->value('staff_id'),
            'start_date' => $startDate,
            'end_date' => null,
        ]);
    }
}
