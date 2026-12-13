<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MarketStaffReservationOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['vendor_documents.required' => ['Business Permit']]);
        Storage::fake('local');

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('status', 20)->default('Active');
            $table->string('username', 50)->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->boolean('activation_required')->default(false);
        });

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50);
            $table->string('password_hash', 255);
            $table->boolean('is_active')->default(true);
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
        });

        Schema::create('vendor_document', function (Blueprint $table): void {
            $table->increments('document_id');
            $table->integer('vendor_id');
            $table->string('document_type', 100);
            $table->integer('quantity_required')->default(1);
            $table->integer('quantity_submitted')->default(0);
            $table->text('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('verification_status', 20)->default('Pending');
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
            $table->string('stall_status', 30)->nullable()->default('Available');
            $table->boolean('is_archived')->default(false);
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id');
            $table->integer('admin_id')->nullable();
            $table->date('reservation_date')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->string('reservation_status', 30)->default('Pending');
            $table->string('contract_finalization_status', 60)->nullable();
            $table->timestamp('requirements_submitted_at')->nullable();
            $table->string('contract_finalized_by_type', 30)->nullable();
            $table->unsignedInteger('contract_finalized_by_id')->nullable();
            $table->string('contract_finalized_by_name', 150)->nullable();
            $table->timestamp('contract_finalized_at')->nullable();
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
            $table->timestamp('submitted_at')->useCurrent();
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

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->decimal('amount', 10, 2);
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

        $notificationMigration = require database_path(
            'migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationMigration->up();
    }

    protected function tearDown(): void
    {
        foreach ([
            'notifications',
            'audit_logs',
            'payment',
            'reservation_request_stall',
            'reservation_requests',
            'rental_contract_requirements',
            'reservation_stall',
            'reservation',
            'stall',
            'vendor_document',
            'vendor',
            'administrator',
            'market_staff',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_market_staff_cannot_access_creation_or_submit_reservation_requests(): void
    {
        $staffId = $this->createStaff();
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'A-01', 'Available');

        $this->withSession(['market_staff_id' => $staffId])
            ->get('/market-staff/reservations/create')
            ->assertNotFound();

        $this->withSession(['market_staff_id' => $staffId])
            ->post('/market-staff/reservations', [
                'vendor_id' => $vendorId,
                'stall_ids' => [$stallId],
                'reservation_date' => '2050-01-01',
                'start_date' => '2050-01-10',
                'end_date' => '2050-02-11',
            ])
            ->assertStatus(405);

        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_history_is_staff_scoped_and_searches_request_id_vendor_and_stall(): void
    {
        $staffId = $this->createStaff();
        $otherStaffId = $this->createStaff('Other');
        $vendorId = $this->createVendor($staffId, name: 'Mina');
        $otherVendorId = $this->createVendor($otherStaffId, name: 'Hidden Merchant');
        $firstStallId = $this->createStall($staffId, 'A-81', 'Available');
        $secondStallId = $this->createStall($staffId, 'A-82', 'Available');
        $otherStallId = $this->createStall($otherStaffId, 'X-99', 'Available');

        $pendingRequestId = $this->createRequestRecord(
            $staffId,
            $vendorId,
            $firstStallId,
            'Pending'
        );
        $rejectedRequestId = $this->createRequestRecord(
            $staffId,
            $vendorId,
            $secondStallId,
            'Rejected'
        );
        $this->createRequestRecord(
            $otherStaffId,
            $otherVendorId,
            $otherStallId,
            'Pending'
        );

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.index'))
            ->assertOk()
            ->assertSeeText("#{$pendingRequestId}")
            ->assertSeeText("#{$rejectedRequestId}")
            ->assertDontSeeText('Submit reservation request')
            ->assertDontSeeText('Hidden Merchant')
            ->assertDontSeeText('X-99');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.index', ['q' => (string) $pendingRequestId]))
            ->assertOk()
            ->assertSeeText("#{$pendingRequestId}")
            ->assertDontSeeText("#{$rejectedRequestId}");

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.index', ['q' => 'Mina']))
            ->assertOk()
            ->assertSeeText("#{$pendingRequestId}")
            ->assertSeeText("#{$rejectedRequestId}")
            ->assertDontSeeText('Hidden Merchant');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.index', ['q' => 'A-81']))
            ->assertOk()
            ->assertSeeText("#{$pendingRequestId}")
            ->assertDontSeeText("#{$rejectedRequestId}");

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.index', ['status' => 'Rejected']))
            ->assertOk()
            ->assertSeeText("#{$rejectedRequestId}")
            ->assertDontSeeText("#{$pendingRequestId}");

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.show', $this->createRequestRecord(
                $otherStaffId,
                $otherVendorId,
                $otherStallId
            )))
            ->assertNotFound();
    }

    public function test_history_paginates_and_preserves_search_and_status_filters(): void
    {
        $staffId = $this->createStaff();
        $vendorId = $this->createVendor($staffId, name: 'Batch Vendor');
        $stallId = $this->createStall($staffId, 'B-10', 'Available');

        for ($index = 0; $index < 13; $index++) {
            $this->createRequestRecord($staffId, $vendorId, $stallId);
        }

        $response = $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.index', [
                'q' => 'Batch',
                'status' => 'Pending',
            ]))
            ->assertOk()
            ->assertViewHas('reservationRequests', fn ($requests): bool => $requests->total() === 13
                && $requests->count() === 12);

        $this->assertStringContainsString('page=2', $response->getContent());
        $this->assertStringContainsString('q=Batch', $response->getContent());
        $this->assertStringContainsString('status=Pending', $response->getContent());

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.index', [
                'q' => 'Batch',
                'status' => 'Pending',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('reservationRequests', fn ($requests): bool => $requests->total() === 13
                && $requests->count() === 1);
    }

    public function test_details_show_saved_request_review_and_reservation_without_credentials(): void
    {
        $staffId = $this->createStaff();
        $otherStaffId = $this->createStaff('Other');
        $vendorId = $this->createVendor($staffId, name: 'Detail Vendor');
        $otherVendorId = $this->createVendor($otherStaffId, name: 'Private Vendor');
        $stallId = $this->createStall($staffId, 'C-14', 'Available');
        $otherStallId = $this->createStall($otherStaffId, 'Z-91', 'Available');
        $adminId = (int) DB::table('administrator')->insertGetId([
            'first_name' => 'Morgan',
            'last_name' => 'Reviewer',
            'username' => 'reviewer',
            'password_hash' => 'private-admin-password-hash',
            'is_active' => true,
        ]);
        $reservationId = (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'admin_id' => $adminId,
            'reservation_date' => '2050-01-01',
            'start_date' => '2050-01-10',
            'end_date' => '2050-02-11',
            'total_amount' => 2400,
            'reservation_status' => 'Confirmed',
        ]);
        $requestId = $this->createRequestRecord(
            $staffId,
            $vendorId,
            $stallId,
            'Approved',
            [
                'reservation_id' => $reservationId,
                'reviewer_admin_id' => $adminId,
                'review_remarks' => 'Approved after review.',
                'reviewed_at' => '2050-01-05 10:30:00',
                'requested_remarks' => 'Please allow early setup.',
                'rental_months' => 2,
                'rental_amount' => 2400,
            ]
        );
        $otherRequestId = $this->createRequestRecord(
            $otherStaffId,
            $otherVendorId,
            $otherStallId
        );
        $accessCode = DB::table('vendor')
            ->where('vendor_id', $vendorId)
            ->value('access_code');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.show', $requestId))
            ->assertOk()
            ->assertSeeText('Detail Vendor Merchant')
            ->assertSeeText('Detail Vendor Business')
            ->assertSeeText('09171234567')
            ->assertSeeText('vendor@example.test')
            ->assertSeeText('Calapan City')
            ->assertSeeText('C-14')
            ->assertSeeText('2')
            ->assertSeeText('₱2,400.00')
            ->assertSeeText('Please allow early setup.')
            ->assertSeeText('Approved after review.')
            ->assertSeeText('Morgan Reviewer')
            ->assertSeeText('RES-'.(1000 + $reservationId))
            ->assertDontSeeText('Submit another request')
            ->assertDontSeeText($accessCode)
            ->assertDontSeeText('private-admin-password-hash')
            ->assertDontSeeText('Private Vendor')
            ->assertDontSeeText('Z-91');

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.reservations.show', $otherRequestId))
            ->assertNotFound();
    }

    public function test_stall_verification_queue_and_details_are_scoped_to_responsible_staff(): void
    {
        $staffA = $this->createStaff('Ari');
        $staffB = $this->createStaff('Bea');
        $vendorId = $this->createVendor($staffA);
        $stallA1 = $this->createStall($staffA, 'A-101', 'Available');
        $stallA2 = $this->createStall($staffA, 'A-103', 'Available');
        $stallB = $this->createStall($staffB, 'B-102', 'Available');
        $reservationId = $this->createVerificationReservation(
            $vendorId,
            $staffA,
            [
                [$stallA1, $staffA],
                [$stallB, $staffB],
                [$stallA2, $staffA],
            ]
        );

        $this->withSession(['market_staff_id' => $staffA])
            ->get(route('market-staff.stall-verifications.index'))
            ->assertOk()
            ->assertSeeText('A-101')
            ->assertSeeText('A-103')
            ->assertDontSeeText('B-102')
            ->assertSeeText('Pending');

        $this->withSession(['market_staff_id' => $staffB])
            ->get(route('market-staff.stall-verifications.index'))
            ->assertOk()
            ->assertSeeText('B-102')
            ->assertDontSeeText('A-101')
            ->assertDontSeeText('A-103');

        $this->withSession(['market_staff_id' => $staffA])
            ->get(route('market-staff.stall-verifications.show', [$reservationId, $stallB]))
            ->assertNotFound();

        $this->withSession(['market_staff_id' => $staffB])
            ->patch(route('market-staff.stall-verifications.update', [$reservationId, $stallA1]), [
                'status' => 'Verified',
            ])
            ->assertNotFound();

        $this->assertSame(
            'Pending',
            DB::table('reservation_stall')
                ->where('reservation_id', $reservationId)
                ->where('stall_id', $stallA1)
                ->value('staff_verification_status')
        );

        $this->withSession(['market_staff_id' => $staffA])
            ->patch(route('market-staff.stall-verifications.update', [$reservationId, $stallA2]), [
                'status' => 'Verified',
                'remarks' => 'Assigned stall inspected.',
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallA2,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $staffA,
            'staff_verified_by_name' => 'Staff Ari',
            'staff_verification_remarks' => 'Assigned stall inspected.',
        ]);

        $this->withSession(['market_staff_id' => null])
            ->get(route('market-staff.stall-verifications.index'))
            ->assertRedirect(route('market-staff.login'));
    }

    public function test_rejected_stall_requires_remarks_and_can_be_resubmitted_by_its_responsible_staff(): void
    {
        $staffId = $this->createStaff('Verifier');
        $vendorId = $this->createVendor($staffId);
        $stallId = $this->createStall($staffId, 'R-201', 'Available');
        $reservationId = $this->createVerificationReservation(
            $vendorId,
            $staffId,
            [[$stallId, $staffId]]
        );
        $url = route('market-staff.stall-verifications.update', [$reservationId, $stallId]);

        $this->withSession(['market_staff_id' => $staffId])
            ->patch($url, ['status' => 'Rejected', 'remarks' => '   '])
            ->assertSessionHasErrors('remarks');

        $this->assertSame(
            'Pending',
            DB::table('reservation_stall')
                ->where('reservation_id', $reservationId)
                ->where('stall_id', $stallId)
                ->value('staff_verification_status')
        );

        $this->withSession(['market_staff_id' => $staffId])
            ->patch($url, [
                'status' => 'Rejected',
                'remarks' => 'Stall needs a corrected safety inspection.',
            ])
            ->assertRedirect(route('market-staff.stall-verifications.show', [$reservationId, $stallId]))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $staffId,
            'staff_verification_status' => 'Rejected',
            'staff_verified_by_id' => $staffId,
            'staff_verified_by_name' => 'Staff Verifier',
            'staff_verification_remarks' => 'Stall needs a corrected safety inspection.',
        ]);
        $this->assertNotNull(DB::table('reservation_stall')
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallId)
            ->value('staff_verified_at'));

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.stall-verifications.show', [$reservationId, $stallId]))
            ->assertOk()
            ->assertSeeText('Rejected')
            ->assertSeeText('Stall needs a corrected safety inspection.');

        $this->withSession(['market_staff_id' => $staffId])
            ->patch($url, [
                'status' => 'Verified',
                'remarks' => 'Corrected and reinspected.',
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => $staffId,
            'staff_verified_by_name' => 'Staff Verifier',
            'staff_verification_remarks' => 'Corrected and reinspected.',
        ]);
        $this->assertSame(2, DB::table('audit_logs')
            ->where('action', 'reservation_stall_verification_updated')
            ->count());

        $this->withSession(['market_staff_id' => $staffId])
            ->patch($url, ['status' => 'Verified'])
            ->assertSessionHasErrors('verification');
        $this->assertSame(2, DB::table('audit_logs')
            ->where('action', 'reservation_stall_verification_updated')
            ->count());
    }

    private function createStaff(string $suffix = 'Owner'): int
    {
        return (int) DB::table('market_staff')->insertGetId([
            'first_name' => 'Staff',
            'last_name' => $suffix,
            'status' => 'Active',
            'username' => strtolower($suffix),
            'must_change_password' => false,
        ]);
    }

    private function createVendor(
        int $staffId,
        string $status = 'Active',
        bool $verified = true,
        string $name = 'Market Vendor'
    ): int {
        $vendorId = (int) DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => $name,
            'last_name' => 'Merchant',
            'business_name' => $name.' Business',
            'business_type' => 'Retail',
            'contact_number' => '09171234567',
            'email' => 'vendor@example.test',
            'address' => 'Calapan City',
            'status' => $status,
            'access_code' => bin2hex(random_bytes(8)),
        ]);

        if ($verified) {
            Storage::disk('local')->put('documents/permit.pdf', '%PDF-test');
            DB::table('vendor_document')->insert([
                'vendor_id' => $vendorId,
                'document_type' => 'Business Permit',
                'quantity_required' => 1,
                'quantity_submitted' => 1,
                'file_path' => 'documents/permit.pdf',
                'verification_status' => 'Verified',
            ]);
        }

        return $vendorId;
    }

    private function createStall(
        int $staffId,
        string $stallNumber,
        string $status,
        bool $archived = false,
        float $price = 1000
    ): int {
        return (int) DB::table('stall')->insertGetId([
            'staff_id' => $staffId,
            'stall_number' => $stallNumber,
            'map_id' => sprintf('GF-BLOCK-01-STALL-%02d', DB::table('stall')->count() + 1),
            'stall_type' => 'Retail',
            'stall_location' => 'Ground Floor',
            'rental_price' => $price,
            'stall_status' => $status,
            'is_archived' => $archived,
        ]);
    }

    private function createVerificationReservation(
        int $vendorId,
        int $coordinatorStaffId,
        array $stallAssignments
    ): int {
        $reservationId = (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $coordinatorStaffId,
            'reservation_date' => '2026-12-01',
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-01',
            'total_amount' => count($stallAssignments) * 2000,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => 'Awaiting Office Finalization',
        ]);

        foreach ($stallAssignments as [$stallId, $staffId]) {
            DB::table('reservation_stall')->insert([
                'reservation_id' => $reservationId,
                'stall_id' => $stallId,
                'responsible_staff_id' => $staffId,
                'staff_verification_status' => 'Pending',
                'start_date' => '2027-01-01',
                'end_date' => '2027-03-01',
                'rental_months' => 2,
                'monthly_rental_rate' => 1000,
                'rental_amount' => 2000,
            ]);
        }

        return $reservationId;
    }

    private function createRequestRecord(
        int $staffId,
        int $vendorId,
        int $stallId,
        string $status = 'Pending',
        array $options = []
    ): int {
        $startDate = $options['start_date'] ?? '2050-01-10';
        $endDate = array_key_exists('end_date', $options)
            ? $options['end_date']
            : '2050-02-11';

        $requestId = (int) DB::table('reservation_requests')->insertGetId([
            'staff_id' => $staffId,
            'vendor_id' => $vendorId,
            'reservation_date' => $options['reservation_date'] ?? '2050-01-01',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'requested_remarks' => $options['requested_remarks'] ?? null,
            'request_status' => $status,
            'reviewer_admin_id' => $options['reviewer_admin_id'] ?? null,
            'review_remarks' => $options['review_remarks'] ?? null,
            'submitted_at' => $options['submitted_at'] ?? '2050-01-01 09:00:00',
            'reviewed_at' => $options['reviewed_at'] ?? null,
            'reservation_id' => $options['reservation_id'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => $staffId,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'rental_months' => $options['rental_months'] ?? 1,
            'rental_amount' => $options['rental_amount'] ?? 1000,
        ]);

        return $requestId;
    }

}
