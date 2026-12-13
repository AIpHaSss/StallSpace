<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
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
            $table->string('stall_number');
            $table->string('stall_location')->nullable();
            $table->string('stall_type')->nullable();
            $table->string('stall_status')->default('Available');
            $table->string('map_id')->nullable();
            $table->decimal('rental_price', 10, 2)->nullable();
            $table->boolean('is_archived')->default(false);
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->string('reservation_status');
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->unsignedInteger('reservation_id');
            $table->unsignedInteger('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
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
            'reservation_request_stall',
            'reservation_requests',
            'reservation_stall',
            'reservation',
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
}
