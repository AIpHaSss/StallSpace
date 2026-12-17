<?php

namespace Tests\Feature;

use App\Models\MarketStaff;
use App\Models\RentalSummaryReviewCycle;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\Vendor;
use App\Services\RentalContractRequirementService;
use App\Services\RentalInstallmentScheduleService;
use App\Services\ReservationAvailability;
use App\Services\RentalSummaryReviewService;
use App\Support\PortalNotificationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminReservationRequestReviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['vendor_documents.required' => ['Business Permit']]);
        Storage::fake('local');

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50);
            $table->string('password_hash', 255);
            $table->boolean('is_active')->default(true);
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('email', 100)->nullable()->unique();
            $table->string('contact_number', 11)->nullable();
            $table->string('username', 50)->nullable();
            $table->string('password_hash', 255)->nullable();
            $table->string('status', 20)->default('Active');
            $table->boolean('must_change_password')->default(false);
            $table->boolean('activation_required')->default(false);
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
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

        Schema::create('market_staff_blocks', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('staff_id');
            $table->unsignedTinyInteger('block_number')->unique();
            $table->timestamps();
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('first_name', 50);
            $table->string('middle_name', 50)->nullable();
            $table->string('last_name', 50);
            $table->string('business_name', 150)->nullable();
            $table->string('business_type', 100)->nullable();
            $table->string('contact_number', 20)->nullable();
            $table->string('email', 100)->nullable();
            $table->text('address')->nullable();
            $table->string('status', 20)->default('Pending');
            $table->string('access_code', 255)->unique();
            $table->timestamps();
        });

        Schema::create('vendor_document', function (Blueprint $table): void {
            $table->increments('document_id');
            $table->integer('vendor_id');
            $table->string('document_type', 100);
            $table->integer('quantity_required')->default(1);
            $table->integer('quantity_submitted')->default(0);
            $table->text('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('verification_status', 30)->default('Pending');
            $table->text('verification_remarks')->nullable();
            $table->timestamp('verified_at')->nullable();
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->integer('staff_id');
            $table->string('stall_number', 20);
            $table->string('map_id', 100)->nullable();
            $table->string('stall_type', 50)->nullable();
            $table->string('stall_location', 100)->nullable();
            $table->decimal('rental_price', 10, 2)->default(0);
            $table->string('stall_status', 30)->nullable();
            $table->boolean('is_archived')->default(false);
            $table->timestamps();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id');
            $table->integer('admin_id')->nullable();
            $table->date('reservation_date')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->default(1);
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->string('reservation_status', 30)->default('Pending');
            $table->string('contract_finalization_status', 60)->nullable();
            $table->timestamp('requirements_submitted_at')->nullable();
            $table->string('contract_finalized_by_type', 30)->nullable();
            $table->unsignedInteger('contract_finalized_by_id')->nullable();
            $table->string('contract_finalized_by_name', 150)->nullable();
            $table->timestamp('contract_finalized_at')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();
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
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);
            $table->primary(['reservation_id', 'stall_id']);
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->integer('staff_id')->nullable();
            $table->integer('admin_id')->nullable();
            $table->integer('processed_by_staff_id')->nullable();
            $table->date('payment_date')->nullable();
            $table->string('payment_type')->nullable();
            $table->decimal('amount', 10, 2);
            $table->string('payment_status', 30)->nullable();
            $table->string('official_receipt_no')->nullable();
        });

        Schema::create('installment_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->integer('reservation_id');
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->unsignedInteger('number_of_months')->default(1);
            $table->decimal('monthly_amount', 10, 2)->default(0);
            $table->date('first_due_date')->nullable();
            $table->string('schedule_status', 30)->default('Active');
            $table->timestamps();
        });

        Schema::create('installment_schedule_items', function (Blueprint $table): void {
            $table->increments('installment_id');
            $table->integer('schedule_id');
            $table->unsignedInteger('installment_number');
            $table->date('due_date')->nullable();
            $table->decimal('amount_due', 10, 2)->default(0);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('installment_status', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('additional_rental_charges', function (Blueprint $table): void {
            $table->increments('additional_charge_id');
            $table->integer('reservation_id');
            $table->integer('stall_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('rental_amount', 10, 2);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('payment_status', 30)->nullable();
            $table->timestamps();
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

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->integer('staff_id')->nullable();
            $table->string('request_source', 20)->default('staff');
            $table->integer('vendor_id');
            $table->date('reservation_date');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->text('requested_remarks')->nullable();
            $table->string('request_status', 20)->default('Pending');
            $table->integer('reviewer_admin_id')->nullable();
            $table->text('review_remarks')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->integer('reservation_id')->nullable();
            $table->timestamps();
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);
        });

        Schema::create('rental_contract_requirements', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->integer('reservation_id');
            $table->integer('vendor_document_id')->nullable();
            $table->string('requirement_type', 100);
            $table->string('status', 30)->default('Pending');
            $table->text('remarks')->nullable();
            $table->string('verified_by_type', 30)->nullable();
            $table->unsignedInteger('verified_by_id')->nullable();
            $table->string('verified_by_name', 150)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(
                ['reservation_id', 'requirement_type'],
                'rcr_reservation_id_requirement_type_unique'
            );
        });

        $additionalChargePaymentsMigration = require database_path(
            'migrations/2026_12_11_120000_create_additional_rental_charge_payments_table.php'
        );
        $additionalChargePaymentsMigration->up();

        $migration = require database_path('migrations/2026_12_08_160700_create_notifications_table.php');
        $migration->up();

        $rentalSummaryReviewMigration = require database_path(
            'migrations/2026_12_12_153000_create_rental_summary_review_tables.php'
        );
        $rentalSummaryReviewMigration->up();

        $delinquencyMigration = require database_path(
            'migrations/2026_12_11_110000_create_delinquency_cases_table.php'
        );
        $delinquencyMigration->up();

        $operationalStaffMigration = require database_path(
            'migrations/2026_12_16_000001_add_operational_staff_to_delinquency_cases.php'
        );
        $operationalStaffMigration->up();

        $vendorApprovalMigration = require database_path(
            'migrations/2026_12_08_142000_create_vendor_approval_requests_table.php'
        );
        $vendorApprovalMigration->up();

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Admin',
            'last_name' => 'Reviewer',
            'username' => 'reviewer',
            'password_hash' => 'PRIVATE_ADMIN_HASH',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'delinquency_cases',
            'vendor_approval_requests',
            'notifications',
            'rental_summary_endorsement_stalls',
            'rental_summary_staff_endorsements',
            'rental_summary_review_cycles',
            'audit_logs',
            'market_staff_blocks',
            'additional_rental_charge_payments',
            'additional_rental_charges',
            'installment_schedule_items',
            'installment_schedule',
            'payment',
            'reservation_request_stall',
            'reservation_requests',
            'rental_contract_requirements',
            'reservation_stall',
            'reservation',
            'stall',
            'vendor_document',
            'vendor',
            'market_staff_activation_tokens',
            'market_staff',
            'administrator',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_administrator_can_view_the_queue_with_pending_requests_first(): void
    {
        $staffId = $this->createStaff('Amara', 'North');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-12');
        $approvedId = $this->createRequest($staffId, $vendorId, $stallId, 'Approved', '2026-12-08 14:00:00');
        $pendingId = $this->createRequest($staffId, $vendorId, $stallId, 'Pending', '2026-12-01 10:00:00');
        $otherStaffId = $this->createStaff('Jon', 'West');
        $otherStaffRequestId = $this->createRequest($otherStaffId, $vendorId, $stallId, 'Rejected');

        $response = $this->asAdmin()
            ->get(route('admin.reservation-requests.index'))
            ->assertOk()
            ->assertSeeText("#{$pendingId}")
            ->assertSeeText("#{$approvedId}")
            ->assertSeeText("#{$otherStaffRequestId}")
            ->assertSeeText('Amara North')
            ->assertSeeText('Jon West')
            ->assertSeeText('A-12')
            ->assertSee('Pending')
            ->assertSee('Approved');

        $this->assertLessThan(
            strpos($response->getContent(), 'class="strong">#'.$approvedId.'</td>'),
            strpos($response->getContent(), 'class="strong">#'.$pendingId.'</td>')
        );
    }

    public function test_administrator_can_view_request_details_without_sensitive_fields(): void
    {
        $staffId = $this->createStaff('Amara', 'North');
        $vendorId = $this->createVendor($staffId, 'Mina', 'Seller');
        $stallId = $this->createStall($staffId, 'A-24');
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'admin_id' => 1,
            'reservation_date' => '2026-12-01',
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-01',
            'total_amount' => 6000,
            'reservation_status' => 'Confirmed',
        ]);
        $requestId = $this->createRequest(
            $staffId,
            $vendorId,
            $stallId,
            'Approved',
            '2026-12-02 09:30:00',
            [
                'reviewer_admin_id' => 1,
                'review_remarks' => 'Approved after review.',
                'reviewed_at' => '2026-12-03 10:00:00',
                'reservation_id' => $reservationId,
                'requested_remarks' => 'Please reserve this stall.',
            ]
        );

        $this->asAdmin()
            ->get(route('admin.reservation-requests.show', $requestId))
            ->assertOk()
            ->assertSeeText('Mina Seller')
            ->assertSeeText('Amara North')
            ->assertSeeText('A-24')
            ->assertSeeText('Rental installments are monthly.')
            ->assertSeeText('first installment is due one month after the rental start date')
            ->assertSeeText('exact due dates are generated when the Administrator finalizes the contract')
            ->assertSeeText('₱18,000.00')
            ->assertSeeText('₱18,000.00')
            ->assertSeeText('Please reserve this stall.')
            ->assertSeeText('Approved after review.')
            ->assertSeeText('Admin Reviewer')
            ->assertSeeText('RES-1001')
            ->assertDontSee('PRIVATE_ADMIN_HASH')
            ->assertDontSee('PRIVATE_STAFF_HASH')
            ->assertDontSee('PRIVATE_VENDOR_CODE');

        $this->assertSame(
            'Approved',
            DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status')
        );

        $pendingStallId = $this->createStall($staffId, 'A-25');
        $pendingRequestId = $this->createRequest($staffId, $vendorId, $pendingStallId);
        $this->asAdmin()
            ->get(route('admin.reservation-requests.show', $pendingRequestId))
            ->assertOk()
            ->assertSeeText('Approve and confirm reservation')
            ->assertSeeText('Reject request')
            ->assertSee('confirm(');

        $rejectedRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $stallId,
            'Rejected',
            '2026-12-04 09:30:00',
            [
                'reviewer_admin_id' => 1,
                'review_remarks' => 'The requested dates are unavailable.',
                'reviewed_at' => '2026-12-04 10:00:00',
            ]
        );

        $this->asAdmin()
            ->get(route('admin.reservation-requests.show', $rejectedRequestId))
            ->assertOk()
            ->assertSeeText('Rejected')
            ->assertSeeText('The requested dates are unavailable.')
            ->assertDontSeeText('Approve and confirm')
            ->assertDontSeeText('Reject request');
    }

    public function test_search_matches_request_id_vendor_stall_and_staff_names(): void
    {
        $staffId = $this->createStaff('Lina', 'Santos');
        $vendorId = $this->createVendor($staffId, 'Mina', 'Merchant');
        $stallId = $this->createStall($staffId, 'B-71');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId);

        foreach ([(string) $requestId, 'Mina Merchant', 'B-71', 'Lina Santos'] as $term) {
            $this->asAdmin()
                ->get(route('admin.reservation-requests.index', ['q' => $term]))
                ->assertOk()
                ->assertSeeText("#{$requestId}");
        }

        $this->asAdmin()
            ->get(route('admin.reservation-requests.index', ['q' => 'Does Not Exist']))
            ->assertOk()
            ->assertDontSeeText("#{$requestId}");
    }

    public function test_status_filter_and_pagination_preserve_search_and_status(): void
    {
        $staffId = $this->createStaff('Mara', 'Lopez');
        $vendorId = $this->createVendor($staffId, 'Common', 'Vendor');
        $stallId = $this->createStall($staffId, 'C-10');
        $pendingId = $this->createRequest($staffId, $vendorId, $stallId, 'Pending');
        $approvedId = $this->createRequest($staffId, $vendorId, $stallId, 'Approved');

        $this->asAdmin()
            ->get(route('admin.reservation-requests.index', ['status' => 'Approved']))
            ->assertOk()
            ->assertSee('class="strong">#'.$approvedId.'</td>', false)
            ->assertDontSee('class="strong">#'.$pendingId.'</td>', false);

        for ($index = 0; $index < 12; $index++) {
            $this->createRequest($staffId, $vendorId, $stallId, 'Pending');
        }

        $this->asAdmin()
            ->get(route('admin.reservation-requests.index', [
                'q' => 'Common Vendor',
                'status' => 'Pending',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertSee('q=Common')
            ->assertSee('status=Pending')
            ->assertSee('page=1');
    }

    public function test_unauthenticated_users_and_market_staff_cannot_access_review_pages(): void
    {
        $staffId = $this->createStaff('Staff', 'Member');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'D-02');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId);

        foreach ([
            route('admin.reservation-requests.index'),
            route('admin.reservation-requests.show', $requestId),
        ] as $url) {
            $this->get($url)->assertRedirect(route('admin.login'));
        }

        foreach ([
            route('admin.reservation-requests.approve', $requestId),
            route('admin.reservation-requests.reject', $requestId),
        ] as $url) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post($url, ['review_remarks' => 'Not authorized.'])
                ->assertRedirect(route('admin.login'));
        }

        $this->assertDatabaseCount('reservation', 0);
        $this->assertSame(
            'Pending',
            DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status')
        );
    }

    public function test_approval_preserves_saved_monthly_rates_and_links_multiple_stalls(): void
    {
        $staffId = $this->createStaff('Amara', 'North');
        $otherStaffId = $this->createStaff('Other', 'Staff');
        $vendorId = $this->createVendor($staffId);
        $firstStallId = $this->createStall($staffId, 'A-31', 1500);
        $secondStallId = $this->createStall($staffId, 'A-32', 2000);
        $requestId = $this->createRequest($staffId, $vendorId, $firstStallId, 'Pending', null, [
            'reservation_date' => '2026-12-01',
            'start_date' => '2027-01-15',
            'end_date' => '2028-01-15',
            'requested_remarks' => 'Original staff remarks.',
            'stall_ids' => [$firstStallId, $secondStallId],
        ]);
        DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->where('stall_id', $firstStallId)
            ->update([
                'rental_months' => 12,
                'monthly_rental_rate' => 1500,
                'rental_amount' => 18000,
            ]);
        DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->where('stall_id', $secondStallId)
            ->update([
                'rental_months' => 12,
                'monthly_rental_rate' => 2000,
                'rental_amount' => 24000,
            ]);
        DB::table('stall')
            ->whereIn('stall_id', [$firstStallId, $secondStallId])
            ->update(['rental_price' => 9999]);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId), [
                'review_remarks' => 'Verified and approved.',
                'request_status' => 'Rejected',
                'reviewer_admin_id' => 999,
                'reviewed_at' => '2000-01-01 00:00:00',
                'reservation_id' => 999,
            ])
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $reservation = DB::table('reservation')->first();
        $this->assertNotNull($reservation);
        $this->assertSame(1, DB::table('reservation')->count());
        $this->assertSame($vendorId, (int) $reservation->vendor_id);
        $this->assertSame($staffId, (int) $reservation->staff_id);
        $this->assertSame(1, (int) $reservation->admin_id);
        $this->assertSame('Confirmed', $reservation->reservation_status);
        $this->assertSame(
            Reservation::CONTRACT_AWAITING_FINALIZATION,
            $reservation->contract_finalization_status
        );
        $this->assertSame('Original staff remarks.', $reservation->remarks);
        $this->assertSame('2027-01-15', substr($reservation->start_date, 0, 10));
        $this->assertSame('2028-01-15', substr($reservation->end_date, 0, 10));
        $this->assertSame(12, (int) $reservation->rental_months);
        $this->assertSame(42000.0, (float) $reservation->total_amount);

        $reservationStalls = DB::table('reservation_stall')
            ->where('reservation_id', $reservation->reservation_id)
            ->orderBy('stall_id')
            ->get();
        $this->assertCount(2, $reservationStalls);
        $this->assertSame([$firstStallId, $secondStallId], $reservationStalls->pluck('stall_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([18000.0, 24000.0], $reservationStalls->pluck('rental_amount')->map(fn ($amount): float => (float) $amount)->all());
        $this->assertSame([1500.0, 2000.0], $reservationStalls->pluck('monthly_rental_rate')->map(fn ($rate): float => (float) $rate)->all());
        $this->assertSame([12, 12], $reservationStalls->pluck('rental_months')->map(fn ($months): int => (int) $months)->all());
        $this->assertSame(
            ['2027-01-15', '2027-01-15'],
            $reservationStalls->pluck('start_date')
                ->map(fn ($date): string => substr($date, 0, 10))
                ->all()
        );
        $this->assertSame(
            ['2028-01-15', '2028-01-15'],
            $reservationStalls->pluck('end_date')
                ->map(fn ($date): string => substr($date, 0, 10))
                ->all()
        );
        $this->assertSame(0, DB::table('payment')->count());
        $requirements = DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservation->reservation_id)
            ->orderBy('requirement_type')
            ->get();
        $this->assertSame(
            ['Business Permit', 'Signed Rental Contract'],
            $requirements->pluck('requirement_type')->all()
        );
        $this->assertSame('Pending', $requirements->firstWhere('requirement_type', 'Business Permit')->status);

        $requestRecord = DB::table('reservation_requests')->where('request_id', $requestId)->first();
        $this->assertSame('Approved', $requestRecord->request_status);
        $this->assertSame((int) $reservation->reservation_id, (int) $requestRecord->reservation_id);
        $this->assertSame(1, (int) $requestRecord->reviewer_admin_id);
        $this->assertSame('Verified and approved.', $requestRecord->review_remarks);
        $this->assertNotNull($requestRecord->reviewed_at);

        $audit = DB::table('audit_logs')->where('action', 'reservation_request_approved')->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin', $audit->actor_type);
        $this->assertSame((string) $requestId, $audit->affected_record_id);
        $this->assertStringContainsString((string) $reservation->reservation_id, $audit->description);

        $notification = MarketStaff::query()->findOrFail($staffId)->notifications()->sole();
        $payload = $notification->data;
        $this->assertSame('reservation_request.approved', $payload['event_type']);
        $this->assertSame($requestId, $payload['related_record_id']);
        $this->assertStringContainsString("vendor #{$vendorId}", $payload['message']);
        $this->assertStringContainsString(
            "reservation #{$reservation->reservation_id}",
            $payload['message']
        );
        $this->assertSame(
            "Request #{$requestId} | Reservation #{$reservation->reservation_id}",
            $payload['display']['reference']
        );
        $this->assertSame([
            'route' => 'market-staff.reservations.show',
            'parameters' => ['requestId' => $requestId],
        ], $payload['destination']);
        $this->assertSame(0, MarketStaff::query()->findOrFail($otherStaffId)->notifications()->count());
        $vendorNotification = Vendor::query()->findOrFail($vendorId)->notifications()->sole();
        $this->assertStringContainsString(
            'visit the Market Admin office',
            $vendorNotification->data['message']
        );
        $this->assertStringContainsString(
            'Approval does not mean contract finalization is complete',
            $vendorNotification->data['message']
        );
        $this->assertSame([
            'route' => 'vendor.payments.index',
            'parameters' => [],
        ], $vendorNotification->data['destination']);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertSessionHasErrors('request');
        $this->assertSame(1, DB::table('reservation')->count());
        $this->assertSame(1, MarketStaff::query()->findOrFail($staffId)->notifications()->count());

        $this->asAdmin()
            ->get(route('admin.reservation-requests.show', $requestId))
            ->assertOk()
            ->assertSeeText('RES-1001')
            ->assertSeeText('GF-BLOCK-01-STALL-01')
            ->assertSeeText('₱1,500.00/month')
            ->assertSeeText('₱2,000.00/month')
            ->assertDontSeeText('Approve and confirm reservation')
            ->assertDontSeeText('Reject request')
            ->assertSee(route('admin.reservations.show', $reservation->reservation_id), false)
            ->assertSeeText('Open contract finalization details');

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservation->reservation_id))
            ->assertOk()
            ->assertSee('Contract finalization and physical requirements')
            ->assertSee('Awaiting Office Finalization')
            ->assertSee('Business Permit')
            ->assertSee('Signed Rental Contract')
            ->assertSee('₱1,500.00/month')
            ->assertSee('₱2,000.00/month');
    }

    public function test_admin_approval_rejects_contracts_shorter_than_twelve_calendar_months(): void
    {
        $staffId = $this->createStaff('Amara', 'North');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-33');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId, overrides: [
            'start_date' => '2027-01-15',
            'end_date' => '2028-01-14',
        ]);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertSessionHasErrors('request');

        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(
            'Pending',
            DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status')
        );
    }

    public function test_additional_stall_rental_requires_twelve_calendar_months(): void
    {
        $staffId = $this->createStaff('Amara', 'North');
        $vendorId = $this->createVendor($staffId);
        $existingStallId = $this->createStall($staffId, 'A-34');
        $newStallId = $this->createStall($staffId, 'A-35');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $existingStallId,
            'Confirmed',
            '2027-01-01',
            '2028-01-01'
        );

        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $newStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-14',
            ])
            ->assertSessionHasErrors('end_date');

        $this->assertSame(0, DB::table('additional_rental_charges')->count());

        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $newStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertRedirect(route('admin.ongoing-rentals.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('additional_rental_charges', [
            'reservation_id' => $reservationId,
            'stall_id' => $newStallId,
            'rental_months' => 12,
            'rental_amount' => 18000,
        ]);
        $charge = DB::table('additional_rental_charges')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $newStallId)
            ->first();
        $this->assertSame('2027-01-15', substr($charge->start_date, 0, 10));
        $this->assertSame('2028-01-15', substr($charge->end_date, 0, 10));
        $this->assertSame(0, DB::table('payment')->count());
    }

    public function test_additional_stall_uses_its_eligible_current_owner_in_a_multi_staff_reservation(): void
    {
        $coordinatorId = $this->createStaff('Ari', 'Coordinator');
        $stallOwnerId = $this->createStaff('Bea', 'Owner');
        $vendorId = $this->createVendor($coordinatorId);
        $existingStallId = $this->createStall($coordinatorId, 'MULTI-01');
        $additionalStallId = $this->createStall($stallOwnerId, 'MULTI-02');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $coordinatorId,
            $existingStallId,
            'Confirmed',
            '2027-01-01',
            '2028-01-01'
        );

        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $additionalStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
                'responsible_staff_id' => $coordinatorId,
            ])
            ->assertRedirect(route('admin.ongoing-rentals.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $reservationId,
            'staff_id' => $coordinatorId,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $additionalStallId,
            'responsible_staff_id' => $stallOwnerId,
            'staff_verification_status' => 'Pending',
        ]);
        $this->assertDatabaseHas('additional_rental_charges', [
            'reservation_id' => $reservationId,
            'stall_id' => $additionalStallId,
            'amount_paid' => 0,
            'payment_status' => 'Unpaid',
        ]);
        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame(0, DB::table('installment_schedule')->count());
        $this->assertSame(0, DB::table('additional_rental_charge_payments')->count());

        $summaryState = app(RentalSummaryReviewService::class)
            ->state(Reservation::query()->findOrFail($reservationId));
        $stallOwnerProgress = collect($summaryState['staff_progress'])
            ->firstWhere('staff_id', $stallOwnerId);
        $this->assertNotNull($stallOwnerProgress);
        $this->assertSame([$additionalStallId], $stallOwnerProgress['stall_ids']);
        $this->assertSame('Outstanding', $stallOwnerProgress['status']);

        $this->asAdmin()
            ->get(route('admin.reservations.rental-summary', $reservationId))
            ->assertOk()
            ->assertSeeText('MULTI-02')
            ->assertSeeText('Bea Owner')
            ->assertSeeText('Additional-Stall Charges');
    }

    public function test_additional_stall_rejects_an_activation_pending_current_owner(): void
    {
        $coordinatorId = $this->createStaff('Ari', 'Coordinator');
        $stallOwnerId = $this->createStaff('Bea', 'Owner');
        $vendorId = $this->createVendor($coordinatorId);
        $existingStallId = $this->createStall($coordinatorId, 'PENDING-01');
        $additionalStallId = $this->createStall($stallOwnerId, 'PENDING-02');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $coordinatorId,
            $existingStallId,
            'Confirmed',
            '2027-01-01',
            '2028-01-01'
        );
        DB::table('market_staff')
            ->where('staff_id', $stallOwnerId)
            ->update(['activation_required' => true]);

        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $additionalStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');

        $this->assertDatabaseMissing('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $additionalStallId,
        ]);
        $this->assertSame(0, DB::table('additional_rental_charges')->count());
    }

    public function test_additional_stall_preserves_vendor_and_reservation_status_guards(): void
    {
        $staffId = $this->createStaff('Ari', 'Coordinator');
        $vendorId = $this->createVendor($staffId);
        $existingStallId = $this->createStall($staffId, 'GUARD-01');
        $additionalStallId = $this->createStall($staffId, 'GUARD-02');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $existingStallId,
            'Pending',
            '2027-01-01',
            '2028-01-01'
        );

        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $additionalStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');

        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update(['reservation_status' => 'Confirmed']);
        DB::table('vendor')->where('vendor_id', $vendorId)->update(['status' => 'Inactive']);

        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $additionalStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');

        $this->assertSame(0, DB::table('additional_rental_charges')->count());
        $this->assertDatabaseMissing('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $additionalStallId,
        ]);
    }

    public function test_additional_stall_preserves_availability_duplicate_and_stall_limit_guards(): void
    {
        $staffId = $this->createStaff('Ari', 'Coordinator');
        $vendorId = $this->createVendor($staffId);
        $conflictVendorId = $this->createVendor($staffId, 'Conflict', 'Vendor');
        $existingStallId = $this->createStall($staffId, 'LIMIT-01');
        $additionalStallId = $this->createStall($staffId, 'LIMIT-02');
        $conflictedStallId = $this->createStall($staffId, 'LIMIT-03');
        $thirdStallId = $this->createStall($staffId, 'LIMIT-04');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $existingStallId,
            'Confirmed',
            '2027-01-01',
            '2028-01-01'
        );

        DB::table('stall')
            ->where('stall_id', $additionalStallId)
            ->update(['stall_status' => 'Under Maintenance']);
        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $additionalStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');

        DB::table('stall')
            ->where('stall_id', $additionalStallId)
            ->update(['stall_status' => 'Available', 'rental_price' => 0]);
        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $additionalStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');

        DB::table('stall')
            ->where('stall_id', $additionalStallId)
            ->update(['rental_price' => 1500]);
        $this->createRequest($staffId, $conflictVendorId, $conflictedStallId, overrides: [
            'start_date' => '2027-01-15',
            'end_date' => '2028-01-15',
        ]);
        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $conflictedStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');

        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $additionalStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHas('success');
        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $additionalStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');
        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $thirdStallId,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');

        $this->assertSame(1, DB::table('additional_rental_charges')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame(2, DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->count());
    }

    public function test_confirmation_uses_current_stall_responsibility_not_the_historical_coordinator(): void
    {
        $coordinatorId = $this->createStaff('Ari', 'Coordinator');
        $stallOwnerId = $this->createStaff('Bea', 'Owner');
        $vendorId = $this->createVendor($coordinatorId);
        $stallId = $this->createStall($stallOwnerId, 'CONFIRM-01');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $coordinatorId,
            $stallId,
            'Pending',
            '2027-01-01',
            '2028-01-01'
        );
        DB::table('market_staff')
            ->where('staff_id', $coordinatorId)
            ->update([
                'status' => 'Inactive',
                'activation_required' => true,
            ]);

        $this->asAdmin()
            ->patch(route('admin.reservations.status', $reservationId), [
                'reservation_status' => 'Confirmed',
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $reservationId,
            'staff_id' => $coordinatorId,
            'reservation_status' => 'Confirmed',
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $stallOwnerId,
        ]);
    }

    public function test_finalized_reservation_keeps_historical_assignee_distinct_from_current_stall_owner(): void
    {
        [$reservationId, $originalOwnerId, $newOwnerId, , $stallB] =
            $this->createCrossStaffReservation();
        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update([
                'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
            ]);

        DB::table('stall')
            ->where('stall_id', $stallB)
            ->update(['staff_id' => $originalOwnerId]);

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk()
            ->assertSeeText('Historical responsible Market Staff (at finalization)')
            ->assertSeeText('Bea Second')
            ->assertSeeText('Current Stall owner: Ari First');
        $this->asAdmin()
            ->get(route('admin.ongoing-rentals.index'))
            ->assertOk()
            ->assertDontSeeText('+ Add Stall');

        $postFinalizationStall = $this->createStall($originalOwnerId, 'FINALIZED-03');
        $this->asAdmin()
            ->post(route('admin.reservations.additional-stalls.store', $reservationId), [
                'stall_id' => $postFinalizationStall,
                'start_date' => '2027-01-15',
                'end_date' => '2028-01-15',
            ])
            ->assertSessionHasErrors('additional_stall');

        $this->assertDatabaseMissing('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $postFinalizationStall,
        ]);
        $this->assertDatabaseMissing('additional_rental_charges', [
            'reservation_id' => $reservationId,
            'stall_id' => $postFinalizationStall,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallB,
            'responsible_staff_id' => $newOwnerId,
        ]);
        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame(0, DB::table('installment_schedule')->count());
        $this->assertSame(0, DB::table('additional_rental_charge_payments')->count());
    }

    public function test_null_end_date_has_no_calculable_contract_duration_or_installment_schedule(): void
    {
        $reservation = new Reservation([
            'reservation_id' => 999,
            'start_date' => '2027-01-01',
            'end_date' => null,
            'total_amount' => 1500,
        ]);

        $this->assertSame(0, $reservation->rental_months);

        $this->expectException(\InvalidArgumentException::class);
        app(RentalInstallmentScheduleService::class)
            ->ensureForReservation($reservation);
    }

    public function test_vendor_request_approval_notifies_vendor_and_assigned_staff_once(): void
    {
        $staffId = $this->createStaff('Lia', 'Market');
        $vendorId = $this->createVendor($staffId);
        $otherVendorId = $this->createVendor($staffId, 'Other', 'Vendor');
        $stallId = $this->createStall($staffId, 'V-01', 1750);
        $requestId = $this->createRequest(
            null,
            $vendorId,
            $stallId,
            'Pending',
            null,
            ['request_source' => 'vendor']
        );

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $reservation = DB::table('reservation')->sole();
        $requestRecord = DB::table('reservation_requests')
            ->where('request_id', $requestId)
            ->first();

        $this->assertSame('vendor', $requestRecord->request_source);
        $this->assertSame($staffId, (int) $requestRecord->staff_id);
        $this->assertSame('Approved', $requestRecord->request_status);
        $this->assertSame((int) $reservation->reservation_id, (int) $requestRecord->reservation_id);
        $this->assertSame($staffId, (int) $reservation->staff_id);
        $this->assertSame($vendorId, (int) $reservation->vendor_id);
        $this->assertSame('Confirmed', $reservation->reservation_status);
        $this->assertSame(
            Reservation::CONTRACT_AWAITING_FINALIZATION,
            $reservation->contract_finalization_status
        );
        $this->assertSame(0, DB::table('payment')->count());

        $vendorNotification = Vendor::query()
            ->findOrFail($vendorId)
            ->notifications()
            ->sole();
        $this->assertSame('reservation_request.approved', $vendorNotification->data['event_type']);
        $this->assertSame($requestId, $vendorNotification->data['related_record_id']);
        $this->assertStringContainsString('was approved', $vendorNotification->data['message']);
        $this->assertStringContainsString("reservation #{$reservation->reservation_id}", $vendorNotification->data['message']);
        $this->assertStringContainsString('visit the Market Admin office', $vendorNotification->data['message']);
        $this->assertSame([
            'route' => 'vendor.payments.index',
            'parameters' => [],
        ], $vendorNotification->data['destination']);

        $staffNotification = MarketStaff::query()
            ->findOrFail($staffId)
            ->notifications()
            ->sole();
        $this->assertSame('reservation_request.approved', $staffNotification->data['event_type']);
        $this->assertStringContainsString('assigned to your Market Staff account', $staffNotification->data['message']);
        $this->assertNull($staffNotification->data['destination']);
        $this->assertSame(0, Vendor::query()->findOrFail($otherVendorId)->notifications()->count());
    }

    public function test_transferred_pending_request_keeps_its_original_coordinator_and_can_be_approved(): void
    {
        $originalCoordinatorId = $this->createStaff('Lia', 'Original');
        $replacementStaffId = $this->createStaff('Mina', 'Replacement');
        $vendorId = $this->createVendor($originalCoordinatorId);
        $stallId = $this->createStall($originalCoordinatorId, 'TRANSFER-01', 1750);
        $requestId = $this->createRequest(
            null,
            $vendorId,
            $stallId,
            'Pending',
            null,
            ['request_source' => ReservationRequest::SOURCE_VENDOR]
        );

        $this->asAdmin()
            ->patch(route('admin.market-staff.transfer-responsibilities', $originalCoordinatorId), [
                'replacement_staff_id' => $replacementStaffId,
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation_requests', [
            'request_id' => $requestId,
            'staff_id' => $originalCoordinatorId,
            'request_status' => 'Pending',
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $replacementStaffId,
        ]);
        DB::table('market_staff')
            ->where('staff_id', $originalCoordinatorId)
            ->update(['activation_required' => true]);

        $this->asAdmin()
            ->get(route('admin.reservation-requests.show', $requestId))
            ->assertOk()
            ->assertSeeText('Original request coordinator')
            ->assertSeeText('Lia Original')
            ->assertSeeText('Mina Replacement')
            ->assertSeeText('Current responsible Market Staff');

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $reservation = DB::table('reservation')->sole();
        $this->assertSame($originalCoordinatorId, (int) $reservation->staff_id);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservation->reservation_id,
            'stall_id' => $stallId,
            'responsible_staff_id' => $replacementStaffId,
        ]);
        $this->assertSame('Inactive', DB::table('market_staff')
            ->where('staff_id', $originalCoordinatorId)
            ->value('status'));
        $this->assertTrue((bool) DB::table('market_staff')
            ->where('staff_id', $originalCoordinatorId)
            ->value('activation_required'));
        $staffNotifications = MarketStaff::query()
            ->findOrFail($replacementStaffId)
            ->notifications()
            ->get();
        $this->assertSame(
            1,
            $staffNotifications->filter(
                fn ($notification): bool => $notification->data['event_type']
                    === 'reservation_request.approved'
            )->count()
        );

        $this->asAdmin()
            ->get(route('admin.reservation-requests.show', $requestId))
            ->assertOk()
            ->assertSee('Vendor (self-submitted)', false)
            ->assertSee('Responsible Market Staff at decision', false)
            ->assertSee('Original remarks from Vendor', false)
            ->assertSee('Lia Original', false);
    }

    public function test_admin_approves_unassigned_vendor_request_across_staff_and_copies_responsibilities(): void
    {
        $firstStaffId = $this->createStaff('Ari', 'First');
        $secondStaffId = $this->createStaff('Bea', 'Second');
        $vendorId = $this->createVendor($firstStaffId);
        DB::table('vendor')->where('vendor_id', $vendorId)->update(['staff_id' => null]);
        $firstStallId = $this->createStall($firstStaffId, 'X-01', 1200);
        $secondStallId = $this->createStall($secondStaffId, 'Y-01', 1800);
        $requestId = $this->createRequest(
            null,
            $vendorId,
            $secondStallId,
            overrides: [
                'request_source' => ReservationRequest::SOURCE_VENDOR,
                'stall_ids' => [$secondStallId, $firstStallId],
            ]
        );

        $this->assertSame(
            $secondStaffId,
            (int) DB::table('reservation_requests')->where('request_id', $requestId)->value('staff_id')
        );

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $reservation = DB::table('reservation')->sole();
        $this->assertSame($secondStaffId, (int) $reservation->staff_id);
        $this->assertSame(1, DB::table('reservation')->count());
        $this->assertSame(0, DB::table('installment_schedule')->count());

        $reservationResponsibilities = DB::table('reservation_stall')
            ->where('reservation_id', $reservation->reservation_id)
            ->orderBy('stall_id')
            ->pluck('responsible_staff_id')
            ->map(fn ($staffId): int => (int) $staffId)
            ->all();
        $this->assertSame([$firstStaffId, $secondStaffId], $reservationResponsibilities);
        $this->assertSame(
            [$firstStaffId, $secondStaffId],
            DB::table('reservation_request_stall')
                ->where('request_id', $requestId)
                ->orderBy('stall_id')
                ->pluck('responsible_staff_id')
                ->map(fn ($staffId): int => (int) $staffId)
                ->all()
        );
        $this->assertSame(2, DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservation->reservation_id)
            ->count());
    }

    public function test_physical_requirement_resubmissions_reuse_records_and_accept_only_pending_or_completed(): void
    {
        [$reservationId] = $this->createCrossStaffReservation();
        $reservation = Reservation::query()->findOrFail($reservationId);
        $vendor = Vendor::query()->findOrFail($reservation->vendor_id);
        $initialRequirements = DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->orderBy('id')
            ->get();
        $requirementIds = $initialRequirements->pluck('id')->all();
        $initialDocumentIds = DB::table('vendor_document')
            ->orderBy('document_id')
            ->pluck('document_id')
            ->all();
        $businessPermit = $initialRequirements->firstWhere('requirement_type', 'Business Permit');
        $signedContract = $initialRequirements->firstWhere('requirement_type', 'Signed Rental Contract');

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');
        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');

        app(RentalContractRequirementService::class)
            ->initializeForReservation($reservation, $vendor);
        app(RentalContractRequirementService::class)
            ->initializeForReservation($reservation, $vendor);

        $this->assertSame(2, DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame($requirementIds, DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->orderBy('id')
            ->pluck('id')
            ->all());
        $this->assertSame($initialDocumentIds, DB::table('vendor_document')
            ->orderBy('document_id')
            ->pluck('document_id')
            ->all());
        $this->assertNull($signedContract->vendor_document_id);
        $this->assertSame(
            (int) $initialDocumentIds[0],
            (int) $businessPermit->vendor_document_id
        );

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.update', [
                $reservationId,
                $businessPermit->id,
            ]), [
                'status' => 'Incomplete',
                'remarks' => 'This status is no longer accepted.',
            ])
            ->assertSessionHasErrors('status');
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $businessPermit->id,
            'status' => 'Pending',
        ]);

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');
        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.update', [
                $reservationId,
                $businessPermit->id,
            ]), [
                'status' => 'Completed',
                'remarks' => 'Physical copy checked.',
            ])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $businessPermit->id,
            'reservation_id' => $reservationId,
            'status' => 'Completed',
            'remarks' => 'Physical copy checked.',
            'verified_by_type' => 'admin',
        ]);
        app(RentalContractRequirementService::class)
            ->initializeForReservation($reservation, $vendor);
        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');
        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $businessPermit->id,
            'status' => 'Completed',
            'remarks' => 'Physical copy checked.',
            'verified_by_type' => 'admin',
        ]);

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.update', [
                $reservationId,
                $businessPermit->id,
            ]), [
                'status' => 'Pending',
                'remarks' => 'Physical copy checked.',
            ])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'rental_requirement_marked_pending',
            'affected_record_id' => (string) $businessPermit->id,
        ]);
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $businessPermit->id,
            'status' => 'Pending',
            'remarks' => 'Physical copy checked.',
            'verified_by_type' => null,
            'verified_by_id' => null,
            'verified_by_name' => null,
            'verified_at' => null,
        ]);

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.update', [
                $reservationId,
                $businessPermit->id,
            ]), [
                'status' => 'Completed',
                'remarks' => 'Physical copy checked.',
            ])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'rental_requirement_verified',
            'affected_record_id' => (string) $businessPermit->id,
        ]);

        $this->assertSame(2, DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame($requirementIds, DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->orderBy('id')
            ->pluck('id')
            ->all());
        $this->assertSame($initialDocumentIds, DB::table('vendor_document')
            ->orderBy('document_id')
            ->pluck('document_id')
            ->all());
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $signedContract->id,
            'reservation_id' => $reservationId,
            'requirement_type' => 'Signed Rental Contract',
            'vendor_document_id' => null,
            'status' => 'Pending',
        ]);

        DB::table('rental_contract_requirements')
            ->where('id', $signedContract->id)
            ->update([
                'status' => 'Complete',
                'verified_by_type' => 'admin',
                'verified_by_id' => 1,
                'verified_by_name' => 'Admin Reviewer',
                'verified_at' => now(),
            ]);

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk()
            ->assertSee('Vendor digital submissions are shared across eligible reservations.', false)
            ->assertSee('Completed', false)
            ->assertSee('value="Pending"', false)
            ->assertSee('value="Completed"', false)
            ->assertDontSee('value="Incomplete"', false);
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $signedContract->id,
            'status' => 'Complete',
        ]);

        DB::table('rental_contract_requirements')
            ->where('id', $signedContract->id)
            ->update(['status' => 'Incomplete']);
        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk()
            ->assertDontSee('value="Incomplete"', false);
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $signedContract->id,
            'status' => 'Incomplete',
        ]);
    }

    public function test_only_admin_can_modify_shared_contract_requirements_or_finalize(): void
    {
        $staffId = $this->createStaff('Mara', 'Assigned');
        $otherStaffId = $this->createStaff('Noah', 'Other');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'F-12');
        $secondStallId = $this->createStall($staffId, 'F-13');
        $requestId = $this->createRequest(
            $staffId,
            $vendorId,
            $stallId,
            overrides: [
                'stall_ids' => [$stallId, $secondStallId],
                'start_date' => '2027-01-01',
                'end_date' => '2028-01-01',
            ]
        );
        DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->where('stall_id', $stallId)
            ->update([
                'rental_months' => 12,
                'monthly_rental_rate' => 1500,
                'rental_amount' => 18000,
            ]);
        DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->where('stall_id', $secondStallId)
            ->update([
                'rental_months' => 12,
                'monthly_rental_rate' => 2000,
                'rental_amount' => 24000,
            ]);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertRedirect(route('admin.reservation-requests.show', $requestId));

        $reservation = DB::table('reservation')->sole();
        $reservationId = (int) $reservation->reservation_id;
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => $staffId,
            'payment_date' => '2026-12-01',
            'payment_type' => 'Cash',
            'amount' => 2000,
            'payment_status' => 'Recorded',
            'official_receipt_no' => 'HISTORIC-RENTAL-001',
        ]);
        DB::table('stall')
            ->whereIn('stall_id', [$stallId, $secondStallId])
            ->update(['rental_price' => 9900]);
        $requirements = DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->get()
            ->keyBy('requirement_type');

        $this->withSession(['market_staff_id' => $otherStaffId])
            ->patch(route('market-staff.reservations.contract-requirements.submit', $reservationId))
            ->assertForbidden();

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.show', $requestId))
            ->assertOk()
            ->assertDontSeeText('Contract finalization and physical requirements')
            ->assertDontSeeText('Business Permit')
            ->assertDontSeeText('Signed Rental Contract');

        $this->withSession(['market_staff_id' => $staffId])
            ->patch(route('market-staff.reservations.contract-requirements.submit', $reservationId))
            ->assertForbidden();

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.reservations.contract-finalize', $reservationId))
            ->assertForbidden();

        $this->withSession(['market_staff_id' => $staffId])
            ->patch(route('market-staff.reservations.contract-requirements.update', [
                $reservationId,
                $requirements['Business Permit']->id,
            ]), [
                'status' => 'Completed',
                'remarks' => 'Bring an updated physical copy.',
            ])
            ->assertForbidden();

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.update', [
                $reservationId,
                $requirements['Business Permit']->id,
            ]), [
                'status' => 'Incomplete',
                'remarks' => 'Bring an updated physical copy.',
            ])
            ->assertSessionHasErrors('status');

        $this->assertSame(
            'Pending',
            DB::table('rental_contract_requirements')
                ->where('id', $requirements['Business Permit']->id)
                ->value('status')
        );
        $this->assertSame(
            Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            DB::table('reservation')->where('reservation_id', $reservationId)->value('contract_finalization_status')
        );

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');

        foreach (['Business Permit', 'Signed Rental Contract'] as $requirementType) {
            $this->asAdmin()
                ->patch(route('admin.reservations.contract-requirements.update', [
                    $reservationId,
                    $requirements[$requirementType]->id,
                ]), [
                    'status' => 'Completed',
                    'remarks' => '',
                ])
                ->assertSessionHas('success');
        }

        $this->markStallVerificationsVerified($reservationId);
        $this->endorseAndApproveCurrentRentalSummary($reservationId);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHas('success');

        $finalizedReservation = DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->first();
        $this->assertSame('Confirmed', $finalizedReservation->reservation_status);
        $this->assertSame(
            Reservation::CONTRACT_FINALIZED,
            $finalizedReservation->contract_finalization_status
        );
        $this->assertSame('admin', $finalizedReservation->contract_finalized_by_type);
        $this->assertSame(1, (int) $finalizedReservation->contract_finalized_by_id);
        $this->assertNotNull($finalizedReservation->contract_finalized_at);
        $schedule = DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->first();
        $this->assertSame(42000.0, (float) $schedule->total_amount);
        $this->assertSame(3500.0, (float) $schedule->monthly_amount);
        $this->assertSame(12, (int) $schedule->number_of_months);
        $installments = DB::table('installment_schedule_items')
            ->where('schedule_id', $schedule->schedule_id)
            ->orderBy('installment_number')
            ->get();
        $this->assertCount(12, $installments);
        $this->assertSame(
            [
                '2027-02-01',
                '2027-03-01',
                '2027-04-01',
                '2027-05-01',
                '2027-06-01',
                '2027-07-01',
                '2027-08-01',
                '2027-09-01',
                '2027-10-01',
                '2027-11-01',
                '2027-12-01',
                '2028-01-01',
            ],
            $installments->pluck('due_date')
                ->map(fn ($dueDate): string => substr($dueDate, 0, 10))
                ->all()
        );
        $this->assertSame(2000.0, (float) $installments[0]->amount_paid);
        $this->assertSame(1500.0, round(
            (float) $installments[0]->amount_due - (float) $installments[0]->amount_paid,
            2
        ));
        $this->assertSame('Partially Paid', $installments[0]->installment_status);

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.reservations.contract-finalize', $reservationId))
            ->assertForbidden();
        $this->assertSame(12, DB::table('installment_schedule_items')
            ->where('schedule_id', $schedule->schedule_id)
            ->count());

        $vendorNotifications = Vendor::query()->findOrFail($vendorId)->notifications();
        $this->assertSame(3, $vendorNotifications->count());
        $this->assertContains(
            'rental_contract.finalized',
            $vendorNotifications->get()->pluck('data.event_type')->all()
        );
    }

    public function test_admin_cannot_manually_create_reservations_but_can_manage_existing_ones(): void
    {
        $staffId = $this->createStaff('Mara', 'Assigned');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-60');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $stallId,
            'Pending',
            '2050-01-01',
            '2050-03-01'
        );

        $this->asAdmin()
            ->get('/admin/reservations/create')
            ->assertNotFound();

        $this->asAdmin()
            ->post('/admin/reservations', [
                'vendor_id' => $vendorId,
                'stall_ids' => [$stallId],
                'reservation_date' => '2050-01-01',
                'start_date' => '2050-01-01',
                'end_date' => '2050-03-01',
            ])
            ->assertStatus(405);

        $this->asAdmin()
            ->get(route('admin.reservations.index'))
            ->assertOk()
            ->assertDontSeeText('New reservation');

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk();

        $this->assertSame(1, DB::table('reservation')->count());
    }

    public function test_vendor_request_approval_can_complete_contract_finalization(): void
    {
        $staffId = $this->createStaff('Mara', 'Assigned');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-61');
        $requestId = $this->createRequest(
            $staffId,
            $vendorId,
            $stallId,
            overrides: ['request_source' => ReservationRequest::SOURCE_VENDOR]
        );

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $reservation = DB::table('reservation')->sole();
        $reservationId = (int) $reservation->reservation_id;
        $this->assertSame('Confirmed', $reservation->reservation_status);
        $this->assertSame(
            Reservation::CONTRACT_AWAITING_FINALIZATION,
            $reservation->contract_finalization_status
        );
        $this->assertSame(0, DB::table('installment_schedule')->count());

        $requirements = DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->get()
            ->keyBy('requirement_type');
        $this->assertSame(
            ['Business Permit', 'Signed Rental Contract'],
            $requirements->keys()->sort()->values()->all()
        );
        $this->assertSame(
            (int) DB::table('vendor_document')->where('vendor_id', $vendorId)->value('document_id'),
            (int) $requirements['Business Permit']->vendor_document_id
        );
        $this->assertNull($requirements['Signed Rental Contract']->vendor_document_id);

        $this->assertSame(
            'Confirmed',
            DB::table('reservation')->where('reservation_id', $reservationId)->value('reservation_status')
        );
        $this->assertSame(0, DB::table('installment_schedule')->count());

        $this->withSession(['market_staff_id' => $staffId])
            ->patch(route('market-staff.reservations.contract-requirements.submit', $reservationId))
            ->assertForbidden();

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');

        foreach (['Business Permit', 'Signed Rental Contract'] as $requirementType) {
            $this->asAdmin()
                ->patch(route('admin.reservations.contract-requirements.update', [
                    $reservationId,
                    $requirements[$requirementType]->id,
                ]), [
                    'status' => 'Completed',
                    'remarks' => '',
                ])
                ->assertSessionHas('success');
        }

        $this->markStallVerificationsVerified($reservationId);
        $this->endorseAndApproveCurrentRentalSummary($reservationId);

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.reservations.contract-finalize', $reservationId))
            ->assertForbidden();

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHas('success');

        $finalizedReservation = DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->first();
        $this->assertSame(
            Reservation::CONTRACT_FINALIZED,
            $finalizedReservation->contract_finalization_status
        );
        $schedule = DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->sole();
        $this->assertSame(12, DB::table('installment_schedule_items')
            ->where('schedule_id', $schedule->schedule_id)
            ->count());

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.reservations.contract-finalize', $reservationId))
            ->assertForbidden();
        $this->assertSame(1, DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame(12, DB::table('installment_schedule_items')
            ->where('schedule_id', $schedule->schedule_id)
            ->count());
    }

    public function test_admin_overview_shows_all_multistaff_stall_verifications(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk()
            ->assertSee('0 of 2 stalls verified', false)
            ->assertSee('A-VER-01', false)
            ->assertSee('B-VER-02', false)
            ->assertSee('GF-BLOCK-01-STALL-01', false)
            ->assertSee('GF-BLOCK-01-STALL-02', false)
            ->assertSee('Ari First', false)
            ->assertSee('Bea Second', false)
            ->assertSee('Pending', false);

        $this->assertNotSame($staffA, $staffB);
    }

    public function test_admin_rental_summary_keeps_base_and_additional_charge_ledgers_separate(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        $baseTotal = (float) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('total_amount');

        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update([
                'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
                'requirements_submitted_at' => '2027-01-02 09:00:00',
                'contract_finalized_by_name' => 'Admin Reviewer',
                'contract_finalized_at' => '2027-01-03 10:30:00',
            ]);
        $this->setStallVerification($reservationId, $stallA, $staffA, 'Verified', 'First assigned stall checked.');
        $this->setStallVerification($reservationId, $stallB, $staffB, 'Verified', 'Second assigned stall checked.');

        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => $staffA,
            'admin_id' => 1,
            'payment_date' => '2027-02-01',
            'payment_type' => 'Partial Payment',
            'amount' => 500,
            'payment_status' => 'Paid',
            'official_receipt_no' => 'BASE-SUMMARY-OR',
        ]);
        $scheduleId = DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => $baseTotal,
            'number_of_months' => 2,
            'monthly_amount' => $baseTotal / 2,
            'first_due_date' => '2027-01-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('installment_schedule_items')->insert([
            [
                'schedule_id' => $scheduleId,
                'installment_number' => 1,
                'due_date' => '2027-02-01',
                'amount_due' => $baseTotal / 2,
                'amount_paid' => 500,
                'installment_status' => 'Partially Paid',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'schedule_id' => $scheduleId,
                'installment_number' => 2,
                'due_date' => '2027-03-01',
                'amount_due' => $baseTotal / 2,
                'amount_paid' => 0,
                'installment_status' => 'Upcoming',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $additionalStallId = $this->createStall($staffA, 'A-ADD-SUMMARY');
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $additionalStallId,
            'responsible_staff_id' => $staffA,
            'staff_verification_status' => 'Pending',
            'start_date' => '2027-04-01',
            'end_date' => '2027-05-01',
            'rental_months' => 1,
            'rental_amount' => 0,
        ]);
        $chargeId = DB::table('additional_rental_charges')->insertGetId([
            'reservation_id' => $reservationId,
            'stall_id' => $additionalStallId,
            'start_date' => '2027-04-01',
            'end_date' => '2027-05-01',
            'rental_months' => 1,
            'rental_amount' => 1200,
            'amount_paid' => 300,
            'payment_status' => 'Partial',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('additional_rental_charge_payments')->insert([
            'additional_charge_id' => $chargeId,
            'admin_id' => 1,
            'amount' => 300,
            'payment_date' => '2027-04-01',
            'reference' => 'ADD-SUMMARY-REF',
            'remarks' => 'Separate additional-charge payment.',
            'submission_token' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->asAdmin()
            ->get(route('admin.reservations.rental-summary', $reservationId))
            ->assertOk()
            ->assertSeeText($reservationId)
            ->assertSeeText('Confirmed')
            ->assertSeeText('Admin Reviewer')
            ->assertSeeText('Contract finalized')
            ->assertSeeText('A-VER-01')
            ->assertSeeText('B-VER-02')
            ->assertSeeText('First assigned stall checked.')
            ->assertSeeText('Second assigned stall checked.')
            ->assertSeeText('Partially Paid')
            ->assertSeeText('BASE-SUMMARY-OR')
            ->assertSeeText('ADD-SUMMARY-REF')
            ->assertSeeText('Feb 01, 2027')
            ->assertSee('₱'.number_format($baseTotal, 2), false)
            ->assertSee('₱'.number_format($baseTotal - 500, 2), false)
            ->assertSee('₱'.number_format(($baseTotal / 2) - 500, 2), false)
            ->assertSee('₱1,200.00', false)
            ->assertSee('₱300.00', false)
            ->assertSee('₱900.00', false);

        $content = $response->getContent();
        $baseSectionStart = strpos($content, '<h3>Base Rental</h3>');
        $additionalSectionStart = strpos($content, '<h3>Additional-Stall Charges</h3>');
        $basePaymentSectionStart = strpos($content, '<h3>Base Rental Payment Overview</h3>');
        $additionalPaymentSectionStart = strpos($content, '<h3>Additional-Charge Payment Overview</h3>');

        $this->assertNotFalse($baseSectionStart);
        $this->assertNotFalse($additionalSectionStart);
        $this->assertNotFalse($basePaymentSectionStart);
        $this->assertNotFalse($additionalPaymentSectionStart);
        $this->assertStringNotContainsString(
            'A-ADD-SUMMARY',
            substr($content, $baseSectionStart, $additionalSectionStart - $baseSectionStart)
        );
        $this->assertStringContainsString(
            'A-ADD-SUMMARY',
            substr($content, $additionalSectionStart, $basePaymentSectionStart - $additionalSectionStart)
        );
        $this->assertStringContainsString(
            'BASE-SUMMARY-OR',
            substr($content, $basePaymentSectionStart, $additionalPaymentSectionStart - $basePaymentSectionStart)
        );
        $this->assertStringNotContainsString(
            'BASE-SUMMARY-OR',
            substr($content, $additionalPaymentSectionStart)
        );
        $this->assertSame(
            $baseTotal,
            (float) DB::table('reservation')->where('reservation_id', $reservationId)->value('total_amount')
        );
        $this->assertSame(
            500.0,
            (float) DB::table('payment')->where('reservation_id', $reservationId)->sum('amount')
        );
        $this->assertSame(
            500.0,
            (float) DB::table('installment_schedule_items')
                ->where('schedule_id', $scheduleId)
                ->where('installment_number', 1)
                ->value('amount_paid')
        );
        $this->assertSame(
            300.0,
            (float) DB::table('additional_rental_charges')
                ->where('additional_charge_id', $chargeId)
                ->value('amount_paid')
        );
    }

    public function test_rental_summary_requires_each_responsible_staff_endorsement_before_admin_review(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Reviewed my assigned stall.',
            ])
            ->assertRedirect(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertSessionHas('success');

        $this->withSession(['admin_id' => null, 'market_staff_id' => $staffA])
            ->post(route('admin.reservations.rental-summary.approve', $reservationId))
            ->assertRedirect(route('admin.login'));

        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 1,
            'status' => 'Awaiting Staff Endorsements',
        ]);
        $this->assertSame(
            1,
            DB::table('rental_summary_staff_endorsements')->count()
        );

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId))
            ->assertSessionHasErrors('review');

        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Duplicate submission.',
            ])
            ->assertSessionHasErrors('endorsement');
        $this->assertSame(
            1,
            DB::table('rental_summary_staff_endorsements')->count()
        );

        $this->withSession(['market_staff_id' => $staffB])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Reviewed my separately assigned stall.',
            ])
            ->assertRedirect(route('market-staff.stall-verifications.summary', $reservationId));

        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 1,
            'status' => 'Pending Admin Review',
        ]);

        $this->asAdmin()
            ->get(route('admin.reservations.rental-summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Pending Admin Review')
            ->assertSeeText('Ari First')
            ->assertSeeText('Bea Second')
            ->assertSeeText('A-VER-01')
            ->assertSeeText('B-VER-02');
    }

    public function test_rental_summary_endorsements_are_assignment_scoped_and_recalculated_after_reassignment(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        $staffC = $this->createStaff('Cara', 'Third');

        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Stall A reviewed.',
            ])
            ->assertRedirect();
        $this->withSession(['market_staff_id' => $staffB])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Stall B reviewed.',
            ])
            ->assertRedirect();

        $this->asAdmin()
            ->patch(route('admin.market-staff.transfer-responsibilities', $staffB), [
                'replacement_staff_id' => $staffC,
            ])
            ->assertSessionHas('success');

        $this->asAdmin()
            ->get(route('admin.reservations.rental-summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Awaiting Staff Endorsements')
            ->assertSeeText('Cara Third')
            ->assertSeeText('Outstanding')
            ->assertSeeText('Ari First')
            ->assertSeeText('Submitted');

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId))
            ->assertSessionHasErrors('review');

        $this->withSession(['market_staff_id' => $staffB])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Attempt to endorse a stall no longer assigned to me.',
            ])
            ->assertRedirect(route('market-staff.login'));

        $this->withSession(['market_staff_id' => $staffC])
            ->patch(route('market-staff.stall-verifications.update', [$reservationId, $stallB]), [
                'status' => 'Verified',
                'remarks' => 'Replacement verified the transferred stall.',
            ])
            ->assertSessionHas('success');
        $this->withSession(['market_staff_id' => $staffC])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Newly assigned stall reviewed.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 1,
            'status' => 'Pending Admin Review',
        ]);
        $this->assertDatabaseHas('rental_summary_staff_endorsements', [
            'staff_id' => $staffB,
            'remarks' => 'Stall B reviewed.',
        ]);
        $this->assertDatabaseHas('rental_summary_staff_endorsements', [
            'staff_id' => $staffC,
            'remarks' => 'Newly assigned stall reviewed.',
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallB,
            'responsible_staff_id' => $staffC,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $staffC,
        ]);
        $this->assertSame('Inactive', DB::table('market_staff')
            ->where('staff_id', $staffB)
            ->value('status'));
        $this->assertNotSame($stallA, $stallB);
    }

    public function test_one_staff_endorsement_covers_all_stalls_assigned_to_that_staff(): void
    {
        $staffId = $this->createStaff('Mia', 'Market');
        $vendorId = $this->createVendor($staffId);
        $stallA = $this->createStall($staffId, 'SAME-STAFF-01');
        $stallB = $this->createStall($staffId, 'SAME-STAFF-02');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $stallA,
            'Confirmed',
            '2027-01-01',
            '2027-03-01'
        );
        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update([
                'contract_finalization_status' => Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
            ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallB,
            'responsible_staff_id' => $staffId,
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-01',
            'rental_months' => 2,
            'rental_amount' => 3000,
        ]);

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Both assigned stalls reviewed.',
            ])
            ->assertRedirect();

        $this->assertSame(
            1,
            DB::table('rental_summary_staff_endorsements')->count()
        );
        $this->assertSame(
            2,
            DB::table('rental_summary_endorsement_stalls')->count()
        );
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'status' => 'Pending Admin Review',
        ]);
    }

    public function test_admin_can_approve_only_after_staff_endorsements_without_finalizing_contract_or_changing_finances(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();
        $baseTotal = (float) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('total_amount');

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Reviewed by Staff {$staffId}.",
                ])
                ->assertRedirect();
        }

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'Approved after review.',
            ])
            ->assertRedirect(route('admin.reservations.rental-summary', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 1,
            'status' => 'Approved',
            'admin_id' => 1,
            'admin_name' => 'Admin Reviewer',
            'admin_remarks' => 'Approved after review.',
        ]);
        $this->assertNotNull(
            DB::table('rental_summary_review_cycles')
                ->where('reservation_id', $reservationId)
                ->value('decided_at')
        );
        $this->assertSame(
            $baseTotal,
            (float) DB::table('reservation')
                ->where('reservation_id', $reservationId)
                ->value('total_amount')
        );
        $this->assertSame(0, DB::table('installment_schedule')->count());
        $this->assertNotSame(
            Reservation::CONTRACT_FINALIZED,
            DB::table('reservation')
                ->where('reservation_id', $reservationId)
                ->value('contract_finalization_status')
        );

        $vendor = Vendor::query()->findOrFail(
            (int) DB::table('reservation')
                ->where('reservation_id', $reservationId)
                ->value('vendor_id')
        );
        $summaryNotifications = $vendor->notifications()
            ->get()
            ->filter(fn ($notification): bool => ($notification->data['event_type'] ?? null) === 'rental_summary.approved');
        $this->assertCount(1, $summaryNotifications);
        $this->assertStringContainsString(
            'does not finalize the rental contract',
            $summaryNotifications->first()->data['message']
        );

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId))
            ->assertSessionHasErrors('review');
        $this->assertCount(
            1,
            $vendor->notifications()
                ->get()
                ->filter(fn ($notification): bool => ($notification->data['event_type'] ?? null) === 'rental_summary.approved')
        );
    }

    public function test_returned_rental_summary_requires_remarks_and_resubmission_preserves_history(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Initial review by Staff {$staffId}.",
                ])
                ->assertRedirect();
        }

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.return', $reservationId), [])
            ->assertSessionHasErrors('remarks');
        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.return', $reservationId), [
                'remarks' => 'Please correct the rental period details.',
            ])
            ->assertRedirect(route('admin.reservations.rental-summary', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 1,
            'status' => 'Returned for Correction',
            'admin_remarks' => 'Please correct the rental period details.',
        ]);

        $vendorId = (int) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('vendor_id');
        $vendor = Vendor::query()->findOrFail($vendorId);
        $returnedNotifications = $vendor->notifications()
            ->get()
            ->filter(fn ($notification): bool => ($notification->data['event_type'] ?? null) === 'rental_summary.returned_for_correction');
        $this->assertCount(1, $returnedNotifications);
        $this->assertStringContainsString(
            'Please correct the rental period details.',
            $returnedNotifications->first()->data['message']
        );

        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => "Resubmitted by Staff {$staffA}.",
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 2,
            'status' => 'Awaiting Staff Endorsements',
        ]);

        $this->withSession(['market_staff_id' => $staffB])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => "Resubmitted by Staff {$staffB}.",
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 2,
            'status' => 'Pending Admin Review',
        ]);
        $this->assertSame(
            4,
            DB::table('rental_summary_staff_endorsements')->count()
        );
        $this->assertSame(
            2,
            DB::table('rental_summary_staff_endorsements')
                ->where('cycle_id', DB::table('rental_summary_review_cycles')
                    ->where('reservation_id', $reservationId)
                    ->where('cycle_number', 1)
                    ->value('cycle_id'))
                ->count()
        );

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId))
            ->assertRedirect();
        $this->assertSame(
            1,
            $vendor->notifications()
                ->get()
                ->filter(fn ($notification): bool => ($notification->data['event_type'] ?? null) === 'rental_summary.approved')
                ->count()
        );
    }

    public function test_finalized_rental_summary_is_read_only_for_staff_and_admin_and_preserves_history(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Initial review by Staff {$staffId}.",
                ])
                ->assertRedirect();
        }

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.return', $reservationId), [
                'remarks' => 'Please confirm the updated rental details.',
            ])
            ->assertRedirect();

        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update([
                'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
            ]);

        $cyclesBefore = DB::table('rental_summary_review_cycles')
            ->where('reservation_id', $reservationId)
            ->orderBy('cycle_number')
            ->get([
                'cycle_id',
                'cycle_number',
                'status',
                'admin_id',
                'admin_remarks',
                'decided_at',
            ])
            ->map(fn ($cycle): array => (array) $cycle)
            ->all();
        $endorsementsBefore = DB::table('rental_summary_staff_endorsements')
            ->orderBy('endorsement_id')
            ->get(['endorsement_id', 'cycle_id', 'staff_id', 'version', 'remarks'])
            ->map(fn ($endorsement): array => (array) $endorsement)
            ->all();
        $vendorId = (int) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('vendor_id');
        $vendor = Vendor::query()->findOrFail($vendorId);

        $this->withSession(['market_staff_id' => $staffA])
            ->get(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertOk()
            ->assertSeeText('The rental contract has already been finalized.')
            ->assertSeeText('Your Endorsement and Review History')
            ->assertDontSeeText('Endorse assigned stalls');

        $this->asAdmin()
            ->get(route('admin.reservations.rental-summary', $reservationId))
            ->assertOk()
            ->assertSeeText('The rental contract has already been finalized.')
            ->assertSeeText('Endorsement and Admin Review History')
            ->assertSeeText('Please confirm the updated rental details.')
            ->assertSeeText('Returned for Correction')
            ->assertDontSeeText('Approve Rental Summary')
            ->assertDontSeeText('Return for Correction');

        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Direct POST after finalization must be rejected.',
            ])
            ->assertSessionHasErrors([
                'review' => 'The rental contract has already been finalized. The Rental Summary is read-only.',
            ]);

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'Direct approval after finalization must be rejected.',
            ])
            ->assertSessionHasErrors([
                'review' => 'The rental contract has already been finalized. The Rental Summary is read-only.',
            ]);
        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.return', $reservationId), [
                'remarks' => 'Direct return after finalization must be rejected.',
            ])
            ->assertSessionHasErrors([
                'review' => 'The rental contract has already been finalized. The Rental Summary is read-only.',
            ]);

        $cyclesAfter = DB::table('rental_summary_review_cycles')
            ->where('reservation_id', $reservationId)
            ->orderBy('cycle_number')
            ->get([
                'cycle_id',
                'cycle_number',
                'status',
                'admin_id',
                'admin_remarks',
                'decided_at',
            ])
            ->map(fn ($cycle): array => (array) $cycle)
            ->all();
        $endorsementsAfter = DB::table('rental_summary_staff_endorsements')
            ->orderBy('endorsement_id')
            ->get(['endorsement_id', 'cycle_id', 'staff_id', 'version', 'remarks'])
            ->map(fn ($endorsement): array => (array) $endorsement)
            ->all();

        $this->assertSame($cyclesBefore, $cyclesAfter);
        $this->assertSame($endorsementsBefore, $endorsementsAfter);
        $this->assertSame(1, count($cyclesAfter));
        $this->assertSame(2, count($endorsementsAfter));
        $this->assertSame(
            1,
            $vendor->notifications()
                ->where('data->event_type', 'rental_summary.returned_for_correction')
                ->count()
        );
        $this->assertSame(
            0,
            $vendor->notifications()
                ->where('data->event_type', 'rental_summary.approved')
                ->count()
        );
    }

    public function test_market_staff_rental_summary_is_scoped_to_their_assigned_stalls(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        $additionalStallA = $this->createStall($staffA, 'A-ADD-PRIVATE');
        $additionalStallB = $this->createStall($staffB, 'B-ADD-PRIVATE');

        foreach ([
            [$additionalStallA, $staffA, 1200, 'A-PRIVATE-CHARGE'],
            [$additionalStallB, $staffB, 800, 'B-PRIVATE-CHARGE'],
        ] as [$stallId, $responsibleStaffId, $amount, $reference]) {
            DB::table('reservation_stall')->insert([
                'reservation_id' => $reservationId,
                'stall_id' => $stallId,
                'responsible_staff_id' => $responsibleStaffId,
                'staff_verification_status' => 'Pending',
                'start_date' => '2027-04-01',
                'end_date' => '2027-05-01',
                'rental_months' => 1,
                'rental_amount' => 0,
            ]);
            $chargeId = DB::table('additional_rental_charges')->insertGetId([
                'reservation_id' => $reservationId,
                'stall_id' => $stallId,
                'start_date' => '2027-04-01',
                'end_date' => '2027-05-01',
                'rental_months' => 1,
                'rental_amount' => $amount,
                'amount_paid' => 0,
                'payment_status' => 'Unpaid',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('additional_rental_charge_payments')->insert([
                'additional_charge_id' => $chargeId,
                'admin_id' => 1,
                'amount' => 100,
                'payment_date' => '2027-04-01',
                'reference' => $reference,
                'submission_token' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => $staffA,
            'admin_id' => 1,
            'payment_date' => '2027-02-01',
            'payment_type' => 'Partial Payment',
            'amount' => 250,
            'payment_status' => 'Paid',
            'official_receipt_no' => 'SHARED-BASE-OR',
        ]);

        $staffAResponse = $this->withSession(['market_staff_id' => $staffA])
            ->get(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertOk()
            ->assertSeeText('A-VER-01')
            ->assertSeeText('A-ADD-PRIVATE')
            ->assertSeeText('A-PRIVATE-CHARGE')
            ->assertSeeText('SHARED-BASE-OR');
        $staffASummaryStart = strpos(
            $staffAResponse->getContent(),
            '<h2>Reservation Information</h2>'
        );
        $this->assertNotFalse($staffASummaryStart);
        $staffASummary = substr($staffAResponse->getContent(), $staffASummaryStart);
        $this->assertStringNotContainsString('B-VER-02', $staffASummary);
        $this->assertStringNotContainsString('B-ADD-PRIVATE', $staffASummary);
        $this->assertStringNotContainsString('B-PRIVATE-CHARGE', $staffASummary);

        $staffBResponse = $this->withSession(['market_staff_id' => $staffB])
            ->get(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertOk()
            ->assertSeeText('B-VER-02')
            ->assertSeeText('B-ADD-PRIVATE')
            ->assertSeeText('B-PRIVATE-CHARGE')
            ->assertSeeText('SHARED-BASE-OR');
        $staffBSummaryStart = strpos(
            $staffBResponse->getContent(),
            '<h2>Reservation Information</h2>'
        );
        $this->assertNotFalse($staffBSummaryStart);
        $staffBSummary = substr($staffBResponse->getContent(), $staffBSummaryStart);
        $this->assertStringNotContainsString('A-VER-01', $staffBSummary);
        $this->assertStringNotContainsString('A-ADD-PRIVATE', $staffBSummary);
        $this->assertStringNotContainsString('A-PRIVATE-CHARGE', $staffBSummary);

        $unauthorizedStaff = $this->createStaff('Unauthorised', 'Observer');
        $this->withSession(['market_staff_id' => $unauthorizedStaff])
            ->get(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertNotFound();

        $this->assertNotSame($stallA, $stallB);
    }

    public function test_verification_status_or_remarks_changes_require_only_the_affected_staff_to_reendorse(): void
    {
        [$reservationId, $staffA, $staffB, $stallA] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Endorsed by Staff {$staffId}.",
                ])
                ->assertRedirect();
        }

        $this->setStallVerification(
            $reservationId,
            $stallA,
            $staffA,
            'Rejected',
            'Initial stall details are incorrect.'
        );

        $this->withSession(['market_staff_id' => $staffA])
            ->get(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Requires re-endorsement');
        $this->withSession(['market_staff_id' => $staffB])
            ->get(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Submitted');

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId))
            ->assertSessionHasErrors('review');

        $this->setStallVerification(
            $reservationId,
            $stallA,
            $staffA,
            'Verified',
            'Updated verification remarks.'
        );
        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Re-endorsed after verification status and remarks changed.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('rental_summary_staff_endorsements', [
            'staff_id' => $staffA,
            'version' => 2,
        ]);
    }

    public function test_reservation_rental_total_changes_require_all_staff_to_reendorse(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Initial total review {$staffId}.",
                ])
                ->assertRedirect();
        }

        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update(['total_amount' => 9876.50]);

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->get(route('market-staff.stall-verifications.summary', $reservationId))
                ->assertOk()
                ->assertSeeText('Requires re-endorsement');
        }

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId))
            ->assertSessionHasErrors('review');
    }

    public function test_additional_charge_payment_changes_require_only_its_assigned_staff_to_reendorse(): void
    {
        [$reservationId, $staffA, $staffB, $stallA] = $this->createCrossStaffReservation();

        $chargeId = DB::table('additional_rental_charges')->insertGetId([
            'reservation_id' => $reservationId,
            'stall_id' => $stallA,
            'start_date' => '2027-04-01',
            'end_date' => '2027-05-01',
            'rental_months' => 1,
            'rental_amount' => 1200,
            'amount_paid' => 300,
            'payment_status' => 'Partial',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Initial charge review {$staffId}.",
                ])
                ->assertRedirect();
        }

        DB::table('additional_rental_charges')
            ->where('additional_charge_id', $chargeId)
            ->update([
                'amount_paid' => 1200,
                'payment_status' => 'Paid',
            ]);

        $this->withSession(['market_staff_id' => $staffA])
            ->get(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Requires re-endorsement');
        $this->withSession(['market_staff_id' => $staffB])
            ->get(route('market-staff.stall-verifications.summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Submitted');
    }

    public function test_duplicate_concurrent_admin_decisions_and_duplicate_staff_submissions_leave_one_active_decision(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Concurrent-style review {$staffId}.",
                ])
                ->assertRedirect();
        }

        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'This duplicate must be rejected.',
            ])
            ->assertSessionHasErrors('endorsement');

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'First decision.',
            ])
            ->assertRedirect();
        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'Duplicate decision.',
            ])
            ->assertSessionHasErrors('review');

        $this->assertSame(
            1,
            DB::table('rental_summary_review_cycles')
                ->where('reservation_id', $reservationId)
                ->where('status', 'Approved')
                ->count()
        );
    }

    public function test_admin_cannot_approve_a_request_assigned_to_active_but_unactivated_staff(): void
    {
        $staffId = $this->createStaff('Active', 'Unactivated');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'ACTIVATION-APPROVAL');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId);
        DB::table('market_staff')
            ->where('staff_id', $staffId)
            ->update(['activation_required' => true]);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertSessionHasErrors('request');

        $this->assertDatabaseHas('reservation_requests', [
            'request_id' => $requestId,
            'request_status' => 'Pending',
        ]);
        $this->assertSame(0, DB::table('reservation')->count());
    }

    public function test_finalization_rejects_an_unactivated_responsible_staff_despite_prior_summary_approval(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        $this->setStallVerification($reservationId, $stallA, $staffA, 'Verified', 'A checked.');
        $this->setStallVerification($reservationId, $stallB, $staffB, 'Verified', 'B checked.');
        $this->endorseAndApproveCurrentRentalSummary($reservationId);

        DB::table('market_staff')
            ->where('staff_id', $staffB)
            ->update(['activation_required' => true]);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');

        $this->assertSame(Reservation::CONTRACT_AWAITING_FINALIZATION, DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('contract_finalization_status'));
        $this->assertSame(0, DB::table('installment_schedule')->count());
    }

    public function test_finalization_rejects_prior_approval_when_responsibility_no_longer_matches_stall_owner(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        $this->setStallVerification($reservationId, $stallA, $staffA, 'Verified', 'A checked.');
        $this->setStallVerification($reservationId, $stallB, $staffB, 'Verified', 'B checked.');
        $this->endorseAndApproveCurrentRentalSummary($reservationId);
        DB::table('stall')
            ->where('stall_id', $stallB)
            ->update(['staff_id' => $staffA]);

        $this->asAdmin()
            ->get(route('admin.reservations.rental-summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Staff responsibility must be assigned or repaired for')
            ->assertSeeText('B-VER-02');
        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');
        $this->assertSame(0, DB::table('installment_schedule')->count());
    }

    public function test_unassigned_stalls_block_admin_approval(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Reviewed by {$staffId}.",
                ])
                ->assertRedirect();
        }

        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallB)
            ->update(['responsible_staff_id' => null]);

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId))
            ->assertSessionHasErrors('review');
        $this->asAdmin()
            ->get(route('admin.reservations.rental-summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Awaiting Staff Endorsements')
            ->assertSeeText('Staff responsibility must be assigned');
    }

    public function test_notification_creation_is_discarded_when_review_decision_transaction_rolls_back(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Rollback review {$staffId}.",
                ])
                ->assertRedirect();
        }

        $vendorId = (int) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('vendor_id');
        DB::beginTransaction();
        try {
            $this->asAdmin()
                ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                    'remarks' => 'This decision must roll back.',
                ])
                ->assertRedirect();
        } finally {
            DB::rollBack();
        }

        $this->assertSame(
            0,
            Vendor::query()->findOrFail($vendorId)->notifications()
                ->get()
                ->filter(fn ($notification): bool => str_starts_with(
                    (string) ($notification->data['event_type'] ?? ''),
                    'rental_summary.'
                ))
                ->count()
        );
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'status' => 'Pending Admin Review',
        ]);
    }

    public function test_failed_rental_summary_notification_is_retried_and_repeated_command_runs_are_idempotent(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Recovery review {$staffId}.",
                ])
                ->assertRedirect();
        }

        $realNotifications = app(PortalNotificationService::class);
        $failedNotifications = \Mockery::mock(PortalNotificationService::class);
        $failedNotifications->shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('Simulated notification storage failure.'));
        app()->instance(PortalNotificationService::class, $failedNotifications);

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'Approved for recovery test.',
            ])
            ->assertRedirect();

        $vendorId = (int) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('vendor_id');
        $vendor = Vendor::query()->findOrFail($vendorId);
        $cycleId = (int) DB::table('rental_summary_review_cycles')
            ->where('reservation_id', $reservationId)
            ->value('cycle_id');

        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'cycle_id' => $cycleId,
            'vendor_notification_status' => 'Failed',
        ]);
        $this->assertSame(
            0,
            $vendor->notifications()
                ->where('data->event_type', 'rental_summary.approved')
                ->count()
        );

        app()->instance(PortalNotificationService::class, $realNotifications);

        $this->artisan('rental-summary:retry-notifications')
            ->expectsOutputToContain('Processed 1 Rental Summary decision notification(s); delivered or confirmed 1; recorded 0 failure(s).')
            ->assertExitCode(0);
        $this->artisan('rental-summary:retry-notifications')
            ->expectsOutputToContain('Processed 0 Rental Summary decision notification(s); delivered or confirmed 0; recorded 0 failure(s).')
            ->assertExitCode(0);

        $this->assertSame(
            1,
            $vendor->notifications()
                ->where('data->event_type', 'rental_summary.approved')
                ->count()
        );
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'cycle_id' => $cycleId,
            'vendor_notification_status' => 'Sent',
        ]);
    }

    public function test_retry_reconciles_a_stale_pending_state_without_duplicating_an_existing_notification(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Concurrent retry review {$staffId}.",
                ])
                ->assertRedirect();
        }

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'Approved for idempotency test.',
            ])
            ->assertRedirect();

        $vendorId = (int) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('vendor_id');
        $vendor = Vendor::query()->findOrFail($vendorId);
        $cycleId = (int) DB::table('rental_summary_review_cycles')
            ->where('reservation_id', $reservationId)
            ->value('cycle_id');

        $this->assertSame(
            1,
            $vendor->notifications()
                ->where('data->event_type', 'rental_summary.approved')
                ->count()
        );

        DB::table('rental_summary_review_cycles')
            ->where('cycle_id', $cycleId)
            ->update([
                'vendor_notification_status' => 'Pending',
                'vendor_notification_sent_at' => null,
            ]);

        $firstAttempt = app(RentalSummaryReviewService::class)
            ->recoverPendingVendorNotifications();
        $secondAttempt = app(RentalSummaryReviewService::class)
            ->recoverPendingVendorNotifications();

        $this->assertSame(['attempted' => 1, 'sent' => 1, 'failed' => 0], $firstAttempt);
        $this->assertSame(['attempted' => 0, 'sent' => 0, 'failed' => 0], $secondAttempt);
        $this->assertSame(
            1,
            $vendor->notifications()
                ->where('data->event_type', 'rental_summary.approved')
                ->count()
        );
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'cycle_id' => $cycleId,
            'vendor_notification_status' => 'Sent',
        ]);
    }

    public function test_duplicate_admin_decision_does_not_create_another_decision_or_notification(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Admin decision review {$staffId}.",
                ])
                ->assertRedirect();
        }

        $approveRoute = route('admin.reservations.rental-summary.approve', $reservationId);
        $this->asAdmin()
            ->post($approveRoute, ['remarks' => 'Approved once.'])
            ->assertRedirect();
        $this->asAdmin()
            ->post($approveRoute, ['remarks' => 'Attempted duplicate approval.'])
            ->assertSessionHasErrors('review');

        $vendorId = (int) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('vendor_id');
        $vendor = Vendor::query()->findOrFail($vendorId);

        $this->assertSame(
            1,
            DB::table('rental_summary_review_cycles')
                ->where('reservation_id', $reservationId)
                ->where('status', RentalSummaryReviewCycle::STATUS_APPROVED)
                ->count()
        );
        $this->assertSame(
            1,
            $vendor->notifications()
                ->where('data->event_type', 'rental_summary.approved')
                ->count()
        );
    }

    public function test_rental_summary_notification_retry_schedule_is_hourly_and_non_overlapping(): void
    {
        $retryEvent = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains(
                (string) $event->command,
                'rental-summary:retry-notifications'
            ));

        $this->assertNotNull($retryEvent);
        $this->assertSame('0 * * * *', $retryEvent->expression);
        $this->assertTrue($retryEvent->withoutOverlapping);

    }

    public function test_rental_summary_displays_reservations_without_additional_stall_charges(): void
    {
        $staffId = $this->createStaff('Mia', 'Market');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'SUMMARY-BASE-ONLY');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $stallId,
            'Confirmed',
            '2027-01-01',
            '2027-03-01'
        );

        $this->asAdmin()
            ->get(route('admin.reservations.rental-summary', $reservationId))
            ->assertOk()
            ->assertSeeText('Base Rental')
            ->assertSeeText('SUMMARY-BASE-ONLY')
            ->assertSeeText('No additional-stall charges are recorded.')
            ->assertSeeText('No additional-charge payments are recorded.')
            ->assertSeeText('No base installment schedule has been generated.');
    }

    public function test_admin_can_assign_an_unassigned_stall_and_responsible_staff_can_verify_it(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallB)
            ->update(['responsible_staff_id' => null]);

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk()
            ->assertSee('Not assigned', false)
            ->assertSee('Contract finalization is blocked until every stall has an assigned responsible Market Staff member', false)
            ->assertSee('value="'.$staffB.'"', false);

        $this->asAdmin()
            ->patch(route('admin.reservations.stalls.responsible-staff', [$reservationId, $stallB]), [
                'responsible_staff_id' => $staffB,
            ])
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallB,
            'responsible_staff_id' => $staffB,
        ]);
        $audit = DB::table('audit_logs')
            ->where('action', 'reservation_stall_responsibility_assigned')
            ->sole();
        $this->assertSame('admin', $audit->actor_type);
        $this->assertSame(1, (int) $audit->actor_id);
        $this->assertSame((string) $reservationId, $audit->affected_record_id);
        $this->assertStringContainsString("stall #{$stallB}", $audit->description);
        $this->assertStringContainsString('previous responsible Staff was Unassigned', $audit->description);
        $this->assertStringContainsString('Bea Second', $audit->description);
        $this->assertNotNull($audit->created_at);

        $this->withSession(['market_staff_id' => $staffB])
            ->get(route('market-staff.stall-verifications.show', [$reservationId, $stallB]))
            ->assertOk()
            ->assertSeeText('B-VER-02');

        $this->withSession(['market_staff_id' => $staffB])
            ->patch(route('market-staff.stall-verifications.update', [$reservationId, $stallB]), [
                'status' => 'Verified',
                'remarks' => 'Assigned stall checked.',
            ])
            ->assertSessionHas('success');

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');
        $this->assertSame(0, DB::table('installment_schedule')->count());
        $this->assertNotSame($staffA, $staffB);
    }

    public function test_responsibility_repair_rejects_ineligible_staff_and_never_overwrites_assignments(): void
    {
        [$reservationId, $staffA, $staffB, $stallA] = $this->createCrossStaffReservation();
        $assignmentRoute = route(
            'admin.reservations.stalls.responsible-staff',
            [$reservationId, $stallA]
        );

        $this->asAdmin()
            ->patch($assignmentRoute, ['responsible_staff_id' => $staffB])
            ->assertSessionHasErrors('responsible_staff_id');
        $this->assertSame(
            $staffA,
            (int) DB::table('reservation_stall')
                ->where('reservation_id', $reservationId)
                ->where('stall_id', $stallA)
                ->value('responsible_staff_id')
        );

        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallA)
            ->update(['responsible_staff_id' => null]);
        $inactiveStaff = $this->createStaff('Inactive', 'Staff', 'Inactive');
        DB::table('stall')
            ->where('stall_id', $stallA)
            ->update(['staff_id' => $inactiveStaff]);

        $this->asAdmin()
            ->patch($assignmentRoute, ['responsible_staff_id' => $inactiveStaff])
            ->assertSessionHasErrors('responsible_staff_id');

        $unactivatedStaff = $this->createStaff('Active', 'Unactivated');
        DB::table('market_staff')
            ->where('staff_id', $unactivatedStaff)
            ->update(['activation_required' => true]);
        DB::table('stall')
            ->where('stall_id', $stallA)
            ->update(['staff_id' => $unactivatedStaff]);

        $this->asAdmin()
            ->patch($assignmentRoute, ['responsible_staff_id' => $unactivatedStaff])
            ->assertSessionHasErrors('responsible_staff_id');

        $this->asAdmin()
            ->patch($assignmentRoute, ['responsible_staff_id' => 999999])
            ->assertSessionHasErrors('responsible_staff_id');

        $this->withSession(['market_staff_id' => $staffA])
            ->patch($assignmentRoute, ['responsible_staff_id' => $staffA])
            ->assertRedirect('/');

        $this->assertNull(DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallA)
            ->value('responsible_staff_id'));
        $this->assertSame(0, DB::table('audit_logs')
            ->where('action', 'reservation_stall_responsibility_assigned')
            ->count());

        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update(['contract_finalization_status' => Reservation::CONTRACT_FINALIZED]);
        $this->asAdmin()
            ->patch($assignmentRoute, ['responsible_staff_id' => $staffA])
            ->assertSessionHasErrors('responsible_staff_id');
        $this->assertNull(DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallA)
            ->value('responsible_staff_id'));
        $this->assertNotSame($staffA, $staffB);
    }

    public function test_pending_request_responsibility_repair_preserves_coordinator_and_notifies_new_staff(): void
    {
        $coordinatorId = $this->createStaff('Original', 'Coordinator');
        $replacementStaffId = $this->createStaff('Current', 'Owner');
        $vendorId = $this->createVendor($coordinatorId);
        $stallId = $this->createStall($replacementStaffId, 'REPAIR-01');
        $requestId = $this->createRequest($coordinatorId, $vendorId, $stallId);

        DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->where('stall_id', $stallId)
            ->update(['responsible_staff_id' => null]);

        $this->asAdmin()
            ->get(route('admin.reservation-requests.show', $requestId))
            ->assertOk()
            ->assertSeeText('Original request coordinator')
            ->assertSeeText('Current responsible Market Staff');

        $this->asAdmin()
            ->patch(route('admin.reservation-requests.stalls.responsible-staff', [
                $requestId,
                $stallId,
            ]), [
                'responsible_staff_id' => $replacementStaffId,
            ])
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $this->assertSame(
            $coordinatorId,
            (int) DB::table('reservation_requests')
                ->where('request_id', $requestId)
                ->value('staff_id')
        );
        $this->assertSame(
            $replacementStaffId,
            (int) DB::table('reservation_request_stall')
                ->where('request_id', $requestId)
                ->where('stall_id', $stallId)
                ->value('responsible_staff_id')
        );
        $audit = DB::table('audit_logs')
            ->where('action', 'reservation_request_stall_responsibility_repaired')
            ->sole();
        $this->assertStringContainsString('Original request coordinator remains', $audit->description);

        $notification = MarketStaff::query()
            ->findOrFail($replacementStaffId)
            ->notifications()
            ->sole();
        $this->assertSame(
            'reservation_request.responsibility_assigned',
            $notification->data['event_type']
        );
        $this->assertSame($requestId, (int) $notification->data['related_record_id']);
    }

    public function test_request_responsibility_repair_rejects_terminal_requests_and_unactivated_staff(): void
    {
        $coordinatorId = $this->createStaff('Original', 'Coordinator');
        $replacementStaffId = $this->createStaff('New', 'Owner');
        $vendorId = $this->createVendor($coordinatorId);
        $stallId = $this->createStall($replacementStaffId, 'REPAIR-02');
        $terminalRequestId = $this->createRequest(
            $coordinatorId,
            $vendorId,
            $stallId,
            'Rejected'
        );

        DB::table('reservation_request_stall')
            ->where('request_id', $terminalRequestId)
            ->where('stall_id', $stallId)
            ->update(['responsible_staff_id' => null]);

        $route = route('admin.reservation-requests.stalls.responsible-staff', [
            $terminalRequestId,
            $stallId,
        ]);
        $this->asAdmin()
            ->patch($route, ['responsible_staff_id' => $replacementStaffId])
            ->assertSessionHasErrors('request');
        $this->assertNull(DB::table('reservation_request_stall')
            ->where('request_id', $terminalRequestId)
            ->where('stall_id', $stallId)
            ->value('responsible_staff_id'));

        $pendingRequestId = $this->createRequest(
            $coordinatorId,
            $vendorId,
            $stallId,
            'Pending'
        );
        DB::table('reservation_request_stall')
            ->where('request_id', $pendingRequestId)
            ->where('stall_id', $stallId)
            ->update(['responsible_staff_id' => null]);
        DB::table('market_staff')
            ->where('staff_id', $replacementStaffId)
            ->update(['activation_required' => true]);

        $this->asAdmin()
            ->patch(route('admin.reservation-requests.stalls.responsible-staff', [
                $pendingRequestId,
                $stallId,
            ]), [
                'responsible_staff_id' => $replacementStaffId,
            ])
            ->assertSessionHasErrors('responsible_staff_id');
        $this->assertNull(DB::table('reservation_request_stall')
            ->where('request_id', $pendingRequestId)
            ->where('stall_id', $stallId)
            ->value('responsible_staff_id'));
    }

    public function test_inactive_or_outdated_reservation_assignment_repair_resets_verification_and_preserves_other_assignments(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        $inactivePreviousStaffId = $this->createStaff('Previous', 'Inactive', 'Inactive');
        $staffBNotificationCount = MarketStaff::query()
            ->findOrFail($staffB)
            ->notifications()
            ->count();
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallB)
            ->update([
                'responsible_staff_id' => $inactivePreviousStaffId,
                'staff_verification_status' => 'Verified',
                'staff_verification_remarks' => 'Previous staff verification.',
                'staff_verified_at' => now(),
                'staff_verified_by_id' => $inactivePreviousStaffId,
                'staff_verified_by_name' => 'Previous Inactive',
            ]);
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'staff_id' => $staffA,
            'admin_id' => 1,
            'processed_by_staff_id' => $staffA,
            'payment_date' => '2027-01-15',
            'payment_type' => 'Cash',
            'amount' => 250,
            'payment_status' => 'Recorded',
            'official_receipt_no' => 'OR-REPAIR-001',
        ]);
        $scheduleId = DB::table('installment_schedule')->insertGetId([
            'reservation_id' => $reservationId,
            'total_amount' => 36000,
            'number_of_months' => 12,
            'monthly_amount' => 3000,
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('installment_schedule_items')->insert([
            'schedule_id' => $scheduleId,
            'installment_number' => 1,
            'due_date' => '2027-02-01',
            'amount_due' => 3000,
            'amount_paid' => 250,
            'installment_status' => 'Partial',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $additionalChargeId = DB::table('additional_rental_charges')->insertGetId([
            'reservation_id' => $reservationId,
            'stall_id' => $stallB,
            'start_date' => '2027-02-01',
            'end_date' => '2028-02-01',
            'rental_months' => 12,
            'rental_amount' => 18000,
            'amount_paid' => 100,
            'payment_status' => 'Partial',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('additional_rental_charge_payments')->insert([
            'additional_charge_id' => $additionalChargeId,
            'admin_id' => 1,
            'amount' => 100,
            'payment_date' => '2027-02-01',
            'reference' => 'ADD-REPAIR-001',
            'remarks' => 'Existing additional-stall payment.',
            'submission_token' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $financialRecordsBefore = [
            'payments' => DB::table('payment')->where('reservation_id', $reservationId)->get()->toArray(),
            'schedules' => DB::table('installment_schedule')->where('reservation_id', $reservationId)->get()->toArray(),
            'installments' => DB::table('installment_schedule_items')->where('schedule_id', $scheduleId)->get()->toArray(),
            'additional_charges' => DB::table('additional_rental_charges')->where('reservation_id', $reservationId)->get()->toArray(),
            'additional_charge_payments' => DB::table('additional_rental_charge_payments')
                ->where('additional_charge_id', $additionalChargeId)
                ->get()
                ->toArray(),
        ];

        $this->asAdmin()
            ->patch(route('admin.reservations.stalls.responsible-staff', [
                $reservationId,
                $stallB,
            ]), [
                'responsible_staff_id' => $staffB,
            ])
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $repaired = DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallB)
            ->first();
        $this->assertSame($staffB, (int) $repaired->responsible_staff_id);
        $this->assertSame('Pending', $repaired->staff_verification_status);
        $this->assertNull($repaired->staff_verified_at);
        $this->assertNull($repaired->staff_verified_by_id);
        $this->assertNull($repaired->staff_verified_by_name);
        $this->assertSame(
            $staffA,
            (int) DB::table('reservation_stall')
                ->where('reservation_id', $reservationId)
                ->where('stall_id', $stallA)
                ->value('responsible_staff_id')
        );
        $audit = DB::table('audit_logs')
            ->where('action', 'reservation_stall_responsibility_repaired')
            ->sole();
        $this->assertStringContainsString('Previous staff verification.', $audit->description);
        $this->assertEquals(
            $financialRecordsBefore['payments'],
            DB::table('payment')->where('reservation_id', $reservationId)->get()->toArray()
        );
        $this->assertEquals(
            $financialRecordsBefore['schedules'],
            DB::table('installment_schedule')->where('reservation_id', $reservationId)->get()->toArray()
        );
        $this->assertEquals(
            $financialRecordsBefore['installments'],
            DB::table('installment_schedule_items')->where('schedule_id', $scheduleId)->get()->toArray()
        );
        $this->assertEquals(
            $financialRecordsBefore['additional_charges'],
            DB::table('additional_rental_charges')->where('reservation_id', $reservationId)->get()->toArray()
        );
        $this->assertEquals(
            $financialRecordsBefore['additional_charge_payments'],
            DB::table('additional_rental_charge_payments')
                ->where('additional_charge_id', $additionalChargeId)
                ->get()
                ->toArray()
        );
        $this->assertSame(1, MarketStaff::query()
            ->findOrFail($staffB)
            ->notifications()
            ->count() - $staffBNotificationCount);
        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');
    }

    public function test_active_but_unactivated_previous_reservation_assignment_can_be_repaired(): void
    {
        [$reservationId, , $staffB, , $stallB] = $this->createCrossStaffReservation();
        $unactivatedPreviousStaffId = $this->createStaff('Previous', 'Unactivated');
        DB::table('market_staff')
            ->where('staff_id', $unactivatedPreviousStaffId)
            ->update(['activation_required' => true]);
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallB)
            ->update([
                'responsible_staff_id' => $unactivatedPreviousStaffId,
                'staff_verification_status' => 'Verified',
                'staff_verified_by_id' => $unactivatedPreviousStaffId,
                'staff_verified_by_name' => 'Previous Unactivated',
                'staff_verified_at' => now(),
                'staff_verification_remarks' => 'Legacy verification.',
            ]);

        $this->asAdmin()
            ->patch(route('admin.reservations.stalls.responsible-staff', [
                $reservationId,
                $stallB,
            ]), [
                'responsible_staff_id' => $staffB,
            ])
            ->assertSessionHas('success');

        $repaired = DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallB)
            ->first();
        $this->assertSame($staffB, (int) $repaired->responsible_staff_id);
        $this->assertSame('Pending', $repaired->staff_verification_status);
        $audit = DB::table('audit_logs')
            ->where('action', 'reservation_stall_responsibility_repaired')
            ->sole();
        $this->assertStringContainsString('Previous Unactivated', $audit->description);
    }

    public function test_repair_reconstructs_only_a_stall_from_a_unique_approved_request(): void
    {
        [$reservationId, $staffA, $staffB, , $stallB] = $this->createCrossStaffReservation();
        $staffBNotificationCount = MarketStaff::query()
            ->findOrFail($staffB)
            ->notifications()
            ->count();
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallB)
            ->delete();

        $this->asAdmin()
            ->patch(route('admin.reservations.stalls.responsible-staff', [
                $reservationId,
                $stallB,
            ]), [
                'responsible_staff_id' => $staffB,
            ])
            ->assertRedirect(route('admin.reservations.show', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallB,
            'responsible_staff_id' => $staffB,
            'staff_verification_status' => 'Pending',
        ]);
        $this->assertSame(
            $staffA,
            (int) DB::table('reservation_stall')
                ->where('reservation_id', $reservationId)
                ->where('stall_id', '!=', $stallB)
                ->value('responsible_staff_id')
        );
        $audit = DB::table('audit_logs')
            ->where('action', 'reservation_stall_responsibility_repaired')
            ->sole();
        $this->assertStringContainsString('Missing reservation-stall row', $audit->description);
        $this->assertSame(
            1,
            MarketStaff::query()
                ->findOrFail($staffB)
                ->notifications()
                ->count() - $staffBNotificationCount
        );
        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');
    }

    public function test_missing_stall_with_multiple_approved_source_requests_is_reported_for_manual_investigation(): void
    {
        [$reservationId, $staffA] = $this->createCrossStaffReservation();
        $vendorId = (int) DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->value('vendor_id');
        $ambiguousStallId = $this->createStall($staffA, 'AMBIGUOUS-STALL');
        $this->createRequest(
            $staffA,
            $vendorId,
            $ambiguousStallId,
            'Approved',
            overrides: ['reservation_id' => $reservationId]
        );

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk()
            ->assertSee('AMBIGUOUS-STALL', false)
            ->assertSee('expected stall set is ambiguous', false)
            ->assertDontSee('Repair missing row', false);

        $this->asAdmin()
            ->patch(route('admin.reservations.stalls.responsible-staff', [
                $reservationId,
                $ambiguousStallId,
            ]), [
                'responsible_staff_id' => $staffA,
            ])
            ->assertSessionHasErrors('responsible_staff_id');

        $this->assertDatabaseMissing('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $ambiguousStallId,
        ]);
    }

    public function test_responsibility_repair_requires_fresh_verification_endorsement_and_admin_approval(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        $this->setStallVerification($reservationId, $stallA, $staffA, 'Verified', 'A checked.');
        $this->setStallVerification($reservationId, $stallB, $staffB, 'Verified', 'B checked.');
        $this->endorseAndApproveCurrentRentalSummary($reservationId);

        $previousCycle = DB::table('rental_summary_review_cycles')
            ->where('reservation_id', $reservationId)
            ->orderByDesc('cycle_number')
            ->first();
        $previousEndorsementCount = DB::table('rental_summary_staff_endorsements')->count();
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallB)
            ->update([
                'responsible_staff_id' => $staffA,
                'staff_verified_by_id' => $staffA,
                'staff_verified_by_name' => 'Ari First',
            ]);

        $this->asAdmin()
            ->patch(route('admin.reservations.stalls.responsible-staff', [
                $reservationId,
                $stallB,
            ]), [
                'responsible_staff_id' => $staffB,
            ])
            ->assertSessionHas('success');

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');
        $this->withSession(['market_staff_id' => $staffB])
            ->patch(route('market-staff.stall-verifications.update', [
                $reservationId,
                $stallB,
            ]), [
                'status' => 'Verified',
                'remarks' => 'Fresh verification after responsibility repair.',
            ])
            ->assertSessionHas('success');
        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Fresh summary endorsement after repair.',
            ])
            ->assertSessionHas('success');
        $this->withSession(['market_staff_id' => $staffB])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Fresh summary endorsement after repair.',
            ])
            ->assertSessionHas('success');
        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'Fresh Admin review after repair.',
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'cycle_id' => $previousCycle->cycle_id,
            'status' => 'Approved',
        ]);
        $this->assertSame(
            2,
            DB::table('rental_summary_review_cycles')
                ->where('reservation_id', $reservationId)
                ->count()
        );
        $this->assertGreaterThan(
            $previousEndorsementCount,
            DB::table('rental_summary_staff_endorsements')->count()
        );
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 2,
            'status' => 'Approved',
        ]);
    }

    public function test_admin_finalization_requires_all_multistaff_stalls_verified_and_keeps_one_schedule(): void
    {
        [$reservationId, $staffA, $staffB, $stallA, $stallB] = $this->createCrossStaffReservation();
        $requirements = DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->get()
            ->keyBy('requirement_type');

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');

        foreach (['Business Permit', 'Signed Rental Contract'] as $requirementType) {
            $this->asAdmin()
                ->patch(route('admin.reservations.contract-requirements.update', [
                    $reservationId,
                    $requirements[$requirementType]->id,
                ]), [
                    'status' => 'Completed',
                    'remarks' => '',
                ])
                ->assertSessionHas('success');
        }

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');
        $this->assertSame(0, DB::table('installment_schedule')->count());

        $this->setStallVerification($reservationId, $stallA, $staffA, 'Verified', 'Checked and verified.');
        $this->setStallVerification($reservationId, $stallB, $staffB, 'Rejected', 'Safety issue requires correction.');

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk()
            ->assertSee('1 of 2 stalls verified', false)
            ->assertSee('Rejected', false)
            ->assertSee('Safety issue requires correction.', false);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');
        $this->assertSame(0, DB::table('installment_schedule')->count());

        $this->setStallVerification($reservationId, $stallB, $staffB, 'Verified', 'Correction inspected.');
        $this->endorseAndApproveCurrentRentalSummary($reservationId);

        $transactionQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$transactionQueries): void {
            if ($query->connection->transactionLevel() > 0) {
                $transactionQueries[] = [
                    'sql' => strtolower($query->sql),
                    'bindings' => $query->bindings,
                ];
            }
        });

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHas('success');

        $lockedStallIds = [];
        $lastStallLockIndex = null;
        $reservationLockIndex = null;

        foreach ($transactionQueries as $index => $query) {
            $sql = $query['sql'];

            if (
                str_contains($sql, 'from "stall"')
                && str_contains($sql, 'stall_id')
                && str_contains($sql, '= ?')
                && str_contains($sql, 'limit 1')
                && isset($query['bindings'][0])
            ) {
                $lockedStallIds[] = (int) $query['bindings'][0];
                $lastStallLockIndex = $index;
            }

            if (
                $reservationLockIndex === null
                && str_contains($sql, 'from "reservation"')
                && str_contains($sql, 'reservation_id')
                && str_contains($sql, '= ?')
            ) {
                $reservationLockIndex = $index;
            }
        }

        $expectedStallIds = [$stallA, $stallB];
        sort($expectedStallIds, SORT_NUMERIC);
        $this->assertSame($expectedStallIds, $lockedStallIds);
        $this->assertNotNull($lastStallLockIndex);
        $this->assertNotNull($reservationLockIndex);
        $this->assertGreaterThan($lastStallLockIndex, $reservationLockIndex);

        $this->assertSame(1, DB::table('reservation')->count());
        $this->assertSame(2, DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame(1, DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertSame(12, DB::table('installment_schedule_items')->count());
        $this->assertSame(0, DB::table('payment')->count());
    }

    public function test_finalization_rejects_a_reservation_with_an_archived_stall(): void
    {
        [$reservationId, , , $stallA] = $this->createCrossStaffReservation();
        DB::table('stall')
            ->where('stall_id', $stallA)
            ->update(['is_archived' => true]);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors('contract_finalization');

        $this->assertSame(
            0,
            DB::table('installment_schedule')
                ->where('reservation_id', $reservationId)
                ->count()
        );
        $this->assertDatabaseMissing('reservation', [
            'reservation_id' => $reservationId,
            'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
        ]);
    }

    public function test_multi_stall_locks_are_acquired_in_ascending_primary_key_order(): void
    {
        [, , , $stallA, $stallB] = $this->createCrossStaffReservation();
        $lockedIds = [];

        DB::listen(function (QueryExecuted $query) use (&$lockedIds): void {
            $sql = strtolower($query->sql);

            if (
                $query->connection->transactionLevel() > 0
                && str_contains($sql, 'from "stall"')
                && str_contains($sql, 'stall_id')
                && str_contains($sql, '= ?')
                && str_contains($sql, 'limit 1')
                && isset($query->bindings[0])
            ) {
                $lockedIds[] = (int) $query->bindings[0];
            }
        });

        DB::transaction(function () use ($stallA, $stallB): void {
            app(ReservationAvailability::class)->lockStalls([$stallB, $stallA]);
        });

        $expectedIds = [$stallA, $stallB];
        sort($expectedIds, SORT_NUMERIC);
        $this->assertSame($expectedIds, $lockedIds);
    }

    public function test_contract_finalization_requires_all_staff_endorsements_and_approved_summary(): void
    {
        [$reservationId, $staffA, $staffB] = $this->createCrossStaffReservation();
        $requirements = DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->get()
            ->keyBy('requirement_type');

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');

        foreach (['Business Permit', 'Signed Rental Contract'] as $requirementType) {
            $this->asAdmin()
                ->patch(route('admin.reservations.contract-requirements.update', [
                    $reservationId,
                    $requirements[$requirementType]->id,
                ]), [
                    'status' => 'Completed',
                    'remarks' => '',
                ])
                ->assertSessionHas('success');
        }

        $this->markStallVerificationsVerified($reservationId);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors([
                'contract_finalization' => 'The Rental Summary must be approved by the Admin before contract finalization.',
            ]);
        $this->assertSame(0, DB::table('rental_summary_review_cycles')->count());
        $this->assertSame(0, DB::table('installment_schedule')->count());

        $this->withSession(['market_staff_id' => $staffA])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'First Staff endorsement.',
            ])
            ->assertRedirect();

        $incompleteMessage = 'All required Staff endorsements and Admin approval must be completed before contract finalization.';
        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors([
                'contract_finalization' => $incompleteMessage,
            ]);

        $this->withSession(['market_staff_id' => $staffB])
            ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                'remarks' => 'Second Staff endorsement.',
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'status' => 'Pending Admin Review',
        ]);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors([
                'contract_finalization' => $incompleteMessage,
            ]);

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.return', $reservationId), [
                'remarks' => 'Please correct the rental details.',
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'status' => 'Returned for Correction',
        ]);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors([
                'contract_finalization' => $incompleteMessage,
            ]);

        foreach ([$staffA, $staffB] as $staffId) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => "Resubmitted by Staff {$staffId}.",
                ])
                ->assertRedirect();
        }

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'Approved after required resubmissions.',
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 2,
            'status' => 'Approved',
        ]);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHas('success');
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $reservationId,
            'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
        ]);
        $this->assertSame(1, DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->count());
    }

    public function test_finalization_rejects_stale_approved_summary_until_reendorsement_and_reapproval(): void
    {
        [$reservationId, $staffA, $staffB, $stallA] = $this->createCrossStaffReservation();
        $replacementStaff = $this->createStaff('Cara', 'Replacement');
        $requirements = DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->get()
            ->keyBy('requirement_type');

        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');

        foreach (['Business Permit', 'Signed Rental Contract'] as $requirementType) {
            $this->asAdmin()
                ->patch(route('admin.reservations.contract-requirements.update', [
                    $reservationId,
                    $requirements[$requirementType]->id,
                ]), [
                    'status' => 'Completed',
                    'remarks' => '',
                ])
                ->assertSessionHas('success');
        }

        $this->markStallVerificationsVerified($reservationId);
        $this->endorseAndApproveCurrentRentalSummary($reservationId);

        $originalEndorsementCount = DB::table('rental_summary_staff_endorsements')
            ->where('cycle_id', DB::table('rental_summary_review_cycles')
                ->where('reservation_id', $reservationId)
                ->value('cycle_id'))
            ->count();

        $this->asAdmin()
            ->patch(route('admin.market-staff.transfer-responsibilities', $staffA), [
                'replacement_staff_id' => $replacementStaff,
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallA,
            'responsible_staff_id' => $replacementStaff,
            'staff_verification_status' => 'Pending',
            'staff_verified_by_id' => null,
            'staff_verified_at' => null,
        ]);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHasErrors([
                'contract_finalization' => 'The approved Rental Summary is no longer current. Please complete the required re-endorsement and Admin review before finalizing the contract.',
            ]);
        $this->assertSame(0, DB::table('installment_schedule')->count());
        $this->assertNotSame(
            Reservation::CONTRACT_FINALIZED,
            DB::table('reservation')
                ->where('reservation_id', $reservationId)
                ->value('contract_finalization_status')
        );

        $this->withSession(['market_staff_id' => $replacementStaff])
            ->patch(route('market-staff.stall-verifications.update', [$reservationId, $stallA]), [
                'status' => 'Verified',
                'remarks' => 'Replacement verification after transfer.',
            ])
            ->assertSessionHas('success');

        $this->endorseAndApproveCurrentRentalSummary($reservationId);
        $this->assertSame(
            $originalEndorsementCount,
            DB::table('rental_summary_staff_endorsements')
                ->where('cycle_id', DB::table('rental_summary_review_cycles')
                    ->where('reservation_id', $reservationId)
                    ->orderBy('cycle_number')
                    ->value('cycle_id'))
                ->count()
        );
        $this->assertDatabaseHas('rental_summary_staff_endorsements', [
            'staff_id' => $staffA,
            'cycle_id' => DB::table('rental_summary_review_cycles')
                ->where('reservation_id', $reservationId)
                ->where('cycle_number', 1)
                ->value('cycle_id'),
        ]);
        $this->assertDatabaseHas('rental_summary_staff_endorsements', [
            'staff_id' => $replacementStaff,
            'cycle_id' => DB::table('rental_summary_review_cycles')
                ->where('reservation_id', $reservationId)
                ->where('cycle_number', 2)
                ->value('cycle_id'),
        ]);
        $this->assertSame(
            2,
            DB::table('rental_summary_review_cycles')
                ->where('reservation_id', $reservationId)
                ->count()
        );
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 1,
            'status' => 'Approved',
        ]);
        $this->assertDatabaseHas('rental_summary_review_cycles', [
            'reservation_id' => $reservationId,
            'cycle_number' => 2,
            'status' => 'Approved',
        ]);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHas('success');
        $this->assertSame(1, DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->count());
    }

    public function test_staff_request_to_admin_finalization_generates_one_shared_installment_schedule(): void
    {
        $staffId = $this->createStaff('Lifecycle', 'Staff');
        $vendorId = $this->createVendor($staffId, 'Lina', 'Lifecycle');
        $stallId = $this->createStall($staffId, 'L-01', 1500);
        $requestId = $this->createRequest(
            $staffId,
            $vendorId,
            $stallId,
            submittedAt: '2026-12-01 09:00:00',
            overrides: [
                'reservation_date' => '2026-12-01',
                'start_date' => '2027-01-01',
                'end_date' => '2028-01-01',
                'requested_remarks' => 'Lifecycle integration request.',
            ]
        );

        $this->assertSame(1, DB::table('reservation_requests')->count());
        $this->assertSame(1, DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->count());
        DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->update(['monthly_rental_rate' => 1500]);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId), [
                'review_remarks' => 'Approved for the lifecycle test.',
            ])
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $reservationId = (int) DB::table('reservation_requests')
            ->where('request_id', $requestId)
            ->value('reservation_id');
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $staffId,
            'monthly_rental_rate' => 1500,
        ]);

        $this->withSession(['market_staff_id' => $staffId])
            ->patch(route('market-staff.stall-verifications.update', [$reservationId, $stallId]), [
                'status' => 'Verified',
                'remarks' => 'Lifecycle stall verification completed.',
            ])
            ->assertRedirect(route('market-staff.stall-verifications.show', [$reservationId, $stallId]))
            ->assertSessionHas('success');

        $requirements = DB::table('rental_contract_requirements')
            ->where('reservation_id', $reservationId)
            ->get()
            ->keyBy('requirement_type');
        $this->asAdmin()
            ->patch(route('admin.reservations.contract-requirements.submit', $reservationId))
            ->assertSessionHas('success');

        foreach (['Business Permit', 'Signed Rental Contract'] as $requirementType) {
            $this->asAdmin()
                ->patch(route('admin.reservations.contract-requirements.update', [
                    $reservationId,
                    $requirements[$requirementType]->id,
                ]), [
                    'status' => 'Completed',
                    'remarks' => '',
                ])
                ->assertSessionHas('success');
        }

        $this->markStallVerificationsVerified($reservationId);
        $this->endorseAndApproveCurrentRentalSummary($reservationId);

        $this->asAdmin()
            ->post(route('admin.reservations.contract-finalize', $reservationId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $reservationId,
            'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
            'rental_months' => 12,
            'total_amount' => 18000,
        ]);
        $finalizedReservation = DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->first();
        $this->assertSame('2027-01-01', substr($finalizedReservation->start_date, 0, 10));
        $this->assertSame('2028-01-01', substr($finalizedReservation->end_date, 0, 10));
        $this->assertSame(1, DB::table('reservation')->count());
        $this->assertSame(1, DB::table('installment_schedule')
            ->where('reservation_id', $reservationId)
            ->count());
        $this->assertDatabaseHas('installment_schedule', [
            'reservation_id' => $reservationId,
            'total_amount' => 18000,
            'monthly_amount' => 1500,
            'number_of_months' => 12,
        ]);
        $this->assertSame(12, DB::table('installment_schedule_items')->count());
    }

    public function test_vendor_request_approval_requires_eligibility_but_not_vendor_staff_assignment(): void
    {
        $staffId = $this->createStaff('Noah', 'Market');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'V-02');
        $requestId = $this->createRequest(
            null,
            $vendorId,
            $stallId,
            'Pending',
            null,
            ['request_source' => 'vendor']
        );

        DB::table('vendor')->where('vendor_id', $vendorId)->update(['status' => 'Pending']);
        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertSessionHasErrors('request');

        DB::table('vendor')->where('vendor_id', $vendorId)->update(['status' => 'Active']);
        DB::table('vendor_document')
            ->where('vendor_id', $vendorId)
            ->update(['verification_status' => 'Pending']);
        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertSessionHasErrors('request');

        DB::table('vendor')->where('vendor_id', $vendorId)->update([
            'status' => 'Active',
            'staff_id' => null,
        ]);
        DB::table('vendor_document')
            ->where('vendor_id', $vendorId)
            ->update(['verification_status' => 'Verified']);
        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $this->assertSame(
            'Approved',
            DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status')
        );
        $this->assertSame($staffId, (int) DB::table('reservation')->value('staff_id'));
    }

    public function test_admin_reservation_details_show_additional_charge_payment_form_and_history(): void
    {
        $staffId = $this->createStaff('Ari', 'Assigned');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-68');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $stallId,
            'Confirmed',
            '2027-01-01',
            '2027-03-01'
        );
        $chargeId = (int) DB::table('additional_rental_charges')->insertGetId([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'start_date' => '2027-02-01',
            'end_date' => '2027-03-01',
            'rental_months' => 1,
            'rental_amount' => 1200,
            'amount_paid' => 300,
            'payment_status' => 'Partial',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('additional_rental_charge_payments')->insert([
            'additional_charge_id' => $chargeId,
            'admin_id' => 1,
            'amount' => 300,
            'payment_date' => '2027-02-01',
            'reference' => 'ADD-CHARGE-RECEIPT-01',
            'remarks' => 'Initial additional stall payment.',
            'submission_token' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->asAdmin()
            ->get(route('admin.reservations.show', $reservationId))
            ->assertOk()
            ->assertSeeText('Additional Stall Charges')
            ->assertSee('₱1,200.00', false)
            ->assertSee('₱300.00', false)
            ->assertSee('₱900.00', false)
            ->assertSeeText('ADD-CHARGE-RECEIPT-01')
            ->assertSeeText('Initial additional stall payment.')
            ->assertSeeText('Admin Reviewer')
            ->assertSeeText('Record additional-charge payment')
            ->assertSee(route('admin.reservations.additional-rental-charges.payments.store', [
                'reservation' => $reservationId,
                'charge' => $chargeId,
            ]), false);
    }

    public function test_admin_reservation_summary_formats_whole_and_decimal_currency_to_two_places(): void
    {
        $staffId = $this->createStaff('Mia', 'Market');
        $vendorId = $this->createVendor($staffId);
        $wholeAmountStallId = $this->createStall($staffId, 'A-69');
        $decimalAmountStallId = $this->createStall($staffId, 'A-70');
        $wholeAmountReservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $wholeAmountStallId,
            'Confirmed',
            '2027-01-01',
            '2027-03-01'
        );
        $decimalAmountReservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $decimalAmountStallId,
            'Confirmed',
            '2027-04-01',
            '2027-06-01'
        );

        DB::table('reservation')
            ->where('reservation_id', $wholeAmountReservationId)
            ->update(['total_amount' => 1200]);
        DB::table('reservation')
            ->where('reservation_id', $decimalAmountReservationId)
            ->update(['total_amount' => 1234.56]);
        DB::table('payment')->insert([
            'reservation_id' => $decimalAmountReservationId,
            'staff_id' => $staffId,
            'admin_id' => 1,
            'payment_date' => '2026-12-10',
            'payment_type' => 'Cash',
            'amount' => 1000,
            'payment_status' => 'Recorded',
            'official_receipt_no' => 'OR-DECIMAL-01',
        ]);

        $this->asAdmin()
            ->get(route('admin.reservations.show', $wholeAmountReservationId))
            ->assertOk()
            ->assertSee('₱1,200.00', false)
            ->assertSee('₱0.00', false);

        $this->asAdmin()
            ->get(route('admin.reservations.show', $decimalAmountReservationId))
            ->assertOk()
            ->assertSee('₱1,234.56', false)
            ->assertSee('₱1,000.00', false)
            ->assertSee('₱234.56', false);
    }

    public function test_vendor_request_approval_rechecks_stall_availability(): void
    {
        $staffId = $this->createStaff('Mia', 'Market');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'V-04');
        $requestId = $this->createRequest(
            null,
            $vendorId,
            $stallId,
            'Pending',
            null,
            ['request_source' => 'vendor']
        );
        $otherVendorId = $this->createVendor($staffId, 'Nia', 'Seller');
        $this->createExistingReservation(
            $otherVendorId,
            $staffId,
            $stallId,
            'Confirmed',
            '2027-01-15',
            '2027-02-15'
        );

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertSessionHasErrors('request');

        $this->assertSame(
            'Pending',
            DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status')
        );
        $this->assertSame(1, DB::table('reservation')->count());
    }

    public function test_admin_can_reject_vendor_request_and_safely_notify_the_vendor(): void
    {
        $staffId = $this->createStaff('Ava', 'Market');
        $vendorId = $this->createVendor($staffId);
        $otherVendorId = $this->createVendor($staffId, 'Other', 'Vendor');
        $stallId = $this->createStall($staffId, 'V-03');
        $requestId = $this->createRequest(
            null,
            $vendorId,
            $stallId,
            'Pending',
            null,
            ['request_source' => 'vendor']
        );

        $this->asAdmin()
            ->post(route('admin.reservation-requests.reject', $requestId), [
                'review_remarks' => 'Use <script>alert(1)</script> in the remarks.',
            ])
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $requestRecord = DB::table('reservation_requests')
            ->where('request_id', $requestId)
            ->first();
        $this->assertSame('Rejected', $requestRecord->request_status);
        $this->assertSame('Use <script>alert(1)</script> in the remarks.', $requestRecord->review_remarks);
        $this->assertSame($staffId, (int) $requestRecord->staff_id);
        $this->assertNull($requestRecord->reservation_id);
        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(0, DB::table('payment')->count());
        $staffNotification = MarketStaff::query()->findOrFail($staffId)->notifications()->sole();
        $this->assertSame('reservation_request.rejected', $staffNotification->data['event_type']);
        $this->assertSame($requestId, $staffNotification->data['related_record_id']);

        $vendor = Vendor::query()->findOrFail($vendorId);
        $notification = $vendor->notifications()->sole();
        $this->assertSame('reservation_request.rejected', $notification->data['event_type']);
        $this->assertStringContainsString(
            'Use <script>alert(1)</script> in the remarks.',
            $notification->data['message']
        );
        $this->assertSame([
            'route' => 'vendor.reservations.show',
            'parameters' => ['requestId' => $requestId],
        ], $notification->data['destination']);
        $this->assertSame(0, Vendor::query()->findOrFail($otherVendorId)->notifications()->count());

        $notificationBell = [
            'unreadCount' => 1,
            'notifications' => app(PortalNotificationService::class)->recent($vendor),
            'readAllRoute' => 'vendor.notifications.read-all',
            'inboxUrl' => route('vendor.notifications.index'),
            'readRoute' => 'vendor.notifications.read',
        ];
        $renderedBell = view('partials.notification-bell', [
            'notificationBell' => $notificationBell,
        ])->render();
        $this->assertStringContainsString(
            'Use &lt;script&gt;alert(1)&lt;/script&gt; in the remarks.',
            $renderedBell
        );
        $this->assertStringNotContainsString(
            'Use <script>alert(1)</script> in the remarks.',
            $renderedBell
        );
    }

    public function test_administrator_cannot_confirm_a_reservation_over_a_pending_staff_request(): void
    {
        $staffId = $this->createStaff('Lee', 'Park');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-52');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $stallId,
            'Pending',
            '2027-01-01',
            '2027-03-01'
        );
        $this->createRequest($staffId, $vendorId, $stallId);

        $this->asAdmin()
            ->patch(route('admin.reservations.status', $reservationId), [
                'reservation_status' => 'Confirmed',
            ])
            ->assertSessionHasErrors('reservation_status');

        $this->assertSame(
            'Pending',
            DB::table('reservation')->where('reservation_id', $reservationId)->value('reservation_status')
        );
    }

    public function test_confirmed_reservation_cannot_revert_to_pending(): void
    {
        $staffId = $this->createStaff('Ari', 'River');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-62');
        $startDate = now()->addMonth()->toDateString();
        $endDate = now()->addMonths(3)->toDateString();
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $stallId,
            'Confirmed',
            $startDate,
            $endDate
        );
        DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->update([
                'contract_finalization_status' => Reservation::CONTRACT_FINALIZED,
            ]);

        $this->asAdmin()
            ->patch(route('admin.reservations.status', $reservationId), [
                'reservation_status' => 'Pending',
            ])
            ->assertSessionHasErrors('reservation_status');

        $reservation = DB::table('reservation')
            ->where('reservation_id', $reservationId)
            ->first();
        $this->assertSame('Confirmed', $reservation->reservation_status);
        $this->assertSame(
            Reservation::CONTRACT_FINALIZED,
            $reservation->contract_finalization_status
        );
    }

    public function test_future_confirmed_reservation_without_recorded_payments_can_be_cancelled(): void
    {
        $staffId = $this->createStaff('Nia', 'Park');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-63');
        $reservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $stallId,
            'Confirmed',
            now()->addMonth()->toDateString(),
            now()->addMonths(3)->toDateString()
        );

        $this->asAdmin()
            ->patch(route('admin.reservations.status', $reservationId), [
                'reservation_status' => 'Cancelled',
            ])
            ->assertSessionHas('success');

        $this->assertSame(
            'Cancelled',
            DB::table('reservation')->where('reservation_id', $reservationId)->value('reservation_status')
        );
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'action' => 'status_updated',
            'affected_record_id' => (string) $reservationId,
        ]);
    }

    public function test_reservations_with_recorded_payments_cannot_be_cancelled(): void
    {
        $staffId = $this->createStaff('Eli', 'Santos');
        $vendorId = $this->createVendor($staffId);
        $statuses = ['Paid', 'Recorded'];

        foreach ($statuses as $index => $paymentStatus) {
            $stallId = $this->createStall($staffId, 'A-6'.(4 + $index));
            $reservationId = $this->createExistingReservation(
                $vendorId,
                $staffId,
                $stallId,
                'Confirmed',
                now()->addMonth()->toDateString(),
                now()->addMonths(3)->toDateString()
            );
            DB::table('payment')->insert([
                'reservation_id' => $reservationId,
                'staff_id' => $staffId,
                'payment_date' => now()->toDateString(),
                'payment_type' => 'Cash',
                'amount' => 500,
                'payment_status' => $paymentStatus,
                'official_receipt_no' => 'CANCEL-TEST-'.$index,
            ]);

            $this->asAdmin()
                ->patch(route('admin.reservations.status', $reservationId), [
                    'reservation_status' => 'Cancelled',
                ])
                ->assertSessionHasErrors('reservation_status');

            $this->assertSame(
                'Confirmed',
                DB::table('reservation')->where('reservation_id', $reservationId)->value('reservation_status')
            );
        }
    }

    public function test_completed_and_cancelled_reservations_cannot_be_reopened(): void
    {
        $staffId = $this->createStaff('Sol', 'Cruz');
        $vendorId = $this->createVendor($staffId);
        $completedStallId = $this->createStall($staffId, 'A-66');
        $cancelledStallId = $this->createStall($staffId, 'A-67');
        $completedReservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $completedStallId,
            'Completed',
            now()->subMonths(3)->toDateString(),
            now()->subMonth()->toDateString()
        );
        $cancelledReservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $cancelledStallId,
            'Cancelled',
            now()->addMonth()->toDateString(),
            now()->addMonths(3)->toDateString()
        );

        foreach ([
            [$completedReservationId, 'Confirmed'],
            [$cancelledReservationId, 'Pending'],
        ] as [$reservationId, $requestedStatus]) {
            $this->asAdmin()
                ->patch(route('admin.reservations.status', $reservationId), [
                    'reservation_status' => $requestedStatus,
                ])
                ->assertSessionHasErrors('reservation_status');
        }

        $this->assertSame(
            'Completed',
            DB::table('reservation')->where('reservation_id', $completedReservationId)->value('reservation_status')
        );
        $this->assertSame(
            'Cancelled',
            DB::table('reservation')->where('reservation_id', $cancelledReservationId)->value('reservation_status')
        );
    }

    public function test_confirmation_preserves_archived_maintenance_and_vendor_limit_checks(): void
    {
        $staffId = $this->createStaff('Ava', 'Hill');
        $vendorId = $this->createVendor($staffId);
        $archivedStallId = $this->createStall($staffId, 'A-54');
        $maintenanceStallId = $this->createStall($staffId, 'A-55');
        $archivedReservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $archivedStallId,
            'Pending',
            '2027-01-01',
            '2027-03-01'
        );
        $maintenanceReservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $maintenanceStallId,
            'Pending',
            '2027-01-01',
            '2027-03-01'
        );

        DB::table('stall')
            ->where('stall_id', $archivedStallId)
            ->update(['is_archived' => true]);
        DB::table('stall')
            ->where('stall_id', $maintenanceStallId)
            ->update(['stall_status' => 'Under Maintenance']);

        foreach ([$archivedReservationId, $maintenanceReservationId] as $reservationId) {
            $this->asAdmin()
                ->patch(route('admin.reservations.status', $reservationId), [
                    'reservation_status' => 'Confirmed',
                ])
                ->assertSessionHasErrors('reservation_status');
        }

        DB::table('reservation')
            ->whereIn('reservation_id', [$archivedReservationId, $maintenanceReservationId])
            ->update(['reservation_status' => 'Cancelled']);

        $otherStallId = $this->createStall($staffId, 'A-57');
        $targetFirstStallId = $this->createStall($staffId, 'A-58');
        $targetSecondStallId = $this->createStall($staffId, 'A-59');
        $this->createExistingReservation(
            $vendorId,
            $staffId,
            $otherStallId,
            'Confirmed',
            '2027-01-01',
            '2027-03-01'
        );
        $overLimitReservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $targetFirstStallId,
            'Pending',
            '2027-01-01',
            '2027-03-01'
        );
        DB::table('reservation_stall')->insert([
            'reservation_id' => $overLimitReservationId,
            'stall_id' => $targetSecondStallId,
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-01',
            'rental_months' => 2,
            'rental_amount' => 3000,
        ]);

        $this->asAdmin()
            ->patch(route('admin.reservations.status', $overLimitReservationId), [
                'reservation_status' => 'Confirmed',
            ])
            ->assertSessionHasErrors('reservation_status');

        $this->assertSame(
            'Pending',
            DB::table('reservation')->where('reservation_id', $overLimitReservationId)->value('reservation_status')
        );
    }

    public function test_rejection_requires_remarks_and_cannot_create_or_repeat_reservation(): void
    {
        $staffId = $this->createStaff('Rina', 'West');
        $otherStaffId = $this->createStaff('Other', 'Staff');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-41');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.reject', $requestId))
            ->assertSessionHasErrors('review_remarks');

        $this->asAdmin()
            ->post(route('admin.reservation-requests.reject', $requestId), [
                'review_remarks' => str_repeat('x', 1001),
            ])
            ->assertSessionHasErrors('review_remarks');

        $this->assertSame('Pending', DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status'));
        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(0, DB::table('payment')->count());

        $this->asAdmin()
            ->post(route('admin.reservation-requests.reject', $requestId), [
                'review_remarks' => '   Vendor requested dates are unavailable.   ',
            ])
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        $requestRecord = DB::table('reservation_requests')->where('request_id', $requestId)->first();
        $this->assertSame('Rejected', $requestRecord->request_status);
        $this->assertSame('Vendor requested dates are unavailable.', $requestRecord->review_remarks);
        $this->assertSame(1, (int) $requestRecord->reviewer_admin_id);
        $this->assertNotNull($requestRecord->reviewed_at);
        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame(1, DB::table('reservation_request_stall')->where('request_id', $requestId)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'reservation_request_rejected')->count());

        $notification = MarketStaff::query()->findOrFail($staffId)->notifications()->sole();
        $this->assertSame('reservation_request.rejected', $notification->data['event_type']);
        $this->assertSame($requestId, $notification->data['related_record_id']);
        $this->assertStringContainsString(
            'Vendor requested dates are unavailable.',
            $notification->data['message']
        );
        $this->assertSame(0, MarketStaff::query()->findOrFail($otherStaffId)->notifications()->count());

        $this->asAdmin()
            ->post(route('admin.reservation-requests.reject', $requestId), [
                'review_remarks' => 'Repeated rejection.',
            ])
            ->assertSessionHasErrors('request');
        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(1, MarketStaff::query()->findOrFail($staffId)->notifications()->count());

        $this->asAdmin()
            ->get(route('admin.reservation-requests.show', $requestId))
            ->assertOk()
            ->assertSeeText('Vendor requested dates are unavailable.')
            ->assertDontSeeText('Approve and confirm reservation')
            ->assertDontSeeText('Reject request');
    }

    public function test_rejection_notifies_the_current_responsible_staff_after_vendor_transfer(): void
    {
        $staffId = $this->createStaff('Original', 'Staff');
        $newStaffId = $this->createStaff('New', 'Staff');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-81');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId);

        DB::table('vendor')->where('vendor_id', $vendorId)->update(['staff_id' => $newStaffId]);
        DB::table('stall')->where('stall_id', $stallId)->update(['staff_id' => $newStaffId]);
        DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->where('stall_id', $stallId)
            ->update(['responsible_staff_id' => $newStaffId]);
        DB::table('market_staff')->where('staff_id', $staffId)->update(['status' => 'Inactive']);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.reject', $requestId), [
                'review_remarks' => 'Please submit updated availability dates.',
            ])
            ->assertRedirect(route('admin.reservation-requests.show', $requestId));

        $this->assertSame(0, MarketStaff::query()->findOrFail($staffId)->notifications()->count());
        $this->assertSame(1, MarketStaff::query()->findOrFail($newStaffId)->notifications()->count());
        $this->assertSame(
            'reservation_request.rejected',
            MarketStaff::query()->findOrFail($newStaffId)->notifications()->sole()->data['event_type']
        );
    }

    public function test_vendor_request_rejection_notifies_each_active_current_responsible_staff_once(): void
    {
        $originalCoordinatorId = $this->createStaff('Original', 'Coordinator');
        $currentStaffId = $this->createStaff('Current', 'Responsible');
        $otherStaffId = $this->createStaff('Other', 'Responsible');
        $vendorId = $this->createVendor($currentStaffId);
        $firstStallId = $this->createStall($currentStaffId, 'NOTICE-01');
        $secondStallId = $this->createStall($currentStaffId, 'NOTICE-02');
        $thirdStallId = $this->createStall($otherStaffId, 'NOTICE-03');
        $requestId = $this->createRequest(
            $originalCoordinatorId,
            $vendorId,
            $firstStallId,
            'Pending',
            null,
            [
                'request_source' => ReservationRequest::SOURCE_VENDOR,
                'staff_id' => $originalCoordinatorId,
                'stall_ids' => [$firstStallId, $secondStallId, $thirdStallId],
            ]
        );
        DB::table('market_staff')->where('staff_id', $originalCoordinatorId)
            ->update(['status' => 'Inactive']);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.reject', $requestId), [
                'review_remarks' => 'The requested stalls are unavailable.',
            ])
            ->assertRedirect(route('admin.reservation-requests.show', $requestId));

        $this->assertSame(0, MarketStaff::query()
            ->findOrFail($originalCoordinatorId)
            ->notifications()
            ->count());
        $this->assertSame(1, MarketStaff::query()
            ->findOrFail($currentStaffId)
            ->notifications()
            ->count());
        $this->assertSame(1, MarketStaff::query()
            ->findOrFail($otherStaffId)
            ->notifications()
            ->count());
        $this->assertSame(1, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        $this->assertSame(
            $originalCoordinatorId,
            (int) DB::table('reservation_requests')
                ->where('request_id', $requestId)
                ->value('staff_id')
        );
    }

    public function test_vendor_rejection_does_not_notify_an_inactive_vendor(): void
    {
        $staffId = $this->createStaff('Inactive', 'Vendor Staff');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'V-05');
        $requestId = $this->createRequest(
            null,
            $vendorId,
            $stallId,
            'Pending',
            null,
            ['request_source' => ReservationRequest::SOURCE_VENDOR]
        );
        DB::table('vendor')->where('vendor_id', $vendorId)->update(['status' => 'Inactive']);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.reject', $requestId), [
                'review_remarks' => 'Please submit updated availability dates.',
            ])
            ->assertRedirect(route('admin.reservation-requests.show', $requestId));

        $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        $staffNotification = MarketStaff::query()->findOrFail($staffId)->notifications()->sole();
        $this->assertSame('reservation_request.rejected', $staffNotification->data['event_type']);
        $this->assertSame($requestId, $staffNotification->data['related_record_id']);
    }

    public function test_approval_notifications_are_discarded_when_an_outer_transaction_rolls_back(): void
    {
        $staffId = $this->createStaff('Rollback', 'Staff');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'ROLLBACK-02');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId);

        DB::beginTransaction();

        try {
            $this->asAdmin()
                ->post(route('admin.reservation-requests.approve', $requestId))
                ->assertRedirect(route('admin.reservation-requests.show', $requestId));

            $this->assertSame(0, MarketStaff::query()->findOrFail($staffId)->notifications()->count());
            $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(
            'Pending',
            DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status')
        );
        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(0, MarketStaff::query()->findOrFail($staffId)->notifications()->count());
        $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
    }

    public function test_approval_revalidates_vendor_documents_and_responsible_staff_status_not_vendor_assignment(): void
    {
        $staffId = $this->createStaff('Mara', 'Lane');
        $otherStaffId = $this->createStaff('Other', 'Staff');
        $vendorId = $this->createVendor($staffId, 'Nina', 'Trader', 'Inactive', false);
        $stallId = $this->createStall($staffId, 'B-10');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId);

        $this->postApprovalAndAssertBlocked($requestId);

        DB::table('vendor')->where('vendor_id', $vendorId)->update(['status' => 'Active']);
        $this->postApprovalAndAssertBlocked($requestId);

        $this->createVendorDocument($vendorId, 'Pending');
        $this->postApprovalAndAssertBlocked($requestId);

        $this->createVendorDocument($vendorId, 'Verified');
        DB::table('market_staff')->where('staff_id', $staffId)->update(['status' => 'Inactive']);
        $this->postApprovalAndAssertBlocked($requestId);

        DB::table('market_staff')->where('staff_id', $staffId)->update(['status' => 'Active']);
        DB::table('market_staff')
            ->where('staff_id', $staffId)
            ->update(['activation_required' => true]);
        $this->postApprovalAndAssertBlocked($requestId);

        DB::table('market_staff')
            ->where('staff_id', $staffId)
            ->update(['activation_required' => false]);
        DB::table('vendor')->where('vendor_id', $vendorId)->update(['staff_id' => $otherStaffId]);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');
        $this->assertSame(1, DB::table('reservation')->count());
        $this->assertSame($staffId, (int) DB::table('reservation')->value('staff_id'));
    }

    public function test_approval_revalidates_reservation_date_order_before_creating_records(): void
    {
        $staffId = $this->createStaff('Nia', 'Park');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'B-11');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId, 'Pending', null, [
            'reservation_date' => '2027-02-01',
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-01',
        ]);

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertSessionHasErrors(['reservation_date', 'start_date']);

        $this->assertSame('Pending', DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status'));
        $this->assertSame(0, DB::table('reservation')->count());
    }

    public function test_approval_rejects_reassigned_archived_maintenance_and_unpriced_stalls(): void
    {
        $staffId = $this->createStaff('Ari', 'Rivera');
        $otherStaffId = $this->createStaff('Bea', 'Rivera');
        $vendorId = $this->createVendor($staffId);
        $stallIds = [
            $this->createStall($staffId, 'C-11'),
            $this->createStall($staffId, 'C-12'),
            $this->createStall($staffId, 'C-13'),
            $this->createStall($staffId, 'C-14'),
        ];
        $requestIds = [];

        foreach ($stallIds as $stallId) {
            $requestIds[] = $this->createRequest($staffId, $vendorId, $stallId);
        }

        DB::table('stall')->where('stall_id', $stallIds[0])->update(['staff_id' => $otherStaffId]);
        DB::table('stall')->where('stall_id', $stallIds[1])->update(['is_archived' => true]);
        DB::table('stall')->where('stall_id', $stallIds[2])->update(['stall_status' => 'Under Maintenance']);
        DB::table('stall')->where('stall_id', $stallIds[3])->update(['rental_price' => 0]);

        foreach ($requestIds as $requestId) {
            $this->postApprovalAndAssertBlocked($requestId);
        }

        $this->assertSame(0, DB::table('reservation')->count());
    }

    public function test_approval_rejects_historical_overlaps_with_reservations_and_other_pending_requests(): void
    {
        $staffId = $this->createStaff('Eli', 'Santos');
        $vendorId = $this->createVendor($staffId);
        $confirmedConflictStallId = $this->createStall($staffId, 'D-11');
        $pendingReservationConflictStallId = $this->createStall($staffId, 'D-12');
        $pendingRequestConflictStallId = $this->createStall($staffId, 'D-13');
        $openEndedReservationConflictStallId = $this->createStall($staffId, 'D-14');
        $openEndedRequestConflictStallId = $this->createStall($staffId, 'D-15');
        $requestDates = [
            'reservation_date' => '2019-12-01',
            'start_date' => '2020-02-01',
            'end_date' => '2020-03-01',
        ];

        $this->createExistingReservation(
            $vendorId,
            $staffId,
            $confirmedConflictStallId,
            'Confirmed',
            '2020-01-01',
            '2020-02-01'
        );
        $confirmedConflictRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $confirmedConflictStallId,
            'Pending',
            null,
            $requestDates
        );

        $this->createExistingReservation(
            $vendorId,
            $staffId,
            $pendingReservationConflictStallId,
            'Pending',
            '2020-01-01',
            '2020-02-01'
        );
        $pendingReservationConflictRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $pendingReservationConflictStallId,
            'Pending',
            null,
            $requestDates
        );

        $this->createRequest(
            $staffId,
            $vendorId,
            $pendingRequestConflictStallId,
            'Pending',
            null,
            [
                'reservation_date' => '2019-12-01',
                'start_date' => '2020-01-01',
                'end_date' => '2020-02-01',
            ]
        );
        $secondRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $pendingRequestConflictStallId,
            'Pending',
            null,
            $requestDates
        );

        $this->createExistingReservation(
            $vendorId,
            $staffId,
            $openEndedReservationConflictStallId,
            'Confirmed',
            '2020-01-01',
            null
        );
        $openEndedReservationConflictRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $openEndedReservationConflictStallId,
            'Pending',
            null,
            $requestDates
        );

        $this->createExistingReservation(
            $vendorId,
            $staffId,
            $openEndedRequestConflictStallId,
            'Confirmed',
            '2022-02-01',
            '2022-03-01'
        );
        $openEndedRequestConflictRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $openEndedRequestConflictStallId,
            'Pending',
            null,
            [
                'reservation_date' => '2021-12-01',
                'start_date' => '2022-01-01',
                'end_date' => null,
            ]
        );

        $this->postApprovalAndAssertBlocked($confirmedConflictRequestId);
        $this->postApprovalAndAssertBlocked($pendingReservationConflictRequestId);
        $this->postApprovalAndAssertBlocked($secondRequestId);
        $this->postApprovalAndAssertBlocked($openEndedReservationConflictRequestId);
        $this->postApprovalAndAssertBlocked($openEndedRequestConflictRequestId);
        $this->assertSame(4, DB::table('reservation')->count());
    }

    public function test_approval_enforces_vendor_stall_limit_and_rejects_open_ended_requests(): void
    {
        $staffId = $this->createStaff('Sol', 'Cruz');
        $vendorId = $this->createVendor($staffId);
        $existingStallId = $this->createStall($staffId, 'E-01');
        $secondStallId = $this->createStall($staffId, 'E-02');
        $thirdStallId = $this->createStall($staffId, 'E-03');
        $existingReservationId = $this->createExistingReservation(
            $vendorId,
            $staffId,
            $existingStallId,
            'Confirmed',
            '2020-01-01',
            '2020-03-01'
        );
        $overLimitRequestId = $this->createRequest($staffId, $vendorId, $secondStallId, 'Pending', null, [
            'reservation_date' => '2019-12-01',
            'start_date' => '2020-01-15',
            'end_date' => '2020-02-15',
            'stall_ids' => [$secondStallId, $thirdStallId],
        ]);

        $this->postApprovalAndAssertBlocked($overLimitRequestId);
        $this->assertSame(1, DB::table('reservation')->count());
        DB::table('reservation_requests')
            ->where('request_id', $overLimitRequestId)
            ->update(['request_status' => 'Rejected']);
        DB::table('reservation')
            ->where('reservation_id', $existingReservationId)
            ->update(['reservation_status' => 'Cancelled']);

        $pendingRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $existingStallId,
            'Pending',
            null,
            [
                'reservation_date' => '2019-12-01',
                'start_date' => '2020-01-15',
                'end_date' => '2020-02-15',
            ]
        );
        $pendingLimitRequestId = $this->createRequest($staffId, $vendorId, $secondStallId, 'Pending', null, [
            'reservation_date' => '2019-12-01',
            'start_date' => '2020-01-15',
            'end_date' => '2020-02-15',
            'stall_ids' => [$secondStallId, $thirdStallId],
        ]);
        $this->postApprovalAndAssertBlocked($pendingLimitRequestId);
        DB::table('reservation_requests')
            ->whereIn('request_id', [$pendingLimitRequestId, $pendingRequestId])
            ->update(['request_status' => 'Rejected']);

        $historicalRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $secondStallId,
            'Pending',
            null,
            [
                'reservation_date' => '2019-12-01',
                'start_date' => '2020-01-15',
                'end_date' => '2021-01-15',
            ]
        );
        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $historicalRequestId))
            ->assertSessionHas('success');

        $openEndedRequestId = $this->createRequest(
            $staffId,
            $vendorId,
            $thirdStallId,
            'Pending',
            null,
            [
                'reservation_date' => '2029-12-01',
                'start_date' => '2030-01-01',
                'end_date' => null,
            ]
        );
        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $openEndedRequestId))
            ->assertSessionHasErrors('end_date');

        $historicalReservation = DB::table('reservation')
            ->where('reservation_id', DB::table('reservation_requests')->where('request_id', $historicalRequestId)->value('reservation_id'))
            ->first();
        $this->assertSame('2020-01-15', substr($historicalReservation->start_date, 0, 10));
        $this->assertSame('2021-01-15', substr($historicalReservation->end_date, 0, 10));
        $this->assertSame(12, (int) $historicalReservation->rental_months);

        $openEndedRequest = DB::table('reservation_requests')
            ->where('request_id', $openEndedRequestId)
            ->first();
        $this->assertSame('Pending', $openEndedRequest->request_status);
        $this->assertNull($openEndedRequest->reservation_id);
        $this->assertSame(2, DB::table('reservation')->count());
    }

    public function test_failed_reservation_persistence_rolls_back_the_approval_transaction(): void
    {
        $staffId = $this->createStaff('Tia', 'Smith');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'F-02');
        $requestId = $this->createRequest($staffId, $vendorId, $stallId);

        ReservationRequest::updating(function (): void {
            throw new \RuntimeException('Simulated request review persistence failure.');
        });

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertServerError();

        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(0, DB::table('reservation_stall')->count());
        $this->assertSame(0, DB::table('payment')->count());
        $this->assertSame('Available', DB::table('stall')->where('stall_id', $stallId)->value('stall_status'));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'reservation_request_approved')->count());
        $this->assertSame(0, MarketStaff::query()->findOrFail($staffId)->notifications()->count());
        $this->assertSame(0, Vendor::query()->findOrFail($vendorId)->notifications()->count());
        $requestRecord = DB::table('reservation_requests')->where('request_id', $requestId)->first();
        $this->assertSame('Pending', $requestRecord->request_status);
        $this->assertNull($requestRecord->reservation_id);
        $this->assertNull($requestRecord->reviewer_admin_id);
    }

    private function postApprovalAndAssertBlocked(int $requestId): void
    {
        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertSessionHasErrors();
    }

    private function asAdmin()
    {
        return $this->withSession(['admin_id' => 1]);
    }

    private function endorseAndApproveCurrentRentalSummary(int $reservationId): void
    {
        $staffIds = DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->whereNotNull('responsible_staff_id')
            ->distinct()
            ->orderBy('responsible_staff_id')
            ->pluck('responsible_staff_id');

        foreach ($staffIds as $staffId) {
            $this->withSession(['market_staff_id' => (int) $staffId])
                ->post(route('market-staff.stall-verifications.summary.endorse', $reservationId), [
                    'remarks' => 'Reviewed for contract finalization.',
                ])
                ->assertRedirect();
        }

        $this->asAdmin()
            ->post(route('admin.reservations.rental-summary.approve', $reservationId), [
                'remarks' => 'Approved for contract finalization.',
            ])
            ->assertRedirect();
    }

    private function createStaff(string $firstName, string $lastName, string $status = 'Active'): int
    {
        return DB::table('market_staff')->insertGetId([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'username' => strtolower($firstName.$lastName),
            'password_hash' => 'PRIVATE_STAFF_HASH',
            'status' => $status,
        ]);
    }

    private function createVendor(
        int $staffId,
        string $firstName = 'Mina',
        string $lastName = 'Seller',
        string $status = 'Active',
        bool $verified = true
    ): int {
        $vendorId = DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'business_name' => 'Common Vendor',
            'business_type' => 'Retail',
            'contact_number' => '09123456789',
            'email' => 'vendor@example.test',
            'address' => 'Market address',
            'status' => $status,
            'access_code' => 'PRIVATE_VENDOR_CODE_'.DB::table('vendor')->count(),
        ]);

        if ($verified) {
            $this->createVendorDocument((int) $vendorId);
        }

        return (int) $vendorId;
    }

    private function createVendorDocument(int $vendorId, string $status = 'Verified'): int
    {
        Storage::disk('local')->put('documents/business-permit.pdf', '%PDF-test');

        return DB::table('vendor_document')->insertGetId([
            'vendor_id' => $vendorId,
            'document_type' => 'Business Permit',
            'quantity_required' => 1,
            'quantity_submitted' => 1,
            'file_path' => 'documents/business-permit.pdf',
            'verification_status' => $status,
        ]);
    }

    private function createStall(
        int $staffId,
        string $stallNumber,
        float $rentalPrice = 1500
    ): int {
        return DB::table('stall')->insertGetId([
            'staff_id' => $staffId,
            'stall_number' => $stallNumber,
            'map_id' => sprintf('GF-BLOCK-01-STALL-%02d', DB::table('stall')->count() + 1),
            'stall_type' => 'Retail',
            'stall_location' => 'Ground Floor',
            'rental_price' => $rentalPrice,
            'stall_status' => 'Available',
            'is_archived' => false,
        ]);
    }

    private function createRequest(
        ?int $staffId,
        int $vendorId,
        int $stallId,
        string $status = 'Pending',
        ?string $submittedAt = null,
        array $overrides = []
    ): int {
        $stallIds = $overrides['stall_ids'] ?? [$stallId];
        unset($overrides['stall_ids']);

        $requestSource = $overrides['request_source'] ?? 'staff';
        if (
            $requestSource === ReservationRequest::SOURCE_VENDOR
            && ! array_key_exists('staff_id', $overrides)
        ) {
            $staffId = (int) DB::table('stall')
                ->where('stall_id', $stallIds[0])
                ->value('staff_id');
        }

        $requestData = [
            'staff_id' => $staffId,
            'request_source' => $requestSource,
            'vendor_id' => $vendorId,
            'reservation_date' => '2026-12-01',
            'start_date' => '2027-01-01',
            'end_date' => '2028-01-01',
            'requested_remarks' => 'Standard reservation request.',
            'request_status' => $status,
            'reviewer_admin_id' => null,
            'review_remarks' => null,
            'submitted_at' => $submittedAt ?? now()->toDateTimeString(),
            'reviewed_at' => null,
            'reservation_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $requestData = array_merge($requestData, $overrides);
        if ($submittedAt !== null) {
            $requestData['submitted_at'] = $submittedAt;
        }

        $requestId = DB::table('reservation_requests')->insertGetId($requestData);

        foreach ($stallIds as $requestedStallId) {
            DB::table('reservation_request_stall')->insert([
                'request_id' => $requestId,
                'stall_id' => $requestedStallId,
                'responsible_staff_id' => DB::table('stall')
                    ->where('stall_id', $requestedStallId)
                    ->value('staff_id'),
                'start_date' => $requestData['start_date'],
                'end_date' => $requestData['end_date'],
                'rental_months' => 12,
                'rental_amount' => 18000,
            ]);
        }

        return (int) $requestId;
    }

    private function createExistingReservation(
        int $vendorId,
        int $staffId,
        int $stallId,
        string $status,
        string $startDate,
        ?string $endDate
    ): int {
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'admin_id' => 1,
            'reservation_date' => $startDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'rental_months' => 1,
            'total_amount' => 1500,
            'reservation_status' => $status,
            'remarks' => null,
        ]);

        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => (int) DB::table('stall')
                ->where('stall_id', $stallId)
                ->value('staff_id'),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'rental_months' => 1,
            'rental_amount' => 1500,
        ]);

        return (int) $reservationId;
    }

    private function createCrossStaffReservation(): array
    {
        $staffA = $this->createStaff('Ari', 'First');
        $staffB = $this->createStaff('Bea', 'Second');
        $vendorId = $this->createVendor($staffA);
        $stallA = $this->createStall($staffA, 'A-VER-01');
        $stallB = $this->createStall($staffB, 'B-VER-02');
        $requestId = $this->createRequest(
            null,
            $vendorId,
            $stallA,
            overrides: [
                'request_source' => ReservationRequest::SOURCE_VENDOR,
                'stall_ids' => [$stallA, $stallB],
            ]
        );

        $this->asAdmin()
            ->post(route('admin.reservation-requests.approve', $requestId))
            ->assertRedirect(route('admin.reservation-requests.show', $requestId))
            ->assertSessionHas('success');

        return [
            (int) DB::table('reservation')->value('reservation_id'),
            $staffA,
            $staffB,
            $stallA,
            $stallB,
        ];
    }

    private function setStallVerification(
        int $reservationId,
        int $stallId,
        int $staffId,
        string $status,
        ?string $remarks
    ): void {
        $staff = DB::table('market_staff')->where('staff_id', $staffId)->first();
        DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallId)
            ->update([
                'staff_verification_status' => $status,
                'staff_verified_by_id' => $staffId,
                'staff_verified_by_name' => trim($staff->first_name.' '.$staff->last_name),
                'staff_verified_at' => now()->toDateTimeString(),
                'staff_verification_remarks' => $remarks,
            ]);
    }

    private function markStallVerificationsVerified(int $reservationId): void
    {
        $assignments = DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->get(['stall_id', 'responsible_staff_id']);

        foreach ($assignments as $assignment) {
            $this->setStallVerification(
                $reservationId,
                (int) $assignment->stall_id,
                (int) $assignment->responsible_staff_id,
                'Verified',
                'Verified for contract finalization.'
            );
        }
    }
}
