<?php

namespace Tests\Feature;

use App\Mail\AdminEventNotificationMail;
use App\Mail\VendorSelfRegistrationApprovedMail;
use App\Mail\VendorSelfRegistrationRejectedMail;
use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\VendorApprovalRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketStaffVendorRequestsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['vendor_documents.required' => ['Business Permit']]);
        config(['mail.from.name' => 'StallSpace System']);

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name', 50);
            $table->string('middle_name', 50)->nullable();
            $table->string('last_name', 50);
            $table->string('email', 100)->nullable()->unique();
            $table->string('contact_number', 11)->nullable();
            $table->string('status', 20)->default('Active');
            $table->timestamp('created_at')->nullable();
            $table->string('username', 50)->nullable()->unique();
            $table->string('password_hash', 255)->nullable();
            $table->boolean('must_change_password')->default(false);
        });

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('first_name', 50);
            $table->string('middle_name', 50)->nullable();
            $table->string('last_name', 50);
            $table->string('business_name', 150);
            $table->string('business_type', 100)->nullable();
            $table->string('contact_number', 20)->unique();
            $table->string('email', 100)->nullable();
            $table->string('address', 255);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('access_code', 255)->unique();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        $accountMigration = require database_path(
            'migrations/2026_12_08_181100_create_vendor_accounts_table.php'
        );
        $accountMigration->up();
        $nullablePasswordMigration = require database_path(
            'migrations/2026_12_09_090100_make_vendor_account_password_hash_nullable.php'
        );
        $nullablePasswordMigration->up();

        $migration = require database_path(
            'migrations/2026_12_08_142000_create_vendor_approval_requests_table.php'
        );
        $migration->up();

        Schema::create('vendor_document', function (Blueprint $table): void {
            $table->increments('document_id');
            $table->integer('vendor_id');
            $table->string('document_type', 100);
            $table->integer('quantity_required')->default(1);
            $table->integer('quantity_submitted')->default(0);
            $table->text('file_path')->nullable();
            $table->string('document_status', 20)->nullable();
            $table->string('verification_status', 20)->default('Pending');
            $table->text('verification_remarks')->nullable();
            $table->date('submission_date')->nullable();
            $table->timestamp('verified_at')->nullable();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->date('reservation_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->string('reservation_status', 30)->default('Pending');
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->integer('staff_id')->nullable();
            $table->string('stall_number', 20);
            $table->string('stall_type', 50)->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->integer('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->increments('request_id');
            $table->integer('vendor_id')->nullable();
            $table->string('request_source', 20)->default('staff');
            $table->string('request_status', 30)->default('Pending');
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->string('payment_type', 30)->nullable();
            $table->decimal('amount', 10, 2);
            $table->date('payment_date')->nullable();
            $table->string('payment_status', 30)->default('Recorded');
            $table->string('official_receipt_no', 50)->nullable();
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

        $this->createStaff('Active', 'submitter');
        DB::table('administrator')->insert([
            'first_name' => 'Morgan',
            'last_name' => 'Administrator',
            'username' => 'market-admin',
            'password_hash' => 'not-a-real-password',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'notifications',
            'audit_logs',
            'payment',
            'reservation_stall',
            'stall',
            'reservation',
            'reservation_requests',
            'vendor_document',
            'vendor_approval_requests',
            'vendor_accounts',
            'vendor',
            'administrator',
            'market_staff',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_staff_vendor_directory_is_scoped_searchable_and_filterable(): void
    {
        $staffId = 1;
        $otherStaffId = $this->createStaff('Other', 'other');
        $matchId = $this->createVendor($staffId, [
            'first_name' => 'Mina',
            'business_name' => 'Fresh Herbs',
            'status' => 'Active',
        ]);
        $this->createVendor($staffId, [
            'first_name' => 'Noah',
            'business_name' => 'Grain House',
            'status' => 'Pending',
        ]);
        $this->createVendor($otherStaffId, [
            'first_name' => 'Private',
            'business_name' => 'Hidden Business',
            'status' => 'Active',
        ]);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.vendors.index', ['q' => 'Fresh']))
            ->assertOk()
            ->assertSeeText('Fresh Herbs')
            ->assertDontSeeText('Grain House')
            ->assertDontSeeText('Hidden Business')
            ->assertSee(route('market-staff.vendors.show', $matchId), false);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.vendors.index', ['status' => 'Pending']))
            ->assertOk()
            ->assertSeeText('Grain House')
            ->assertDontSeeText('Fresh Herbs')
            ->assertDontSeeText('Hidden Business');
    }

    public function test_staff_cannot_view_another_staffs_vendor_or_request(): void
    {
        $staffId = 1;
        $otherStaffId = $this->createStaff('Other', 'other');
        $vendorId = $this->createVendor($otherStaffId);
        $requestId = DB::table('vendor_approval_requests')->insertGetId([
            'request_type' => 'registration',
            'staff_id' => $otherStaffId,
            'submitted_data' => json_encode($this->vendorData('Hidden')),
            'status' => 'Pending',
            'submitted_at' => now(),
        ]);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.vendors.show', $vendorId))
            ->assertNotFound();

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.requests.show', $requestId))
            ->assertNotFound();
    }

    public function test_staff_registration_update_and_vendor_detail_pages_render_safely(): void
    {
        $staffId = 1;
        $vendorId = $this->createVendor($staffId, [
            'access_code' => '654321',
            'business_type' => 'Legacy Market Trade',
        ]);

        $registrationPage = $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.vendors.create'))
            ->assertOk()
            ->assertSeeText('Submit vendor registration');

        $updatePage = $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.vendors.update-request.edit', $vendorId))
            ->assertOk()
            ->assertSeeText('Request vendor information update')
            ->assertSee('value="Existing Business"', false)
            ->assertSee('value="Legacy Market Trade" selected', false)
            ->assertSeeText('Legacy Market Trade (legacy)');

        foreach ([$registrationPage, $updatePage] as $response) {
            $response->assertSee('id="business_type"', false)
                ->assertSee('name="business_type"', false);

            foreach (config('vendor.business_types') as $businessType) {
                $response->assertSee('value="'.e($businessType).'"', false);
            }
        }

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.vendors.show', $vendorId))
            ->assertOk()
            ->assertSeeText('Existing Business')
            ->assertSeeText('Business Permit')
            ->assertDontSee('654321')
            ->assertDontSee('password_hash');
    }

    public function test_vendor_detail_financial_history_requires_stall_responsibility(): void
    {
        $staffId = 1;
        $otherStaffId = $this->createStaff('Other', 'staff');
        $vendorId = $this->createVendor($staffId, [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'business_name' => 'Maria Business',
        ]);
        $assignedStallId = (int) DB::table('stall')->insertGetId([
            'staff_id' => $staffId,
            'stall_number' => 'A-01',
            'stall_type' => 'Dry Goods',
        ]);
        $otherStallId = (int) DB::table('stall')->insertGetId([
            'staff_id' => $otherStaffId,
            'stall_number' => 'B-01',
            'stall_type' => 'Dry Goods',
        ]);

        $assignedReservationId = (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'reservation_date' => '2026-12-01',
            'start_date' => '2026-12-01',
            'end_date' => null,
            'total_amount' => 1000,
            'reservation_status' => 'Confirmed',
        ]);
        $otherReservationId = (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'reservation_date' => '2026-12-02',
            'start_date' => '2026-12-02',
            'end_date' => null,
            'total_amount' => 2000,
            'reservation_status' => 'Confirmed',
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => $assignedReservationId,
                'stall_id' => $assignedStallId,
                'responsible_staff_id' => $staffId,
                'rental_amount' => 1000,
            ],
            [
                'reservation_id' => $otherReservationId,
                'stall_id' => $otherStallId,
                'responsible_staff_id' => $otherStaffId,
                'rental_amount' => 2000,
            ],
        ]);
        DB::table('payment')->insert([
            [
                'reservation_id' => $assignedReservationId,
                'payment_type' => 'Cash',
                'amount' => 250,
                'payment_date' => '2026-12-01',
                'payment_status' => 'Paid',
                'official_receipt_no' => 'OR-ASSIGNED',
            ],
            [
                'reservation_id' => $otherReservationId,
                'payment_type' => 'Cash',
                'amount' => 500,
                'payment_date' => '2026-12-02',
                'payment_status' => 'Paid',
                'official_receipt_no' => 'OR-OTHER-STAFF',
            ],
        ]);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.vendors.show', $vendorId))
            ->assertOk()
            ->assertSeeText('₱250.00')
            ->assertSeeText('A-01')
            ->assertDontSeeText('₱500.00')
            ->assertDontSeeText('B-01');
    }

    public function test_business_type_validation_and_review_pages_use_standardized_values(): void
    {
        $staffId = 1;

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.registration.store'), $this->vendorData('Official Type'))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $registration = DB::table('vendor_approval_requests')
            ->where('request_type', 'registration')
            ->first();
        $this->assertNotNull($registration);
        $this->assertSame(
            'Fruits & Vegetables',
            json_decode($registration->submitted_data, true)['business_type']
        );

        $snapshotBeforeReview = $registration->submitted_data;
        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.requests.show', $registration->request_id))
            ->assertOk()
            ->assertSeeText('Business type')
            ->assertSeeText('Fruits & Vegetables');

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendor-requests.show', $registration->request_id))
            ->assertOk()
            ->assertSeeText('Business type')
            ->assertSeeText('Fruits & Vegetables');

        $this->assertSame(
            $snapshotBeforeReview,
            DB::table('vendor_approval_requests')
                ->where('request_id', $registration->request_id)
                ->value('submitted_data')
        );

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.registration.store'), [
                ...$this->vendorData('Unlisted Type'),
                'business_type' => 'Unlisted Trade',
            ])
            ->assertSessionHasErrors('business_type');

        foreach ([null, ''] as $businessType) {
            $this->withSession(['market_staff_id' => $staffId])
                ->post(route('market-staff.vendor-requests.registration.store'), [
                    ...$this->vendorData('Optional Type'),
                    'business_type' => $businessType,
                ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();
        }

        $legacyVendorId = $this->createVendor($staffId, [
            'business_type' => 'Legacy Market Trade',
        ]);
        $updateData = $this->vendorData('Legacy Update');
        $updateData['business_type'] = 'Legacy Market Trade';

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.update.store', $legacyVendorId), $updateData)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $updateRequest = DB::table('vendor_approval_requests')
            ->where('vendor_id', $legacyVendorId)
            ->where('request_type', 'update')
            ->first();
        $this->assertNotNull($updateRequest);
        $this->assertArrayNotHasKey('business_type', json_decode($updateRequest->submitted_data, true));
        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $legacyVendorId,
            'business_type' => 'Legacy Market Trade',
        ]);

        $otherVendorId = $this->createVendor($staffId);
        $invalidUpdate = $this->vendorData('Invalid Update');
        $invalidUpdate['business_type'] = 'Unlisted Trade';

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.update.store', $otherVendorId), $invalidUpdate)
            ->assertSessionHasErrors('business_type');
    }

    public function test_registration_request_is_pending_and_does_not_create_a_vendor(): void
    {
        Mail::fake();
        config(['notifications.admin_email_recipients' => ['admin@example.test']]);
        $staffId = 1;
        $secondActiveAdminId = $this->createAdministrator('active-admin');
        $inactiveAdminId = $this->createAdministrator('inactive-admin', false);

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.registration.store'), [
                ...$this->vendorData('New Vendor'),
                'staff_id' => 999,
                'status' => 'Active',
                'access_code' => '123456',
                'notes' => 'not permitted',
            ])
            ->assertRedirect();

        $request = DB::table('vendor_approval_requests')->first();

        $this->assertNotNull($request);
        $this->assertSame('registration', $request->request_type);
        $this->assertSame('Pending', $request->status);
        $this->assertSame($staffId, (int) $request->staff_id);
        $this->assertSame(0, DB::table('vendor')->count());
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'market_staff',
            'actor_id' => $staffId,
            'action' => 'vendor_registration_request_submitted',
        ]);

        $submitted = json_decode($request->submitted_data, true);
        $this->assertArrayNotHasKey('status', $submitted);
        $this->assertArrayNotHasKey('staff_id', $submitted);
        $this->assertArrayNotHasKey('access_code', $submitted);
        $this->assertArrayNotHasKey('notes', $submitted);

        foreach ([1, $secondActiveAdminId] as $adminId) {
            $notification = Administrator::query()
                ->findOrFail($adminId)
                ->notifications()
                ->sole();

            $this->assertSame('vendor_request.registration.submitted', $notification->data['event_type']);
            $this->assertSame((int) $request->request_id, $notification->data['related_record_id']);
            $this->assertStringContainsString('Active Staff', $notification->data['message']);
            $this->assertStringContainsString('New Vendor', $notification->data['message']);
            $this->assertSame([
                'route' => 'admin.vendor-requests.show',
                'parameters' => ['requestId' => (int) $request->request_id],
            ], $notification->data['destination']);
        }

        $this->assertSame(
            0,
            Administrator::query()->findOrFail($inactiveAdminId)->notifications()->count()
        );
        Mail::assertSent(
            AdminEventNotificationMail::class,
            function (AdminEventNotificationMail $mail): bool {
                $this->assertTrue($mail->hasTo('admin@example.test'));
                $mail->assertHasSubject('New vendor registration request awaiting review');
                $this->assertStringContainsString('Active Staff', $mail->notificationMessage);
                $this->assertStringContainsString('New Vendor', $mail->notificationMessage);

                return true;
            }
        );

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendor-requests.index', [
                'q' => 'New Vendor',
                'type' => 'registration',
                'staff_id' => $staffId,
            ]))
            ->assertOk()
            ->assertSeeText('New Vendor');
    }

    public function test_administrator_approval_creates_a_pending_unassigned_vendor_once(): void
    {
        Mail::fake();
        $staffId = 1;
        $otherStaffId = $this->createStaff('Other', 'other');

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.registration.store'), $this->vendorData('Approve Me'))
            ->assertRedirect();

        $requestId = (int) DB::table('vendor_approval_requests')->value('request_id');
        $submittedData = json_decode(
            DB::table('vendor_approval_requests')
                ->where('request_id', $requestId)
                ->value('submitted_data'),
            true
        );

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-requests.approve', $requestId), [
                'review_remarks' => 'Information checked.',
            ])
            ->assertRedirect(route('admin.vendor-requests.show', $requestId));

        $vendor = DB::table('vendor')->first();
        $this->assertNotNull($vendor);
        $this->assertNull($vendor->staff_id);
        $this->assertSame('Pending', $vendor->status);
        $this->assertSame(64, strlen($vendor->access_code));
        $this->assertDoesNotMatchRegularExpression('/^[0-9]{6}$/', $vendor->access_code);
        $this->assertDatabaseHas('vendor_approval_requests', [
            'request_id' => $requestId,
            'status' => 'Approved',
            'reviewer_admin_id' => 1,
            'vendor_id' => $vendor->vendor_id,
            'review_remarks' => 'Information checked.',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => 1,
            'action' => 'vendor_request_approved',
        ]);

        $notification = MarketStaff::query()->findOrFail($staffId)->notifications()->sole();
        $payload = $notification->data;
        $this->assertSame('vendor_request.registration.approved', $payload['event_type']);
        $this->assertSame($requestId, $payload['related_record_id']);
        $this->assertStringContainsString(
            "Vendor #{$vendor->vendor_id}",
            $payload['display']['reference']
        );
        $this->assertStringContainsString('Pending', $payload['message']);
        $this->assertStringNotContainsString('Active', $payload['message']);
        $this->assertSame([
            'route' => 'market-staff.requests.show',
            'parameters' => ['requestId' => $requestId],
        ], $payload['destination']);
        $this->assertSame(0, MarketStaff::query()->findOrFail($otherStaffId)->notifications()->count());
        Mail::assertSent(
            VendorSelfRegistrationApprovedMail::class,
            function (VendorSelfRegistrationApprovedMail $mail) use ($submittedData): bool {
                $this->assertTrue($mail->hasTo($submittedData['email']));
                $mail->assertHasSubject('Your StallSpace vendor registration has been approved');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertStringContainsString('request a sign-in code', $mail->render());
                $this->assertStringNotContainsString('request #', strtolower($mail->render()));

                return true;
            }
        );
        Mail::assertNotSent(VendorSelfRegistrationRejectedMail::class);

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendor-requests.index'))
            ->assertOk()
            ->assertSeeText('Vendor approval requests');

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendor-requests.show', $requestId))
            ->assertOk()
            ->assertSeeText('Review history')
            ->assertSeeText('Information checked.');

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-requests.approve', $requestId))
            ->assertSessionHasErrors('request');

        $this->assertSame(1, DB::table('vendor')->count());
        $this->assertSame(1, MarketStaff::query()->findOrFail($staffId)->notifications()->count());
    }

    public function test_rejection_preserves_the_request_and_remarks_for_its_submitter(): void
    {
        Mail::fake();
        $staffId = 1;
        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.registration.store'), $this->vendorData('Reject Me'))
            ->assertRedirect();
        $requestId = (int) DB::table('vendor_approval_requests')->value('request_id');
        $submittedData = json_decode(
            DB::table('vendor_approval_requests')
                ->where('request_id', $requestId)
                ->value('submitted_data'),
            true
        );

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-requests.reject', $requestId), [
                'review_remarks' => 'Please correct the contact details.',
            ])
            ->assertRedirect(route('admin.vendor-requests.show', $requestId));

        $this->assertSame(0, DB::table('vendor')->count());
        $this->assertDatabaseHas('vendor_approval_requests', [
            'request_id' => $requestId,
            'status' => 'Rejected',
            'reviewer_admin_id' => 1,
            'review_remarks' => 'Please correct the contact details.',
        ]);

        $notification = MarketStaff::query()->findOrFail($staffId)->notifications()->sole();
        $this->assertSame('vendor_request.registration.rejected', $notification->data['event_type']);
        $this->assertSame($requestId, $notification->data['related_record_id']);
        $this->assertStringContainsString(
            'Please correct the contact details.',
            $notification->data['message']
        );
        Mail::assertSent(
            VendorSelfRegistrationRejectedMail::class,
            function (VendorSelfRegistrationRejectedMail $mail) use ($submittedData): bool {
                $this->assertTrue($mail->hasTo($submittedData['email']));
                $mail->assertHasSubject('Update on your StallSpace vendor registration');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertStringContainsString('Please correct the contact details.', $mail->render());
                $this->assertStringNotContainsString('request #', strtolower($mail->render()));

                return true;
            }
        );
        Mail::assertNotSent(VendorSelfRegistrationApprovedMail::class);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.requests.show', $requestId))
            ->assertOk()
            ->assertSeeText('Please correct the contact details.');

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-requests.reject', $requestId), [
                'review_remarks' => 'A repeated rejection.',
            ])
            ->assertSessionHasErrors('request');

        $this->assertSame(1, MarketStaff::query()->findOrFail($staffId)->notifications()->count());
    }

    public function test_update_requests_wait_for_approval_and_never_change_status_or_assignment(): void
    {
        $staffId = 1;
        $secondActiveAdminId = $this->createAdministrator('active-update-admin');
        $inactiveAdminId = $this->createAdministrator('inactive-update-admin', false);
        $otherStaffId = $this->createStaff('Other', 'other');
        $vendorId = $this->createVendor($staffId, [
            'status' => 'Active',
            'access_code' => '654321',
            'notes' => 'Administrator-only note',
        ]);
        $payload = $this->vendorData('Updated Business');
        $payload['staff_id'] = $otherStaffId;
        $payload['status'] = 'Inactive';
        $payload['access_code'] = '999999';
        $payload['notes'] = 'Injected note';

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.update.store', $vendorId), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'business_name' => 'Existing Business',
            'staff_id' => $staffId,
            'status' => 'Active',
            'access_code' => '654321',
            'notes' => 'Administrator-only note',
        ]);
        $this->assertDatabaseHas('vendor_approval_requests', [
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'request_type' => 'update',
            'status' => 'Pending',
        ]);

        $requestId = (int) DB::table('vendor_approval_requests')->value('request_id');

        foreach ([1, $secondActiveAdminId] as $adminId) {
            $notification = Administrator::query()
                ->findOrFail($adminId)
                ->notifications()
                ->sole();

            $this->assertSame('vendor_request.update.submitted', $notification->data['event_type']);
            $this->assertSame($requestId, $notification->data['related_record_id']);
            $this->assertStringContainsString('Active Staff', $notification->data['message']);
            $this->assertStringContainsString('Existing Vendor', $notification->data['message']);
            $this->assertSame([
                'route' => 'admin.vendor-requests.show',
                'parameters' => ['requestId' => $requestId],
            ], $notification->data['destination']);
        }

        $this->assertSame(
            0,
            Administrator::query()->findOrFail($inactiveAdminId)->notifications()->count()
        );

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-requests.approve', $requestId))
            ->assertRedirect(route('admin.vendor-requests.show', $requestId));

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'business_name' => 'Updated Business Co.',
            'staff_id' => $staffId,
            'status' => 'Active',
            'access_code' => '654321',
            'notes' => 'Administrator-only note',
        ]);

        $notification = MarketStaff::query()->findOrFail($staffId)->notifications()->sole();
        $this->assertSame('vendor_request.update.approved', $notification->data['event_type']);
        $this->assertSame($requestId, $notification->data['related_record_id']);
        $this->assertStringContainsString(
            "Vendor #{$vendorId}",
            $notification->data['display']['reference']
        );
    }

    public function test_profile_update_rejection_notifies_the_original_inactive_submitter_after_vendor_transfer(): void
    {
        Mail::fake();
        $staffId = 1;
        $newStaffId = $this->createStaff('New', 'owner');
        $vendorId = $this->createVendor($staffId, ['status' => 'Active']);

        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.update.store', $vendorId), $this->vendorData('Changed Business'))
            ->assertRedirect();

        $requestId = (int) DB::table('vendor_approval_requests')
            ->where('request_type', 'update')
            ->value('request_id');
        DB::table('vendor')->where('vendor_id', $vendorId)->update(['staff_id' => $newStaffId]);
        DB::table('market_staff')->where('staff_id', $staffId)->update(['status' => 'Inactive']);

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-requests.reject', $requestId), [
                'review_remarks' => 'Please confirm the submitted business details.',
            ])
            ->assertRedirect(route('admin.vendor-requests.show', $requestId));

        $originalNotification = MarketStaff::query()->findOrFail($staffId)->notifications()->sole();
        $this->assertSame('vendor_request.update.rejected', $originalNotification->data['event_type']);
        $this->assertSame($requestId, $originalNotification->data['related_record_id']);
        $this->assertSame("Request #{$requestId} | Vendor #{$vendorId}", $originalNotification->data['display']['reference']);
        $this->assertNull($originalNotification->data['destination']);
        $this->assertStringContainsString(
            'Please confirm the submitted business details.',
            $originalNotification->data['message']
        );
        $this->assertSame(0, MarketStaff::query()->findOrFail($newStaffId)->notifications()->count());
        Mail::assertNothingSent();
    }

    public function test_vendor_approval_rollback_does_not_create_a_notification(): void
    {
        $staffId = 1;
        $this->withSession(['market_staff_id' => $staffId])
            ->post(route('market-staff.vendor-requests.registration.store'), $this->vendorData('Rollback Vendor'))
            ->assertRedirect();
        $requestId = (int) DB::table('vendor_approval_requests')->value('request_id');

        VendorApprovalRequest::updating(function (): void {
            throw new \RuntimeException('Simulated vendor request persistence failure.');
        });

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-requests.approve', $requestId))
            ->assertServerError();

        $this->assertSame(0, MarketStaff::query()->findOrFail($staffId)->notifications()->count());
        $this->assertSame('Pending', DB::table('vendor_approval_requests')->where('request_id', $requestId)->value('status'));
        $this->assertSame(0, DB::table('vendor')->count());
    }

    public function test_staff_cannot_access_administrator_approval_routes(): void
    {
        $this->withSession(['market_staff_id' => 1])
            ->get(route('admin.vendor-requests.index'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_vendor_with_approval_history_cannot_be_deleted(): void
    {
        $staffId = 1;
        $vendorId = $this->createVendor($staffId);
        $requestId = DB::table('vendor_approval_requests')->insertGetId([
            'request_type' => 'update',
            'staff_id' => $staffId,
            'vendor_id' => $vendorId,
            'submitted_data' => json_encode(['business_name' => 'Requested Business']),
            'status' => 'Rejected',
            'submitted_at' => now(),
            'reviewed_at' => now(),
        ]);

        $this->withSession(['admin_id' => 1])
            ->delete(route('admin.vendors.destroy', $vendorId))
            ->assertRedirect(route('admin.vendors.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('vendor', ['vendor_id' => $vendorId]);
        $this->assertDatabaseHas('vendor_approval_requests', ['request_id' => $requestId]);
    }

    private function createStaff(
        string $firstName,
        string $username,
        string $status = 'Active'
    ): int {
        return (int) DB::table('market_staff')->insertGetId([
            'first_name' => $firstName,
            'last_name' => 'Staff',
            'status' => $status,
            'created_at' => now(),
            'username' => $username,
            'must_change_password' => false,
        ]);
    }

    private function createAdministrator(string $username, bool $isActive = true): int
    {
        return (int) DB::table('administrator')->insertGetId([
            'first_name' => 'Additional',
            'last_name' => 'Administrator',
            'username' => $username,
            'password_hash' => 'not-a-real-password',
            'is_active' => $isActive,
        ]);
    }

    private function createVendor(int $staffId, array $overrides = []): int
    {
        static $counter = 0;
        $counter++;

        return (int) DB::table('vendor')->insertGetId(array_merge([
            'staff_id' => $staffId,
            'first_name' => 'Existing',
            'middle_name' => null,
            'last_name' => 'Vendor',
            'business_name' => 'Existing Business',
            'business_type' => null,
            'contact_number' => sprintf('0928%07d', $counter),
            'email' => null,
            'address' => 'Calapan City',
            'notes' => null,
            'status' => 'Pending',
            'access_code' => sprintf('%06d', $counter),
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function vendorData(string $name): array
    {
        static $counter = 0;
        $counter++;

        return [
            'first_name' => $name,
            'middle_name' => '',
            'last_name' => 'Merchant',
            'business_name' => $name.' Co.',
            'business_type' => 'Fruits & Vegetables',
            'contact_number' => sprintf('0917%07d', $counter),
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'address' => 'Calapan City',
        ];
    }
}
