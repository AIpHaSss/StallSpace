<?php

namespace Tests\Feature;

use App\Services\AdminReportQueryService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminReportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Manila']);

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('business_name')->nullable();
            $table->string('email')->nullable();
            $table->string('status')->default('Active');
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->string('stall_number');
            $table->string('stall_status')->default('Available');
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

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->unsignedInteger('reservation_id')->nullable();
            $table->string('payment_status')->default('Recorded');
            $table->string('payment_type')->nullable();
            $table->date('payment_date')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
        });

        Schema::create('installment_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->unsignedInteger('reservation_id');
        });

        Schema::create('installment_schedule_items', function (Blueprint $table): void {
            $table->increments('installment_id');
            $table->unsignedInteger('schedule_id');
            $table->unsignedSmallInteger('installment_number')->default(1);
            $table->date('due_date')->nullable();
            $table->decimal('amount_due', 12, 2)->default(0);
            $table->decimal('amount_paid', 12, 2)->default(0);
            $table->string('installment_status')->default('Upcoming');
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->increments('audit_id');
            $table->string('actor_type')->nullable();
            $table->unsignedInteger('actor_id')->nullable();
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
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'audit_logs',
            'installment_schedule_items',
            'installment_schedule',
            'payment',
            'reservation_stall',
            'reservation',
            'stall',
            'vendor',
            'administrator',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_admin_reports_show_six_categories_and_separate_current_snapshots(): void
    {
        $vendorId = $this->createVendor('Alex', 'Market', 'Active');
        $reservationId = $this->createReservation(
            $vendorId,
            'Confirmed',
            '2026-12-10'
        );
        $activeStallId = $this->createStall('Active-01', 'Occupied');
        $archivedStallId = $this->createStall('Archived-01', 'Available', true);
        $this->attachReservation($reservationId, $activeStallId);
        $this->attachReservation($reservationId, $archivedStallId);
        $this->createInstallment($reservationId, 1000, 250);

        $response = $this->adminSession()
            ->get(route('admin.reports.index', [
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertViewHas('metrics', fn (array $metrics): bool =>
                $metrics['reservations']['total'] === 1
                && $metrics['active_stalls'] === 1
                && $metrics['occupied_stalls'] === 1
                && $metrics['archived_stalls'] === 1
                && $metrics['assigned_stalls'] === 1
                && $metrics['current_installment_outstanding'] === 750.0
            )
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 1
            )
            ->assertSeeText('Overview')
            ->assertSeeText('Markets & Stalls')
            ->assertSeeText('Vendors & Documents')
            ->assertSeeText('Reservations & Contracts')
            ->assertSeeText('Payments & Delinquency')
            ->assertSeeText('Operations & Oversight')
            ->assertSeeText('Request submission and approval/review dates are not mixed into these totals.')
            ->assertSeeText('Current scheduled balance')
            ->assertSeeText('Active-01')
            ->assertSeeText('Archived-01');

        $this->assertStringNotContainsString('alex.market@example.test', $response->getContent());
    }

    public function test_payments_delinquency_category_is_available_and_uses_payment_date(): void
    {
        $vendorId = $this->createVendor('Payment', 'Vendor', 'Active');
        $reservationId = $this->createReservation(
            $vendorId,
            'Confirmed',
            '2026-12-10'
        );
        $this->createPayment(
            $reservationId,
            'Paid',
            'Partial Payment',
            125,
            '2026-12-15'
        );
        $this->createPayment(
            $reservationId,
            'Pending',
            'Full Payment',
            900,
            '2026-12-16'
        );

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'category' => 'payments-delinquency',
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertSeeText('Payments & Delinquency')
            ->assertSeeText('Payment transactions')
            ->assertSeeText('payment_date')
            ->assertViewHas('summary', function (array $summary): bool {
                return $summary['metrics']['recorded_collections'] === 125.0
                    && $summary['metrics']['payment_transactions'] === 1
                    && $summary['metrics']['partial_payments'] === 1;
            });
    }

    public function test_operations_oversight_uses_audit_events_and_preserves_actor_attribution(): void
    {
        DB::table('audit_logs')->insert([
            [
                'actor_type' => 'market_staff',
                'actor_id' => 41,
                'actor_name' => 'Original Staff',
                'action' => 'stall_verified',
                'module' => 'Stall Reservations',
                'description' => 'Verified stall responsibility.',
                'affected_record_id' => 'RES-1001',
                'created_at' => '2026-12-15 09:30:00',
            ],
            [
                'actor_type' => 'admin',
                'actor_id' => 7,
                'actor_name' => 'Market Admin',
                'action' => 'reservation_approved',
                'module' => 'Reservations',
                'description' => 'Approved reservation.',
                'affected_record_id' => 'RES-1001',
                'created_at' => '2026-12-15 10:30:00',
            ],
            [
                'actor_type' => 'market_staff',
                'actor_id' => 41,
                'actor_name' => 'Original Staff',
                'action' => 'payment_recorded',
                'module' => 'Payments',
                'description' => 'Recorded a rental payment.',
                'affected_record_id' => 'Payment #1',
                'created_at' => '2026-11-15 10:30:00',
            ],
        ]);

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'category' => 'operations-oversight',
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertSeeText('Operations & Oversight')
            ->assertSeeText('Original Staff')
            ->assertSeeText('Audit activity directory')
            ->assertViewHas('summary', function (array $summary): bool {
                return $summary['metrics']['recorded_events'] === 2
                    && $summary['metrics']['market_staff_events'] === 1
                    && $summary['metrics']['market_admin_events'] === 1;
            })
            ->assertViewHas('staffActivity', function (array $rows): bool {
                return count($rows) === 1
                    && $rows[0]['name'] === 'Original Staff'
                    && $rows[0]['actions'] === 1;
            });
    }

    public function test_custom_date_range_validation_and_reservation_payment_date_bases(): void
    {
        $vendorId = $this->createVendor('Range', 'Vendor');
        $insideReservation = $this->createReservation(
            $vendorId,
            'Confirmed',
            '2026-12-01'
        );
        $endReservation = $this->createReservation(
            $vendorId,
            'Pending',
            '2026-12-31'
        );
        $outsideReservation = $this->createReservation(
            $vendorId,
            'Confirmed',
            '2026-11-30'
        );

        $this->createPayment($outsideReservation, 'Recorded', 'Full Payment', 25, '2026-12-20');
        $this->createPayment($insideReservation, 'Recorded', 'Partial Payment', 10, '2026-12-31');
        $this->createPayment($endReservation, 'Paid', 'Full Payment', 15, '2027-01-01');

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertViewHas('metrics', fn (array $metrics): bool =>
                $metrics['reservations']['total'] === 2
                && $metrics['collected'] === 35.0
            )
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 2
            );

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'period' => 'custom',
                'date_from' => '2026-12-31',
                'date_to' => '2026-12-01',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('date_to');

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'period' => 'daily',
                'date' => '2026-02-31',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('date');
    }

    public function test_collections_include_paid_and_recorded_partial_payments_once_per_reservation(): void
    {
        $vendorId = $this->createVendor('Multi', 'Stall');
        $reservationId = $this->createReservation(
            $vendorId,
            'Confirmed',
            '2026-12-10'
        );
        $this->attachReservation($reservationId, $this->createStall('Multi-01'));
        $this->attachReservation($reservationId, $this->createStall('Multi-02'));
        $this->createPayment($reservationId, 'Recorded', 'Partial Payment', 125, '2026-12-15');
        $this->createPayment($reservationId, 'Paid', 'Partial Payment', 75, '2026-12-16');
        $this->createPayment($reservationId, 'Pending', 'Full Payment', 900, '2026-12-16');

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertViewHas('metrics', fn (array $metrics): bool =>
                $metrics['collected'] === 200.0
                && $metrics['payment_count'] === 2
                && $metrics['partial_payment_count'] === 2
            )
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 1
                && $reservations->count() === 1
            )
            ->assertSeeText('₱200.00')
            ->assertSeeText('Multi-01')
            ->assertSeeText('Multi-02');
    }

    public function test_report_filters_search_sort_and_paginate_reservations(): void
    {
        $vendorId = $this->createVendor('Findable', 'Vendor');
        $firstId = $this->createReservation($vendorId, 'Confirmed', '2026-12-10');
        $this->createReservation($vendorId, 'Pending', '2026-12-10');

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
                'search' => 'Findable',
                'status' => 'Confirmed',
                'sort' => 'reservation_id',
                'direction' => 'desc',
            ]))
            ->assertOk()
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 1
                && (int) $reservations->first()->reservation_id === $firstId
            );

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
                'search' => 'RES-'.(1000 + $firstId),
            ]))
            ->assertOk()
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 1
                && (int) $reservations->first()->reservation_id === $firstId
            );

        for ($number = 1; $number <= 26; $number++) {
            $this->createReservation(
                $vendorId,
                'Confirmed',
                '2026-12-12',
                'Vendor '.$number
            );
        }

        $this->adminSession()
            ->get(route('admin.reports.index', [
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
                'search' => 'Vendor',
                'reservation_page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('reservations', fn ($reservations): bool =>
                $reservations->total() === 28
                && $reservations->currentPage() === 2
                && $reservations->count() === 3
            );
    }

    public function test_reports_are_restricted_to_authenticated_market_administrators(): void
    {
        $this->get(route('admin.reports.index'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_period_presets_use_the_configured_timezone_and_expected_boundaries(): void
    {
        $service = app(AdminReportQueryService::class);

        $daily = $service->dateRange('daily', '2026-12-16', null, null);
        $weekly = $service->dateRange('weekly', '2026-12-16', null, null);
        $monthly = $service->dateRange('monthly', '2026-12-16', null, null);
        $quarterly = $service->dateRange('quarterly', '2026-12-16', null, null);
        $yearly = $service->dateRange('yearly', '2026-12-16', null, null);

        $this->assertSame('2026-12-16', $daily['from']->toDateString());
        $this->assertSame('2026-12-16', $daily['to']->toDateString());
        $this->assertSame('2026-12-14', $weekly['from']->toDateString());
        $this->assertSame('2026-12-20', $weekly['to']->toDateString());
        $this->assertSame('2026-12-01', $monthly['from']->toDateString());
        $this->assertSame('2026-12-31', $monthly['to']->toDateString());
        $this->assertSame('2026-10-01', $quarterly['from']->toDateString());
        $this->assertSame('2026-12-31', $quarterly['to']->toDateString());
        $this->assertSame('2026-01-01', $yearly['from']->toDateString());
        $this->assertSame('2026-12-31', $yearly['to']->toDateString());
        $this->assertSame('Asia/Manila', $weekly['from']->timezoneName);
    }

    private function adminSession(): static
    {
        return $this->withSession(['admin_id' => 1]);
    }

    private function createVendor(
        string $firstName,
        string $lastName,
        string $status = 'Active'
    ): int {
        return (int) DB::table('vendor')->insertGetId([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'business_name' => $firstName.' '.$lastName.' Business',
            'email' => mb_strtolower($firstName.'.'.$lastName).'@example.test',
            'status' => $status,
        ]);
    }

    private function createReservation(
        int $vendorId,
        string $status,
        string $reservationDate,
        ?string $searchName = null
    ): int {
        if ($searchName !== null) {
            $vendorId = $this->createVendor($searchName, 'Snapshot');
        }

        return (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'reservation_status' => $status,
            'reservation_date' => $reservationDate,
            'start_date' => $reservationDate,
            'end_date' => '2027-12-31',
            'total_amount' => 1000,
        ]);
    }

    private function createStall(
        string $stallNumber,
        string $status = 'Available',
        bool $archived = false
    ): int {
        return (int) DB::table('stall')->insertGetId([
            'stall_number' => $stallNumber,
            'stall_status' => $status,
            'is_archived' => $archived,
        ]);
    }

    private function attachReservation(int $reservationId, int $stallId): void
    {
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
        ]);
    }

    private function createPayment(
        int $reservationId,
        string $status,
        string $type,
        float $amount,
        string $date
    ): void {
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'payment_status' => $status,
            'payment_type' => $type,
            'payment_date' => $date,
            'amount' => $amount,
        ]);
    }

    private function createInstallment(
        int $reservationId,
        float $amountDue,
        float $amountPaid
    ): void {
        $scheduleId = (int) DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
        ]);

        DB::table('installment_schedule_items')->insert([
            'schedule_id' => $scheduleId,
            'amount_due' => $amountDue,
            'amount_paid' => $amountPaid,
        ]);
    }
}
