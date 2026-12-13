<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketStaffPortalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('first_name', 50);
            $table->string('middle_name', 50)->nullable();
            $table->string('last_name', 50);
            $table->string('business_name', 150)->nullable();
            $table->string('status', 20);
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->integer('staff_id');
            $table->string('stall_number', 20);
            $table->string('map_id', 100)->nullable();
            $table->string('stall_status', 30)->nullable();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id');
            $table->date('reservation_date');
            $table->string('reservation_status', 30)->default('Pending');
            $table->decimal('total_amount', 10, 2)->default(0);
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
            $table->decimal('amount', 10, 2);
            $table->string('payment_status', 30)->default('Recorded');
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
            $table->string('installment_status', 20)->default('Upcoming');
            $table->timestamps();
        });

        Schema::create('market_staff_blocks', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('staff_id');
            $table->unsignedTinyInteger('block_number')->unique();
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
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('market_staff_blocks');
        Schema::dropIfExists('installment_schedule_items');
        Schema::dropIfExists('installment_schedule');
        Schema::dropIfExists('payment');
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('market_staff');

        parent::tearDown();
    }

    public function test_market_staff_base_path_redirects_to_login(): void
    {
        $this->get('/market-staff')
            ->assertRedirect(route('market-staff.login'));
    }

    public function test_dashboard_statistics_and_recent_data_are_scoped_to_the_authenticated_staff_member(): void
    {
        $staffId = $this->createStaff('Alex', 'Assigned');
        $otherStaffId = $this->createStaff('Taylor', 'Other');

        $activeVendorId = $this->createVendor($staffId, 'Active', 'Assigned Vendor');
        $this->createVendor($staffId, 'Pending', 'Pending Vendor');
        $this->createVendor($staffId, 'Inactive', 'Inactive Vendor');
        $otherVendorId = $this->createVendor($otherStaffId, 'Active', 'Secret Vendor');

        $availableStallId = $this->createStall($staffId, 'A-01', 'Available');
        $reservedStallId = $this->createStall($staffId, 'A-02', 'Reserved');
        $this->createStall($staffId, 'A-03', 'Occupied');
        $this->createStall($staffId, 'A-04', 'Under Maintenance');
        $otherStallId = $this->createStall($otherStaffId, 'B-01', 'Available');

        $pendingReservationId = $this->createReservation(
            $staffId,
            $activeVendorId,
            'Pending',
            '2026-12-07'
        );
        $confirmedReservationId = $this->createReservation(
            $staffId,
            $activeVendorId,
            'Confirmed',
            '2026-12-06'
        );
        $otherReservationId = $this->createReservation(
            $otherStaffId,
            $otherVendorId,
            'Pending',
            '2026-12-08'
        );

        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => $pendingReservationId,
                'stall_id' => $reservedStallId,
                'responsible_staff_id' => $staffId,
                'start_date' => '2026-12-10',
                'end_date' => null,
                'rental_months' => 1,
                'rental_amount' => 1000,
            ],
            [
                'reservation_id' => $confirmedReservationId,
                'stall_id' => $availableStallId,
                'responsible_staff_id' => $staffId,
                'start_date' => '2026-12-01',
                'end_date' => null,
                'rental_months' => 1,
                'rental_amount' => 1000,
            ],
            [
                'reservation_id' => $otherReservationId,
                'stall_id' => $otherStallId,
                'responsible_staff_id' => $otherStaffId,
                'start_date' => '2026-12-10',
                'end_date' => null,
                'rental_months' => 1,
                'rental_amount' => 1000,
            ],
        ]);
        DB::table('stall')->where('stall_id', $availableStallId)->update([
            'map_id' => 'MAP-A-01',
        ]);
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $confirmedReservationId,
            'total_amount' => 1000,
            'number_of_months' => 1,
            'monthly_amount' => 1000,
            'first_due_date' => '2026-12-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('installment_schedule_items')->insert([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2027-01-01',
            'amount_due' => 1000,
            'amount_paid' => 250,
            'installment_status' => 'Partially Paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('payment')->insert([
            [
                'reservation_id' => $pendingReservationId,
                'staff_id' => $staffId,
                'amount' => 1200,
                'payment_status' => 'Paid',
            ],
            [
                'reservation_id' => $pendingReservationId,
                'staff_id' => $staffId,
                'amount' => 500,
                'payment_status' => 'Recorded',
            ],
            [
                'reservation_id' => $pendingReservationId,
                'staff_id' => $otherStaffId,
                'amount' => 9000,
                'payment_status' => 'Paid',
            ],
        ]);

        DB::table('market_staff_blocks')->insert([
            ['staff_id' => $staffId, 'block_number' => 3],
            ['staff_id' => $otherStaffId, 'block_number' => 8],
        ]);

        $this->createAudit($staffId, 'login', 'Staff signed in.');
        $this->createAudit($otherStaffId, 'updated', 'Other staff private activity.');

        $response = $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.dashboard'))
            ->assertOk()
            ->assertViewHas('vendorStats', fn ($stats) => (int) $stats->total === 3
                && (int) $stats->active === 1
                && (int) $stats->pending === 1)
            ->assertViewHas('stallStats', fn ($stats) => (int) $stats->total === 4
                && (int) $stats->available === 1
                && (int) $stats->reserved === 1
                && (int) $stats->occupied === 1)
            ->assertViewHas('pendingReservations', 1)
            ->assertViewHas('paymentStats', fn ($stats) => (int) $stats->count === 3
                && (float) $stats->paid_total === 10700.0)
            ->assertViewHas('installmentItems', fn ($items) => $items->count() === 1
                && $items->first()->installment_status === 'Partially Paid'
                && $items->first()->outstanding_balance === 750.0)
            ->assertViewHas('installmentSummary', fn ($summary) => $summary['outstanding'] === 750.0
                && $summary['partially_paid'] === 1)
            ->assertViewHas('recentReservations', fn ($reservations) => $reservations->count() === 2)
            ->assertViewHas('recentActivity', fn ($activities) => $activities->count() === 1)
            ->assertViewHas('assignedBlocks', fn ($blocks) => $blocks->map(fn ($block) => (int) $block)->all() === [3])
            ->assertSee('class="portal-nav-link is-active"', false)
            ->assertSee('aria-current="page"', false)
            ->assertSee('data-portal-sidebar-width-toggle', false)
            ->assertSee('data-preference-key="stallspace.market-staff-sidebar.'.$staffId.'.width"', false)
            ->assertSeeText('Sign out')
            ->assertDontSeeText('Market Staff Portal')
            ->assertDontSee('<span>Notifications</span>', false)
            ->assertSeeText('Assigned Vendor')
            ->assertDontSeeText('Secret Vendor')
            ->assertDontSeeText('B-01')
            ->assertDontSeeText('Other staff private activity.')
            ->assertSeeText('Block 3')
            ->assertSeeText('MAP-A-01')
            ->assertDontSeeText('Block 8');

        $this->assertSame($staffId, (int) $response->viewData('marketStaff')->staff_id);
    }

    public function test_dashboard_shared_financial_figures_follow_stall_responsibility_for_unassigned_vendor(): void
    {
        $staffAId = $this->createStaff('Staff', 'A');
        $staffBId = $this->createStaff('Staff', 'B');
        $coordinatorId = $this->createStaff('Coordinator', 'Only');
        $vendorId = $this->createVendor(null, 'Active', 'Maria Santos');
        $stallAId = $this->createStall($staffAId, 'A-01', 'Occupied');
        $stallBId = $this->createStall($staffBId, 'B-01', 'Occupied');
        $reservationId = $this->createReservation(
            $coordinatorId,
            $vendorId,
            'Confirmed',
            '2026-12-01'
        );

        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => $reservationId,
                'stall_id' => $stallAId,
                'responsible_staff_id' => $staffAId,
                'monthly_rental_rate' => 177,
                'rental_amount' => 1777,
            ],
            [
                'reservation_id' => $reservationId,
                'stall_id' => $stallBId,
                'responsible_staff_id' => $staffBId,
                'monthly_rental_rate' => 288,
                'rental_amount' => 2888,
            ],
        ]);
        DB::table('payment')->insert([
            [
                'reservation_id' => $reservationId,
                'staff_id' => $coordinatorId,
                'amount' => 200,
                'payment_status' => 'Paid',
            ],
            [
                'reservation_id' => $reservationId,
                'staff_id' => $coordinatorId,
                'amount' => 100,
                'payment_status' => 'Recorded',
            ],
        ]);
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
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2027-01-01',
            'amount_due' => 1000,
            'amount_paid' => 250,
            'installment_status' => 'Partially Paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([
            [$staffAId, 'A-01', 'B-01'],
            [$staffBId, 'B-01', 'A-01'],
        ] as [$staffId, $visibleStall, $hiddenStall]) {
            $this->withSession(['market_staff_id' => $staffId])
                ->get(route('market-staff.dashboard'))
                ->assertOk()
                ->assertViewHas('paymentStats', fn ($stats) => (int) $stats->count === 2
                    && (float) $stats->paid_total === 300.0)
                ->assertViewHas('installmentSummary', fn ($summary) => $summary['outstanding'] === 750.0
                    && $summary['partially_paid'] === 1)
                ->assertSeeText($visibleStall)
                ->assertDontSeeText($hiddenStall)
                ->assertDontSee('₱177.00', false)
                ->assertDontSee('₱288.00', false)
                ->assertDontSee('₱1,777.00', false)
                ->assertDontSee('₱2,888.00', false);
        }

        $this->withSession(['market_staff_id' => $coordinatorId])
            ->get(route('market-staff.dashboard'))
            ->assertOk()
            ->assertViewHas('paymentStats', fn ($stats) => (int) $stats->count === 0
                && (float) $stats->paid_total === 0.0)
            ->assertViewHas('installmentSummary', fn ($summary) => $summary['outstanding'] === 0.0
                && $summary['partially_paid'] === 0)
            ->assertDontSeeText('A-01')
            ->assertDontSeeText('B-01');

        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $reservationId,
            'staff_id' => $coordinatorId,
        ]);
        $this->assertDatabaseHas('payment', [
            'reservation_id' => $reservationId,
            'staff_id' => $coordinatorId,
        ]);
    }

    public function test_dashboard_summarizes_all_scoped_installments_but_displays_at_most_twenty(): void
    {
        $staffId = $this->createStaff('Alex', 'Assigned');
        $otherStaffId = $this->createStaff('Taylor', 'Other');
        $vendorId = $this->createVendor($staffId, 'Active', 'Assigned Vendor');
        $otherVendorId = $this->createVendor($otherStaffId, 'Active', 'Other Vendor');
        $reservationId = $this->createReservation(
            $staffId,
            $vendorId,
            'Confirmed',
            today()->toDateString()
        );
        $otherReservationId = $this->createReservation(
            $otherStaffId,
            $otherVendorId,
            'Confirmed',
            today()->toDateString()
        );
        $staffStallId = $this->createStall($staffId, 'S-01', 'Occupied');
        $otherStallId = $this->createStall($otherStaffId, 'S-02', 'Occupied');
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => $reservationId,
                'stall_id' => $staffStallId,
                'responsible_staff_id' => $staffId,
            ],
            [
                'reservation_id' => $otherReservationId,
                'stall_id' => $otherStallId,
                'responsible_staff_id' => $otherStaffId,
            ],
        ]);
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 24000,
            'number_of_months' => 24,
            'monthly_amount' => 1000,
            'first_due_date' => today()->toDateString(),
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherScheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $otherReservationId,
            'total_amount' => 2000,
            'number_of_months' => 4,
            'monthly_amount' => 500,
            'first_due_date' => today()->toDateString(),
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $installments = [];
        $installmentNumber = 1;
        foreach ([
            [5, today()->subDay()->toDateString(), 0, 1000],
            [3, today()->toDateString(), 0, 1000],
            [6, today()->addDays(7)->toDateString(), 200, 1000],
            [10, today()->addDays(7)->toDateString(), 0, 1000],
        ] as [$count, $dueDate, $amountPaid, $amountDue]) {
            for ($index = 0; $index < $count; $index++) {
                $installments[] = [
                    'schedule_id' => $scheduleId,
                    'installment_number' => $installmentNumber++,
                    'due_date' => $dueDate,
                    'amount_due' => $amountDue,
                    'amount_paid' => $amountPaid,
                    'installment_status' => 'Upcoming',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }
        DB::table('installment_schedule_items')->insert($installments);
        DB::table('installment_schedule_items')->insert([
            [
                'schedule_id' => $otherScheduleId,
                'installment_number' => 1,
                'due_date' => today()->subDay()->toDateString(),
                'amount_due' => 500,
                'amount_paid' => 0,
                'installment_status' => 'Overdue',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'schedule_id' => $otherScheduleId,
                'installment_number' => 2,
                'due_date' => today()->subDay()->toDateString(),
                'amount_due' => 500,
                'amount_paid' => 0,
                'installment_status' => 'Overdue',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'schedule_id' => $otherScheduleId,
                'installment_number' => 3,
                'due_date' => today()->subDay()->toDateString(),
                'amount_due' => 500,
                'amount_paid' => 0,
                'installment_status' => 'Overdue',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'schedule_id' => $otherScheduleId,
                'installment_number' => 4,
                'due_date' => today()->subDay()->toDateString(),
                'amount_due' => 500,
                'amount_paid' => 0,
                'installment_status' => 'Overdue',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $response = $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.dashboard'))
            ->assertOk()
            ->assertViewHas('installmentItems', fn ($items) => $items->count() === 20
                && $items->every(
                    fn ($item): bool => (int) $item->schedule->reservation->vendor->staff_id === $staffId
                ))
            ->assertViewHas('installmentSummary', fn ($summary) => $summary['outstanding'] === 22800.0
                && $summary['overdue'] === 5
                && $summary['due'] === 3
                && $summary['partially_paid'] === 6
                && $summary['upcoming'] === 10)
            ->assertSeeText('Showing up to 20 installments.')
            ->assertSeeText('MARKET STAFF WORKSPACE')
            ->assertSeeText('Welcome, Alex Assigned')
            ->assertSeeText('Manage assigned vendors, stalls, reservations, and rental records.')
            ->assertSee('<span class="portal-welcome__mark" aria-hidden="true">S</span>', false);

        $this->assertSame($staffId, (int) $response->viewData('marketStaff')->staff_id);
    }

    public function test_unauthenticated_users_cannot_access_dashboard_profile_or_placeholder_pages(): void
    {
        $protectedGetRoutes = [
            'market-staff.dashboard',
            'market-staff.profile.edit',
            'market-staff.vendors.index',
            'market-staff.stalls.index',
            'market-staff.reservations.index',
            'market-staff.payments.index',
            'market-staff.requests.index',
            'market-staff.notifications.index',
        ];

        foreach ($protectedGetRoutes as $routeName) {
            $this->get(route($routeName))
                ->assertRedirect(route('market-staff.login'));
        }

        $this->get(route('market-staff.reservations.show', 1))
            ->assertRedirect(route('market-staff.login'));

        $this->put(route('market-staff.profile.update'), [])
            ->assertRedirect(route('market-staff.login'));

        $this->get('/market-staff/reservations/create')
            ->assertNotFound();

        $this->post('/market-staff/reservations', [])
            ->assertStatus(405);
    }

    public function test_inactive_staff_are_denied_access_to_the_portal(): void
    {
        $staffId = $this->createStaff('Inactive', 'Member', 'Inactive');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.dashboard'))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionMissing('market_staff_id');
    }

    public function test_staff_can_view_and_update_only_safe_contact_fields_on_their_own_profile(): void
    {
        $staffId = $this->createStaff(
            'Alex',
            'Profile',
            'Active',
            'alex.profile',
            'alex@example.test',
            '09171234567'
        );
        $otherStaffId = $this->createStaff(
            'Taylor',
            'Private',
            'Active',
            'taylor.private',
            'taylor@example.test',
            '09179876543'
        );

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.profile.edit'))
            ->assertOk()
            ->assertSeeText('Alex Profile')
            ->assertSeeText('alex.profile')
            ->assertSeeText('Active')
            ->assertSee('value="alex@example.test"', false)
            ->assertDontSeeText('Taylor Private')
            ->assertDontSee('name="username"', false)
            ->assertDontSee('password_hash', false);

        $this->put(route('market-staff.profile.update'), [
            'email' => 'alex.updated@example.test',
            'contact_number' => '09171112223',
            'staff_id' => $otherStaffId,
            'first_name' => 'Changed',
            'last_name' => 'Name',
            'username' => 'changed.username',
            'status' => 'Inactive',
        ])->assertRedirect(route('market-staff.profile.edit'))
            ->assertSessionHas('market_staff_id', $staffId);

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staffId,
            'first_name' => 'Alex',
            'last_name' => 'Profile',
            'email' => 'alex.updated@example.test',
            'contact_number' => '09171112223',
            'username' => 'alex.profile',
            'status' => 'Active',
        ]);
        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $otherStaffId,
            'first_name' => 'Taylor',
            'email' => 'taylor@example.test',
            'contact_number' => '09179876543',
            'username' => 'taylor.private',
            'status' => 'Active',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'market_staff',
            'actor_id' => $staffId,
            'action' => 'profile_updated',
            'module' => 'Market Staff Profile',
        ]);
    }

    public function test_profile_rejects_invalid_contact_data_without_saving_it(): void
    {
        $staffId = $this->createStaff(
            'Alex',
            'Profile',
            'Active',
            'alex.profile',
            'alex@example.test',
            '09171234567'
        );

        $this->withSession(['market_staff_id' => $staffId])
            ->put(route('market-staff.profile.update'), [
                'email' => 'not-an-email',
                'contact_number' => 'abc',
            ])
            ->assertSessionHasErrors(['email', 'contact_number']);

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staffId,
            'email' => 'alex@example.test',
            'contact_number' => '09171234567',
        ]);
    }

    public function test_notification_inbox_is_accessible_to_staff_and_shows_its_empty_state(): void
    {
        $staffId = $this->createStaff('Portal', 'Member');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.notifications.index'))
            ->assertOk()
            ->assertSeeText('Notifications')
            ->assertSeeText('Your notifications will appear here when available.');
    }

    private function createStaff(
        string $firstName,
        string $lastName,
        string $status = 'Active',
        ?string $username = null,
        ?string $email = null,
        ?string $contactNumber = null
    ): int {
        return DB::table('market_staff')->insertGetId([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'contact_number' => $contactNumber,
            'status' => $status,
            'created_at' => '2026-12-01 09:00:00',
            'username' => $username,
            'password_hash' => null,
            'must_change_password' => false,
        ]);
    }

    private function createVendor(?int $staffId, string $status, string $name): int
    {
        return DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => $name,
            'last_name' => 'Merchant',
            'status' => $status,
        ]);
    }

    private function createStall(int $staffId, string $stallNumber, string $status): int
    {
        return DB::table('stall')->insertGetId([
            'staff_id' => $staffId,
            'stall_number' => $stallNumber,
            'stall_status' => $status,
        ]);
    }

    private function createReservation(
        int $staffId,
        int $vendorId,
        string $status,
        string $reservationDate
    ): int {
        return DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'reservation_date' => $reservationDate,
            'reservation_status' => $status,
            'total_amount' => 1000,
        ]);
    }

    private function createAudit(int $staffId, string $action, string $description): void
    {
        DB::table('audit_logs')->insert([
            'actor_type' => 'market_staff',
            'actor_id' => $staffId,
            'actor_name' => 'Market Staff',
            'action' => $action,
            'module' => 'Authentication',
            'description' => $description,
            'created_at' => now(),
        ]);
    }
}
