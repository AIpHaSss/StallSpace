<?php

namespace Tests\Feature;

use App\Mail\AdminEventNotificationMail;
use App\Mail\VendorLoginCodeMail;
use App\Mail\VendorSelfRegistrationApprovedMail;
use App\Mail\VendorSelfRegistrationPendingMail;
use App\Mail\VendorSelfRegistrationReceivedMail;
use App\Mail\VendorSelfRegistrationRejectedMail;
use App\Models\Administrator;
use App\Models\Vendor;
use App\Models\VendorAccount;
use App\Services\VendorAccountProvisioner;
use App\Services\VendorLoginCodeService;
use App\Support\VendorDataValidator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class VendorSelfRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['vendor_documents.required' => ['Business Permit']]);
        config(['mail.from.name' => 'StallSpace System']);
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
        ]);
        Mail::fake();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status')->default('Active');
            $table->boolean('activation_required')->default(false);
            $table->boolean('must_change_password')->default(false);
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
            $table->string('contact_number', 20)->nullable();
            $table->string('email', 100)->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('access_code', 255)->unique();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('vendor_document', function (Blueprint $table): void {
            $table->increments('document_id');
            $table->integer('vendor_id');
            $table->string('document_type', 100);
            $table->integer('quantity_required')->nullable();
            $table->integer('quantity_submitted')->nullable();
            $table->string('document_status', 30)->nullable();
            $table->string('verification_status', 30)->default('Pending');
            $table->text('verification_remarks')->nullable();
            $table->text('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->date('submission_date')->nullable();
            $table->timestamp('verified_at')->nullable();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id')->nullable();
            $table->string('reservation_status', 20)->nullable();
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->string('stall_type')->nullable();
        });

        $selfRegistrationMigration = require database_path(
            'migrations/2026_12_08_181000_create_vendor_self_registration_requests_table.php'
        );
        $selfRegistrationMigration->up();

        $approvalRequestMigration = require database_path(
            'migrations/2026_12_08_142000_create_vendor_approval_requests_table.php'
        );
        $approvalRequestMigration->up();

        $accountMigration = require database_path(
            'migrations/2026_12_08_181100_create_vendor_accounts_table.php'
        );
        $accountMigration->up();

        $challengeMigration = require database_path(
            'migrations/2026_12_08_181200_create_vendor_activation_challenges_table.php'
        );
        $challengeMigration->up();

        $purposeMigration = require database_path(
            'migrations/2026_12_09_090000_add_purpose_to_vendor_activation_challenges.php'
        );
        $purposeMigration->up();

        $nullablePasswordMigration = require database_path(
            'migrations/2026_12_09_090100_make_vendor_account_password_hash_nullable.php'
        );
        $nullablePasswordMigration->up();

        $auditMigration = require database_path(
            'migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditMigration->up();

        $notificationMigration = require database_path(
            'migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationMigration->up();

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Morgan',
            'last_name' => 'Administrator',
            'username' => 'market-admin',
            'password_hash' => Hash::make('not-a-real-password'),
            'is_active' => true,
        ]);
        DB::table('market_staff')->insert([
            'staff_id' => 1,
            'first_name' => 'Alex',
            'last_name' => 'Staff',
            'status' => 'Active',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('vendor_activation_challenges');
        Schema::dropIfExists('vendor_accounts');
        Schema::dropIfExists('vendor_self_registration_requests');
        Schema::dropIfExists('vendor_approval_requests');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('vendor_document');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('market_staff');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_registration_uses_only_email_and_does_not_create_a_vendor_or_password_hash(): void
    {
        Mail::fake();
        config(['notifications.admin_email_recipients' => []]);

        $this->get(route('vendor.register'))
            ->assertOk()
            ->assertSeeText('Vendor registration')
            ->assertDontSee('name="password"', false);
        $this->get(route('vendor.login'))->assertOk();
        $this->get(route('welcome'))->assertOk();

        $this->post(route('vendor.register.submit'), $this->registrationData([
            'email' => '  New.Vendor@Example.COM ',
        ]))
            ->assertRedirect(route('vendor.login'));

        $registration = DB::table('vendor_self_registration_requests')->first();
        $data = json_decode($registration->submitted_data, true);

        $this->assertSame('new.vendor@example.com', $data['email']);
        $this->assertArrayNotHasKey('password', $data);
        $this->assertNull($registration->password_hash);
        $this->assertSame('Pending', $registration->status);
        $this->assertSame(0, DB::table('vendor')->count());
        Mail::assertSent(
            VendorSelfRegistrationReceivedMail::class,
            function (VendorSelfRegistrationReceivedMail $mail): bool {
                $this->assertTrue($mail->hasTo('new.vendor@example.com'));
                $mail->assertHasSubject('We received your StallSpace vendor registration');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $this->assertStringContainsString('awaiting Administrator review', $mail->render());
                $this->assertStringContainsString('Submitted on', $mail->render());
                $this->assertStringContainsString('six-digit sign-in code', $mail->render());
                $this->assertStringNotContainsString('request #', strtolower($mail->render()));

                return true;
            }
        );
        Mail::assertNotSent(AdminEventNotificationMail::class);
    }

    public function test_public_registration_submission_notifies_all_active_administrators_only(): void
    {
        Mail::fake();
        config([
            'notifications.admin_email_recipients' => [
                'admin@example.test',
                'ADMIN@example.test',
            ],
        ]);
        $secondActiveAdminId = $this->createAdministrator('active-admin');
        $inactiveAdminId = $this->createAdministrator('inactive-admin', false);

        $requestId = $this->submitRegistration();

        foreach ([1, $secondActiveAdminId] as $adminId) {
            $notification = Administrator::query()
                ->findOrFail($adminId)
                ->notifications()
                ->sole();

            $this->assertSame('vendor.self_registration.submitted', $notification->data['event_type']);
            $this->assertSame('vendor_self_registration_request', $notification->data['related_record_type']);
            $this->assertSame($requestId, $notification->data['related_record_id']);
            $this->assertStringContainsString('Nina Vendor', $notification->data['message']);
            $this->assertStringContainsString('Fresh Market Goods', $notification->data['message']);
            $this->assertSame([
                'route' => 'admin.vendor-self-registrations.show',
                'parameters' => ['requestId' => $requestId],
            ], $notification->data['destination']);
        }

        $this->assertSame(
            0,
            Administrator::query()->findOrFail($inactiveAdminId)->notifications()->count()
        );
        $this->assertSame(2, DB::table('notifications')->count());
        Mail::assertSent(AdminEventNotificationMail::class, 1);
        Mail::assertSent(
            AdminEventNotificationMail::class,
            function (AdminEventNotificationMail $mail): bool {
                $this->assertTrue($mail->hasTo('admin@example.test'));
                $mail->assertHasSubject('New vendor self-registration awaiting review');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $this->assertStringContainsString('Nina Vendor', $mail->notificationMessage);
                $this->assertStringContainsString('Fresh Market Goods', $mail->notificationMessage);
                $this->assertStringNotContainsString('request #', strtolower($mail->notificationMessage));
                $this->assertStringContainsString('STALLSPACE ADMINISTRATOR NOTICE', $mail->render());
                $this->assertStringContainsString('Review vendor registrations', $mail->render());

                return true;
            }
        );
        Mail::assertSent(VendorSelfRegistrationReceivedMail::class, 1);
    }

    public function test_registration_receipt_email_failure_does_not_discard_the_registration(): void
    {
        $mailer = Mockery::mock();
        $mailer->shouldReceive('send')
            ->once()
            ->with(Mockery::type(VendorSelfRegistrationReceivedMail::class))
            ->andThrow(new \RuntimeException('Temporary transport failure.'));
        Mail::shouldReceive('to')
            ->once()
            ->with('new.vendor@example.com')
            ->andReturn($mailer);

        $this->post(route('vendor.register.submit'), $this->registrationData())
            ->assertRedirect(route('vendor.login'))
            ->assertSessionHas('status');

        $this->assertDatabaseCount('vendor_self_registration_requests', 1);
        $this->assertDatabaseCount('vendor', 0);
    }

    public function test_admin_event_email_failure_does_not_discard_the_registration(): void
    {
        config(['notifications.admin_email_recipients' => ['admin@example.test']]);

        $vendorMailer = Mockery::mock();
        $vendorMailer->shouldReceive('send')
            ->once()
            ->with(Mockery::type(VendorSelfRegistrationReceivedMail::class));
        $adminMailer = Mockery::mock();
        $adminMailer->shouldReceive('send')
            ->once()
            ->with(Mockery::type(AdminEventNotificationMail::class))
            ->andThrow(new \RuntimeException('Temporary transport failure.'));

        Mail::shouldReceive('to')
            ->once()
            ->with('new.vendor@example.com')
            ->andReturn($vendorMailer);
        Mail::shouldReceive('to')
            ->once()
            ->with('admin@example.test')
            ->andReturn($adminMailer);

        $this->post(route('vendor.register.submit'), $this->registrationData())
            ->assertRedirect(route('vendor.login'))
            ->assertSessionHas('status');

        $this->assertDatabaseCount('vendor_self_registration_requests', 1);
    }

    public function test_registration_rejects_duplicate_vendor_and_account_emails(): void
    {
        $this->createVendor('Active', 'legacy@example.com');
        $this->post(route('vendor.register.submit'), $this->registrationData([
            'email' => ' LEGACY@example.com ',
        ]))->assertSessionHasErrors('email');

        $accountVendorId = $this->createVendor('Active', null);
        VendorAccount::query()->create([
            'vendor_id' => $accountVendorId,
            'email' => 'existing-account@example.com',
            'password_hash' => Hash::make('legacy-only-hash'),
        ]);

        $this->post(route('vendor.register.submit'), $this->registrationData([
            'email' => 'existing-account@example.com',
            'contact_number' => '09171234569',
        ]))->assertSessionHasErrors('email');
    }

    public function test_registration_rejects_non_digit_or_wrong_length_mobile_numbers(): void
    {
        foreach ([
            '0917abcd567',
            '0917123456',
            '091712345678',
        ] as $contactNumber) {
            $this->post(
                route('vendor.register.submit'),
                $this->registrationData(['contact_number' => $contactNumber])
            )->assertSessionHasErrors('contact_number');
        }

        $this->assertSame(0, DB::table('vendor_self_registration_requests')->count());
    }

    public function test_self_registration_approval_provisions_passwordless_pending_account(): void
    {
        Mail::fake();
        $requestId = $this->submitRegistration();

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.approve', $requestId), [
                'review_remarks' => 'Registration information reviewed.',
            ])
            ->assertRedirect(route('admin.vendor-self-registrations.show', $requestId))
            ->assertSessionHas('success');

        Mail::assertSent(
            VendorSelfRegistrationApprovedMail::class,
            function (VendorSelfRegistrationApprovedMail $mail): bool {
                $this->assertTrue($mail->hasTo('new.vendor@example.com'));
                $mail->assertHasSubject('Your StallSpace vendor registration has been approved');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $message = $mail->render();
                $this->assertStringContainsString('has been approved', $message);
                $this->assertStringContainsString(
                    'request a sign-in code',
                    $message
                );
                $this->assertStringNotContainsString('request #', strtolower($message));

                return true;
            }
        );

        $registration = DB::table('vendor_self_registration_requests')
            ->where('request_id', $requestId)
            ->first();
        $vendor = Vendor::query()->findOrFail($registration->vendor_id);
        $account = VendorAccount::query()->findOrFail($vendor->vendor_id);

        $this->assertSame('Pending', $vendor->status);
        $this->assertNull($vendor->staff_id);
        $this->assertSame('new.vendor@example.com', $account->email);
        $this->assertNull($account->password_hash);
        $this->assertNull($account->email_verified_at);
        $this->assertNull($registration->pending_email);
        $this->assertDatabaseCount('vendor_activation_challenges', 0);

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendors.index'))
            ->assertOk()
            ->assertSeeText('Vendor self-registration');

        $notification = $vendor->notifications()->sole();
        $this->assertSame('vendor.self_registration.approved', $notification->data['event_type']);
        $this->assertSame($requestId, $notification->data['related_record_id']);
        $this->assertSame([
            'route' => 'vendor.account',
            'parameters' => [],
        ], $notification->data['destination']);

        $this->assertVendorCanRequestCodeAndOnboard($account, $vendor);
    }

    public function test_public_registration_rejection_notifies_an_existing_vendor_account(): void
    {
        Mail::fake();
        $requestId = $this->submitRegistration();
        $vendorId = $this->createVendor('Pending', 'new.vendor@example.com');
        VendorAccount::query()->create([
            'vendor_id' => $vendorId,
            'email' => 'new.vendor@example.com',
            'password_hash' => null,
        ]);
        DB::table('vendor_self_registration_requests')
            ->where('request_id', $requestId)
            ->update(['vendor_id' => $vendorId]);

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.reject', $requestId), [
                'review_remarks' => 'Please correct the submitted information.',
            ])
            ->assertRedirect(route('admin.vendor-self-registrations.show', $requestId));

        $notification = Vendor::query()->findOrFail($vendorId)->notifications()->sole();
        $this->assertSame('vendor.self_registration.rejected', $notification->data['event_type']);
        $this->assertSame($requestId, $notification->data['related_record_id']);
        $this->assertStringContainsString(
            'Please correct the submitted information.',
            $notification->data['message']
        );
        $this->assertSame([
            'route' => 'vendor.account',
            'parameters' => [],
        ], $notification->data['destination']);

        Mail::assertSent(
            VendorSelfRegistrationRejectedMail::class,
            function (VendorSelfRegistrationRejectedMail $mail): bool {
                $this->assertTrue($mail->hasTo('new.vendor@example.com'));
                $mail->assertHasSubject('Update on your StallSpace vendor registration');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $message = $mail->render();
                $this->assertStringContainsString('Please correct the submitted information.', $message);
                $this->assertStringNotContainsString('request #', strtolower($message));

                return true;
            }
        );
        Mail::assertNotSent(VendorSelfRegistrationApprovedMail::class);
    }

    public function test_public_registration_rejection_skips_missing_or_nonexistent_vendor_recipients(): void
    {
        Mail::fake();
        $missingVendorRequestId = $this->submitRegistration();

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.reject', $missingVendorRequestId), [
                'review_remarks' => 'No Vendor account exists.',
            ])
            ->assertRedirect(route('admin.vendor-self-registrations.show', $missingVendorRequestId));

        $nonexistentVendorRequestId = $this->submitRegistration([
            'email' => 'second.vendor@example.com',
            'contact_number' => '09171234568',
        ]);

        Schema::disableForeignKeyConstraints();
        DB::table('vendor_self_registration_requests')
            ->where('request_id', $nonexistentVendorRequestId)
            ->update(['vendor_id' => 99999]);
        Schema::enableForeignKeyConstraints();

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.reject', $nonexistentVendorRequestId), [
                'review_remarks' => 'The linked Vendor account is unavailable.',
            ])
            ->assertRedirect(route('admin.vendor-self-registrations.show', $nonexistentVendorRequestId));

        $this->assertSame(
            0,
            DB::table('notifications')
                ->where('notifiable_type', Vendor::class)
                ->count()
        );
        Mail::assertSent(VendorSelfRegistrationRejectedMail::class, 2);
        Mail::assertSent(
            VendorSelfRegistrationRejectedMail::class,
            fn (VendorSelfRegistrationRejectedMail $mail): bool => $mail->hasTo('new.vendor@example.com')
        );
        Mail::assertSent(
            VendorSelfRegistrationRejectedMail::class,
            fn (VendorSelfRegistrationRejectedMail $mail): bool => $mail->hasTo('second.vendor@example.com')
        );
    }

    public function test_repeated_rejection_submission_sends_only_one_email(): void
    {
        Mail::fake();
        $requestId = $this->submitRegistration();
        $payload = ['review_remarks' => 'Please correct the submitted information.'];

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.reject', $requestId), $payload)
            ->assertRedirect(route('admin.vendor-self-registrations.show', $requestId))
            ->assertSessionHas('success');

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.reject', $requestId), $payload)
            ->assertSessionHasErrors('request');

        Mail::assertSent(VendorSelfRegistrationRejectedMail::class, 1);
        $this->assertDatabaseHas('vendor_self_registration_requests', [
            'request_id' => $requestId,
            'status' => 'Rejected',
            'review_remarks' => $payload['review_remarks'],
        ]);
    }

    public function test_repeated_approval_submission_sends_only_one_email(): void
    {
        Mail::fake();
        $requestId = $this->submitRegistration();
        $payload = ['review_remarks' => 'Registration information reviewed.'];

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.approve', $requestId), $payload)
            ->assertRedirect(route('admin.vendor-self-registrations.show', $requestId))
            ->assertSessionHas('success');

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.approve', $requestId), $payload)
            ->assertSessionHasErrors('request');

        Mail::assertSent(VendorSelfRegistrationApprovedMail::class, 1);
        $this->assertDatabaseHas('vendor_self_registration_requests', [
            'request_id' => $requestId,
            'status' => 'Approved',
            'review_remarks' => $payload['review_remarks'],
        ]);
    }

    public function test_email_delivery_failure_does_not_reverse_registration_approval(): void
    {
        $requestId = $this->submitRegistration();
        $mailer = Mockery::mock();
        $mailer->shouldReceive('send')
            ->once()
            ->with(Mockery::type(VendorSelfRegistrationApprovedMail::class))
            ->andThrow(new \RuntimeException('Temporary SMTP failure.'));
        Mail::shouldReceive('to')
            ->once()
            ->with('new.vendor@example.com')
            ->andReturn($mailer);

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.approve', $requestId), [
                'review_remarks' => 'Registration information reviewed.',
            ])
            ->assertRedirect(route('admin.vendor-self-registrations.show', $requestId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('vendor_self_registration_requests', [
            'request_id' => $requestId,
            'status' => 'Approved',
        ]);
    }

    public function test_email_delivery_failure_does_not_reverse_registration_rejection(): void
    {
        $requestId = $this->submitRegistration();
        $mailer = Mockery::mock();
        $mailer->shouldReceive('send')
            ->once()
            ->with(Mockery::type(VendorSelfRegistrationRejectedMail::class))
            ->andThrow(new \RuntimeException('Temporary SMTP failure.'));
        Mail::shouldReceive('to')
            ->once()
            ->with('new.vendor@example.com')
            ->andReturn($mailer);

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-self-registrations.reject', $requestId), [
                'review_remarks' => 'Please correct the submitted information.',
            ])
            ->assertRedirect(route('admin.vendor-self-registrations.show', $requestId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('vendor_self_registration_requests', [
            'request_id' => $requestId,
            'status' => 'Rejected',
            'review_remarks' => 'Please correct the submitted information.',
        ]);
    }

    public function test_market_staff_registration_approval_provisions_vendor_account(): void
    {
        $requestId = DB::table('vendor_approval_requests')->insertGetId([
            'request_type' => 'registration',
            'staff_id' => 1,
            'submitted_data' => json_encode($this->registrationData([
                'email' => 'staff-created@example.com',
                'contact_number' => '09171234569',
            ])),
            'status' => 'Pending',
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendor-requests.approve', $requestId))
            ->assertRedirect(route('admin.vendor-requests.show', $requestId))
            ->assertSessionHas('success');

        $vendorId = (int) DB::table('vendor_approval_requests')
            ->where('request_id', $requestId)
            ->value('vendor_id');
        $this->assertDatabaseHas('vendor_accounts', [
            'vendor_id' => $vendorId,
            'email' => 'staff-created@example.com',
            'password_hash' => null,
        ]);
        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'staff_id' => null,
            'status' => 'Pending',
        ]);
    }

    public function test_admin_assisted_registration_keeps_vendor_pending_and_sends_existing_email_code(): void
    {
        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendors.create'))
            ->assertOk()
            ->assertSeeText('Register Vendor')
            ->assertDontSee('name="password"', false);

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendors.store'), $this->registrationData([
                'email' => 'admin-created@example.com',
                'contact_number' => '09171234569',
                'status' => 'Active',
                'password' => 'admin-must-not-set-this',
            ]))
            ->assertRedirect(route('admin.vendors.index'))
            ->assertSessionHas('success');

        $vendor = Vendor::query()->where('email', 'admin-created@example.com')->firstOrFail();
        $this->assertSame('Pending', $vendor->status);
        $this->assertNull($vendor->staff_id);
        $this->assertFalse($vendor->hasVerifiedRequiredDocuments());
        $this->assertDatabaseHas('vendor_accounts', [
            'vendor_id' => $vendor->vendor_id,
            'email' => 'admin-created@example.com',
            'password_hash' => null,
            'email_verified_at' => null,
        ]);
        $this->assertDatabaseCount('vendor_self_registration_requests', 0);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => 1,
            'action' => 'vendor_registered_admin_assisted',
            'module' => 'Vendor Management',
            'affected_record_id' => (string) $vendor->vendor_id,
        ]);
        $audit = DB::table('audit_logs')
            ->where('action', 'vendor_registered_admin_assisted')
            ->first();
        $this->assertNotNull($audit->created_at);
        $this->assertStringContainsString('Vendor account '.$vendor->vendor_id, $audit->description);

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendors.index'))
            ->assertOk()
            ->assertSeeText('Register Vendor')
            ->assertSeeText('Admin-assisted registration')
            ->assertSeeText('Not verified')
            ->assertSeeText('Required documents:')
            ->assertSeeText('Pending (1)')
            ->assertSeeText('Awaiting required document verification');

        $this->withSession([
            'vendor_id' => $vendor->vendor_id,
            'vendor_auth_method' => 'email',
        ])->get(route('vendor.documents.index'))
            ->assertRedirect(route('vendor.login'))
            ->assertSessionMissing('vendor_id');

        $code = $this->latestLoginCode();
        $this->assertStringNotContainsString($code, $audit->description);
        $this->assertStringNotContainsString('password', mb_strtolower($audit->description));
        $this->withSession(['admin_id' => null])
            ->post(route('vendor.login.verify'), [
                'email' => 'admin-created@example.com',
                'code' => $code,
            ])
            ->assertRedirect(route('vendor.dashboard'))
            ->assertSessionHas('vendor_id', $vendor->vendor_id);

        $this->assertNotNull(
            VendorAccount::query()->findOrFail($vendor->vendor_id)->email_verified_at
        );
        $this->assertNull(
            VendorAccount::query()->findOrFail($vendor->vendor_id)->password_hash
        );
        $this->assertSame('Pending', $vendor->fresh()->status);
        $this->assertNotNull(
            DB::table('vendor_activation_challenges')
                ->where('vendor_id', $vendor->vendor_id)
                ->where('purpose', 'login')
                ->value('consumed_at')
        );
        $this->get(route('vendor.documents.index'))->assertOk();
        $this->get(route('vendor.reservations.create'))
            ->assertRedirect(route('vendor.reservations.activation-required'));
        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => 'admin-created@example.com',
                'code' => $code,
            ])
            ->assertSessionHasErrors('code');
    }

    public function test_only_market_admin_can_open_or_submit_admin_assisted_registration(): void
    {
        $this->get(route('admin.vendors.create'))
            ->assertRedirect(route('admin.login'));

        $this->withSession(['market_staff_id' => 1])
            ->get(route('admin.vendors.create'))
            ->assertRedirect(route('admin.login'));

        $this->withSession(['vendor_id' => 1])
            ->get(route('admin.vendors.create'))
            ->assertRedirect(route('admin.login'));

        $this->withSession(['market_staff_id' => 1])
            ->post(route('admin.vendors.store'), $this->registrationData())
            ->assertRedirect(route('admin.login'));

        $this->withSession(['vendor_id' => 1])
            ->post(route('admin.vendors.store'), $this->registrationData())
            ->assertRedirect(route('admin.login'));

        $this->assertDatabaseCount('vendor', 0);
        $this->assertDatabaseCount('vendor_accounts', 0);
        Mail::assertNothingSent();
    }

    public function test_admin_assisted_registration_rejects_duplicate_email_and_pending_claims(): void
    {
        [, $existingAccount] = $this->createAccount('Active');
        $vendorCount = Vendor::query()->count();

        $this->withSession(['admin_id' => 1])
            ->from(route('admin.vendors.create'))
            ->post(route('admin.vendors.store'), $this->registrationData([
                'email' => mb_strtoupper($existingAccount->email),
                'contact_number' => '09171234569',
            ]))
            ->assertRedirect(route('admin.vendors.create'))
            ->assertSessionHasErrors('email');

        $this->assertSame($vendorCount, Vendor::query()->count());

        $existingVendorId = $this->createVendor('Active', 'existing-contact@example.com');
        $existingContact = Vendor::query()
            ->findOrFail($existingVendorId)
            ->contact_number;

        $this->withSession(['admin_id' => 1])
            ->from(route('admin.vendors.create'))
            ->post(route('admin.vendors.store'), $this->registrationData([
                'email' => 'duplicate-contact@example.com',
                'contact_number' => $existingContact,
            ]))
            ->assertRedirect(route('admin.vendors.create'))
            ->assertSessionHasErrors('contact_number');

        $this->assertSame($vendorCount + 1, Vendor::query()->count());

        $this->submitRegistration([
            'email' => 'pending-claim@example.com',
            'contact_number' => '09171234570',
        ]);

        $this->withSession(['admin_id' => 1])
            ->from(route('admin.vendors.create'))
            ->post(route('admin.vendors.store'), $this->registrationData([
                'email' => 'pending-claim@example.com',
                'contact_number' => '09171234571',
            ]))
            ->assertRedirect(route('admin.vendors.create'))
            ->assertSessionHasErrors('email');

        $this->assertSame($vendorCount + 1, Vendor::query()->count());
        $this->assertDatabaseCount('vendor_accounts', 1);
    }

    public function test_admin_assisted_registration_rejects_invalid_vendor_information(): void
    {
        $this->withSession(['admin_id' => 1])
            ->from(route('admin.vendors.create'))
            ->post(route('admin.vendors.store'), $this->registrationData([
                'email' => 'not-an-email',
                'contact_number' => '0917abc',
            ]))
            ->assertRedirect(route('admin.vendors.create'))
            ->assertSessionHasErrors(['email', 'contact_number']);

        $this->assertDatabaseCount('vendor', 0);
        $this->assertDatabaseCount('vendor_accounts', 0);
        Mail::assertNothingSent();
    }

    public function test_business_type_options_render_on_public_and_administrator_forms(): void
    {
        $businessTypes = [
            'Fruits & Vegetables',
            'Fish & Seafood',
            'Meat & Poultry',
            'Rice & Grains',
            'Grocery & General Merchandise',
            'Dry Goods & Household Goods',
            'Prepared Food & Beverages',
            'Clothing & Ready-to-Wear',
            'Footwear & Bags',
            'Native Products & Handicrafts',
            'Flowers & Plants',
            'Services & Repair',
            'Other',
        ];

        $this->assertSame($businessTypes, config('vendor.business_types'));

        $publicRegistration = $this->get(route('vendor.register'))
            ->assertOk();
        $adminRegistration = $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendors.create'))
            ->assertOk();

        $vendorId = $this->createVendor();
        DB::table('vendor')
            ->where('vendor_id', $vendorId)
            ->update(['business_type' => 'Legacy Market Trade']);

        $adminEdit = $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendors.edit', $vendorId))
            ->assertOk()
            ->assertSee('value="Legacy Market Trade" selected', false)
            ->assertSeeText('Legacy Market Trade (legacy)');

        foreach ([$publicRegistration, $adminRegistration, $adminEdit] as $response) {
            $response->assertSee('id="business_type"', false)
                ->assertSee('name="business_type"', false);

            foreach ($businessTypes as $businessType) {
                $response->assertSee('value="'.e($businessType).'"', false);
            }
        }

        $requestId = $this->submitRegistration();
        $snapshotBeforeReview = DB::table('vendor_self_registration_requests')
            ->where('request_id', $requestId)
            ->value('submitted_data');

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendor-self-registrations.show', $requestId))
            ->assertOk()
            ->assertSeeText('Business type')
            ->assertSeeText('Fruits & Vegetables');

        $this->assertSame(
            $snapshotBeforeReview,
            DB::table('vendor_self_registration_requests')
                ->where('request_id', $requestId)
                ->value('submitted_data')
        );
    }

    public function test_business_type_validation_accepts_official_and_empty_values_and_rejects_arbitrary_values(): void
    {
        $validator = app(VendorDataValidator::class);

        foreach (config('vendor.business_types') as $businessType) {
            $validated = $validator->selfRegistration(Request::create(
                '/register',
                'POST',
                $this->registrationData(['business_type' => $businessType])
            ));

            $this->assertSame($businessType, $validated['business_type']);
        }

        $this->post(route('vendor.register.submit'), $this->registrationData([
            'business_type' => 'Fish & Seafood',
            'email' => 'official-type@example.com',
            'contact_number' => '09171234570',
        ]))
            ->assertRedirect(route('vendor.login'))
            ->assertSessionHasNoErrors();

        $officialSnapshot = DB::table('vendor_self_registration_requests')
            ->orderByDesc('request_id')
            ->value('submitted_data');
        $this->assertSame('Fish & Seafood', json_decode($officialSnapshot, true)['business_type']);

        $this->post(route('vendor.register.submit'), $this->registrationData([
            'business_type' => 'Unlisted Trade',
            'email' => 'unlisted-type@example.com',
            'contact_number' => '09171234600',
        ]))
            ->assertSessionHasErrors('business_type');

        $this->post(route('vendor.register.submit'), $this->registrationData([
            'business_type' => 'Unlisted Trade',
            'email' => 'unlisted-type@example.com',
            'contact_number' => '09171234600',
        ]))
            ->assertSessionHasErrors('business_type');

        $this->post(route('vendor.register.submit'), $this->registrationData([
            'business_type' => '',
            'email' => 'empty-type@example.com',
            'contact_number' => '09171234601',
        ]))
            ->assertRedirect(route('vendor.login'))
            ->assertSessionHasNoErrors();

        $emptySnapshot = DB::table('vendor_self_registration_requests')
            ->orderByDesc('request_id')
            ->value('submitted_data');
        $this->assertNull(json_decode($emptySnapshot, true)['business_type']);

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendors.store'), $this->registrationData([
                'business_type' => 'Unlisted Trade',
                'email' => 'admin-unlisted@example.com',
                'contact_number' => '09171234573',
                'staff_id' => 1,
                'status' => 'Pending',
            ]))
            ->assertSessionHasErrors('business_type');

        $this->assertDatabaseCount('vendor', 0);
    }

    public function test_vendor_cannot_be_assigned_to_active_but_unactivated_staff(): void
    {
        $vendorId = $this->createVendor('Pending', 'activation-vendor@example.com');
        DB::table('market_staff')
            ->where('staff_id', 1)
            ->update(['activation_required' => true]);

        $this->withSession(['admin_id' => 1])
            ->put(route('admin.vendors.update', $vendorId), [
                'first_name' => 'Test',
                'middle_name' => '',
                'last_name' => 'Vendor',
                'business_name' => 'Test Business',
                'business_type' => 'Services & Repair',
                'contact_number' => '09171234572',
                'email' => 'activation-vendor@example.com',
                'address' => 'Calapan City',
                'notes' => '',
                'staff_id' => 1,
                'status' => 'Pending',
            ])
            ->assertSessionHasErrors('staff_id');

        $this->assertNull(DB::table('vendor')
            ->where('vendor_id', $vendorId)
            ->value('staff_id'));
    }

    public function test_administrator_can_preserve_or_replace_a_legacy_business_type_but_cannot_submit_another_unlisted_value(): void
    {
        $vendorId = $this->createVendor();
        DB::table('vendor')
            ->where('vendor_id', $vendorId)
            ->update(['business_type' => 'Legacy Market Trade']);

        $payload = [
            'first_name' => 'Test',
            'middle_name' => '',
            'last_name' => 'Vendor',
            'business_name' => 'Test Business',
            'business_type' => 'Legacy Market Trade',
            'contact_number' => '09170000001',
            'email' => '',
            'address' => 'Calapan City',
            'notes' => '',
            'staff_id' => 1,
            'status' => 'Pending',
        ];

        $this->withSession(['admin_id' => 1])
            ->put(route('admin.vendors.update', $vendorId), $payload)
            ->assertRedirect(route('admin.vendors.edit', $vendorId))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'business_type' => 'Legacy Market Trade',
        ]);

        $this->withSession(['admin_id' => 1])
            ->put(route('admin.vendors.update', $vendorId), [
                ...$payload,
                'business_type' => 'Unlisted Trade',
            ])
            ->assertSessionHasErrors('business_type');

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'business_type' => 'Legacy Market Trade',
        ]);

        $this->withSession(['admin_id' => 1])
            ->put(route('admin.vendors.update', $vendorId), [
                ...$payload,
                'business_type' => 'Services & Repair',
            ])
            ->assertRedirect(route('admin.vendors.edit', $vendorId))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'business_type' => 'Services & Repair',
        ]);
    }

    public function test_vendor_account_provisioning_is_idempotent_and_rejects_duplicate_email(): void
    {
        $vendorId = $this->createVendor('Pending', 'idempotent@example.com');
        $vendor = Vendor::query()->findOrFail($vendorId);
        $provisioner = app(VendorAccountProvisioner::class);

        $first = $provisioner->provision($vendor);
        $second = $provisioner->provision($vendor);

        $this->assertSame($first->vendor_id, $second->vendor_id);
        $this->assertDatabaseCount('vendor_accounts', 1);

        $duplicateVendorId = $this->createVendor('Pending', 'idempotent@example.com');
        $this->expectException(ValidationException::class);
        $provisioner->provision(Vendor::query()->findOrFail($duplicateVendorId));
    }

    public function test_login_code_is_hashed_expires_in_fifteen_minutes_and_authenticates_pending_vendor(): void
    {
        Mail::fake();
        [$vendorId, $account] = $this->createAccount('Pending');

        $code = $this->requestCode($account->email);
        $challenge = DB::table('vendor_activation_challenges')->first();

        $this->assertSame('login', $challenge->purpose);
        $this->assertTrue(Hash::check($code, $challenge->code_hash));
        $this->assertTrue(
            Carbon::parse($challenge->expires_at)
                ->equalTo(Carbon::parse($challenge->created_at)->addMinutes(15))
        );
        $this->assertNotSame($code, $challenge->code_hash);

        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => $code,
            ])
            ->assertRedirect(route('vendor.dashboard'))
            ->assertSessionHas('vendor_id', $vendorId)
            ->assertSessionHas('vendor_auth_method', 'email');

        $this->assertNotNull(
            VendorAccount::query()->findOrFail($vendorId)->email_verified_at
        );
        $this->get(route('vendor.documents.index'))->assertOk();
        $this->get(route('vendor.account'))->assertOk();
    }

    public function test_login_code_rejects_invalid_expired_reused_and_activation_codes(): void
    {
        Mail::fake();
        [$vendorId, $account] = $this->createAccount('Active');
        $activationCode = '111222';
        DB::table('vendor_activation_challenges')->insert([
            'vendor_id' => $vendorId,
            'purpose' => 'activation',
            'code_hash' => Hash::make($activationCode),
            'expires_at' => now()->addMinutes(15),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->requestCode($account->email);
        $code = $this->latestLoginCode();

        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => '000000',
            ])
            ->assertRedirect(route('vendor.login.code'))
            ->assertSessionHasErrors('code');

        DB::table('vendor_activation_challenges')
            ->where('purpose', 'login')
            ->update(['expires_at' => now()->subMinute()]);

        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => $code,
            ])
            ->assertSessionHasErrors('code');

        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => $activationCode,
            ])
            ->assertSessionHasErrors('code');

        $validCode = app(VendorLoginCodeService::class)->issue($account);
        $this->post(route('vendor.login.verify'), [
            'email' => $account->email,
            'code' => $validCode,
        ])->assertRedirect(route('vendor.dashboard'));

        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => $validCode,
            ])
            ->assertSessionHasErrors('code');
    }

    public function test_replacement_code_invalidates_previous_code(): void
    {
        Mail::fake();
        [, $account] = $this->createAccount('Active');

        $oldCode = $this->requestCode($account->email);
        $newCode = $this->requestCode($account->email);

        $challenges = DB::table('vendor_activation_challenges')
            ->where('vendor_id', $account->vendor_id)
            ->where('purpose', 'login')
            ->orderBy('challenge_id')
            ->get();

        $this->assertCount(2, $challenges);
        $this->assertNotNull($challenges[0]->consumed_at);
        $this->assertNull($challenges[1]->consumed_at);

        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => $oldCode,
            ])
            ->assertSessionHasErrors('code');

        $this->post(route('vendor.login.verify'), [
            'email' => $account->email,
            'code' => $newCode,
        ])->assertRedirect(route('vendor.dashboard'));
    }

    public function test_request_response_is_generic_and_inactive_accounts_receive_no_code(): void
    {
        Mail::fake();
        [, $inactiveAccount] = $this->createAccount('Inactive');

        $message = 'If an approved Vendor account matches this email, a sign-in code has been sent.';

        $this->post(route('vendor.login.submit'), ['email' => 'missing@example.com'])
            ->assertRedirect(route('vendor.login.code'))
            ->assertSessionHas('status', $message);

        $this->post(route('vendor.login.submit'), ['email' => $inactiveAccount->email])
            ->assertRedirect(route('vendor.login.code'))
            ->assertSessionHas('status', $message);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('vendor_activation_challenges', 0);
    }

    public function test_login_attempt_for_pending_self_registration_emails_review_status_without_a_code(): void
    {
        Mail::fake();
        $this->submitRegistration();

        $this->post(route('vendor.login.submit'), ['email' => 'new.vendor@example.com'])
            ->assertRedirect(route('vendor.login.code'))
            ->assertSessionHas(
                'status',
                'If an approved Vendor account matches this email, a sign-in code has been sent.'
            );

        Mail::assertSent(
            VendorSelfRegistrationPendingMail::class,
            function (VendorSelfRegistrationPendingMail $mail): bool {
                $this->assertTrue($mail->hasTo('new.vendor@example.com'));
                $mail->assertHasSubject('Your StallSpace vendor registration is still under review');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));
                $message = $mail->render();
                $this->assertStringContainsString('awaiting Administrator review', $message);
                $this->assertStringNotContainsString('request #', strtolower($message));

                return true;
            }
        );
        Mail::assertNotSent(VendorLoginCodeMail::class);
        $this->assertDatabaseCount('vendor_activation_challenges', 0);
    }

    public function test_pending_registration_email_failure_preserves_generic_login_response(): void
    {
        $this->submitRegistration();

        $mailer = Mockery::mock();
        $mailer->shouldReceive('send')
            ->once()
            ->with(Mockery::type(VendorSelfRegistrationPendingMail::class))
            ->andThrow(new \RuntimeException('Temporary transport failure.'));
        Mail::shouldReceive('to')
            ->once()
            ->with('new.vendor@example.com')
            ->andReturn($mailer);

        $this->post(route('vendor.login.submit'), ['email' => 'new.vendor@example.com'])
            ->assertRedirect(route('vendor.login.code'))
            ->assertSessionHas(
                'status',
                'If an approved Vendor account matches this email, a sign-in code has been sent.'
            );

        $this->assertDatabaseCount('vendor_activation_challenges', 0);
    }

    public function test_login_code_email_failure_preserves_generic_login_response(): void
    {
        [, $account] = $this->createAccount('Active');

        $mailer = Mockery::mock();
        $mailer->shouldReceive('send')
            ->once()
            ->with(Mockery::type(VendorLoginCodeMail::class))
            ->andThrow(new \RuntimeException('Temporary transport failure.'));
        Mail::shouldReceive('to')
            ->once()
            ->with($account->email)
            ->andReturn($mailer);

        $this->post(route('vendor.login.submit'), ['email' => $account->email])
            ->assertRedirect(route('vendor.login.code'))
            ->assertSessionHas(
                'status',
                'If an approved Vendor account matches this email, a sign-in code has been sent.'
            );

        $this->assertSame(1, $account->challenges()->count());
    }

    public function test_inactive_vendor_cannot_verify_a_previously_issued_code(): void
    {
        [$vendorId, $account] = $this->createAccount('Active');
        $code = app(VendorLoginCodeService::class)->issue($account);
        DB::table('vendor')->where('vendor_id', $vendorId)->update(['status' => 'Inactive']);

        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => $code,
            ])
            ->assertSessionHasErrors('code')
            ->assertSessionMissing('vendor_id');
    }

    public function test_email_change_invalidates_outstanding_login_code_and_requires_reverification(): void
    {
        [$vendorId, $account] = $this->createAccount('Active');
        $code = app(VendorLoginCodeService::class)->issue($account);
        $account->forceFill(['email_verified_at' => now()])->save();
        $newEmail = 'updated-vendor@example.com';

        DB::transaction(function () use ($vendorId, $newEmail): void {
            $vendor = Vendor::query()->where('vendor_id', $vendorId)->lockForUpdate()->firstOrFail();
            $vendor->forceFill(['email' => $newEmail])->save();
            app(VendorAccountProvisioner::class)->synchronizeEmail($vendor, $newEmail);
        });

        $updatedAccount = VendorAccount::query()->findOrFail($vendorId);
        $this->assertSame($newEmail, $updatedAccount->email);
        $this->assertNull($updatedAccount->email_verified_at);
        $this->assertNotNull(
            DB::table('vendor_activation_challenges')
                ->where('vendor_id', $vendorId)
                ->where('purpose', 'login')
                ->value('consumed_at')
        );

        $this->from(route('vendor.login.code'))
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => $code,
            ])
            ->assertSessionHasErrors('code');
    }

    public function test_login_code_request_and_verification_are_rate_limited(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');

        try {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $this->post(route('vendor.login.submit'), [
                    'email' => 'missing@example.com',
                ])->assertRedirect(route('vendor.login.code'));
            }

            $requestResponse = $this->post(route('vendor.login.submit'), [
                'email' => 'missing@example.com',
            ]);

            for ($attempt = 0; $attempt < 5; $attempt++) {
                $this->from(route('vendor.login.code'))
                    ->post(route('vendor.login.verify'), [
                        'email' => 'another-missing@example.com',
                        'code' => '000000',
                    ])->assertRedirect(route('vendor.login.code'));
            }

            $verificationResponse = $this->post(route('vendor.login.verify'), [
                'email' => 'another-missing@example.com',
                'code' => '000000',
            ]);
        } finally {
            Carbon::setTestNow();
        }

        $requestResponse
            ->assertStatus(429)
            ->assertViewIs('vendor.login')
            ->assertHeader('Retry-After', '300')
            ->assertSeeText('Too many sign-in code requests.')
            ->assertSeeText('Please wait 5 minutes before trying again.')
            ->assertSee('value="missing@example.com"', false);

        $verificationResponse
            ->assertStatus(429)
            ->assertViewIs('vendor.login-code')
            ->assertHeader('Retry-After', '60')
            ->assertSeeText('Too many verification attempts.')
            ->assertSeeText('Please wait 1 minute before trying again.')
            ->assertSee('value="another-missing@example.com"', false)
            ->assertDontSee('value="000000"', false);
    }

    public function test_login_code_request_ip_limit_returns_friendly_throttle_response(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');

        try {
            for ($attempt = 1; $attempt <= 10; $attempt++) {
                $this->post(route('vendor.login.submit'), [
                    'email' => "vendor-{$attempt}@example.com",
                ])->assertRedirect(route('vendor.login.code'));
            }

            $response = $this->post(route('vendor.login.submit'), [
                'email' => 'vendor-eleven@example.com',
            ]);
        } finally {
            Carbon::setTestNow();
        }

        $response
            ->assertStatus(429)
            ->assertViewIs('vendor.login')
            ->assertHeader('Retry-After', '60')
            ->assertSeeText('Too many sign-in code requests.')
            ->assertSeeText('Please wait 1 minute before trying again.')
            ->assertSee('value="vendor-eleven@example.com"', false);
    }

    public function test_unthrottled_login_code_request_keeps_normal_login_behavior(): void
    {
        Mail::fake();
        [, $account] = $this->createAccount('Active');

        $this->post(route('vendor.login.submit'), [
            'email' => $account->email,
        ])
            ->assertRedirect(route('vendor.login.code'))
            ->assertSessionHas(
                'status',
                'If an approved Vendor account matches this email, a sign-in code has been sent.'
            )
            ->assertSessionHas('otp_email', $account->email);

        Mail::assertSent(
            VendorLoginCodeMail::class,
            function (VendorLoginCodeMail $mail) use ($account): bool {
                $mail->assertHasSubject('Your StallSpace vendor sign-in code');
                $this->assertSame([], $mail->from);
                $this->assertSame('StallSpace System', config('mail.from.name'));
                $this->assertNotEmpty(config('mail.from.address'));

                return $mail->hasTo($account->email);
            }
        );
    }

    public function test_session_is_regenerated_and_logout_removes_vendor_identity(): void
    {
        Mail::fake();
        [$vendorId, $account] = $this->createAccount('Active');
        $code = $this->requestCode($account->email);
        $originalSessionId = app('session.store')->getId();

        $this->withSession(['pre_auth_value' => 'kept'])
            ->post(route('vendor.login.verify'), [
                'email' => $account->email,
                'code' => $code,
            ])
            ->assertRedirect(route('vendor.dashboard'))
            ->assertSessionHas('vendor_id', $vendorId)
            ->assertSessionHas('vendor_auth_method', 'email');

        $this->assertNotSame($originalSessionId, app('session.store')->getId());

        $this->post(route('vendor.logout'))
            ->assertRedirect(route('welcome'))
            ->assertSessionMissing('vendor_id')
            ->assertSessionMissing('vendor_auth_method');

        $this->get(route('vendor.dashboard'))
            ->assertRedirect(route('vendor.login'));
    }

    public function test_static_access_code_login_is_retired_and_old_activation_links_redirect(): void
    {
        $vendorId = $this->createVendor('Active', 'legacy@example.com', '123456');

        $this->get(route('vendor.verify'))->assertRedirect(route('vendor.login'));
        $this->post(route('vendor.verify.submit'), ['access_code' => '123456'])
            ->assertRedirect(route('vendor.login'))
            ->assertSessionMissing('vendor_id');

        $this->get(route('vendor.activation.form'))->assertRedirect(route('vendor.login'));
        $this->post(route('vendor.activation.submit'), [
            'email' => 'legacy@example.com',
            'code' => '123456',
        ])->assertRedirect(route('vendor.login'));

        $this->assertDatabaseHas('vendor', [
            'vendor_id' => $vendorId,
            'access_code' => '123456',
        ]);
    }

    private function assertVendorCanRequestCodeAndOnboard(VendorAccount $account, Vendor $vendor): void
    {
        Mail::fake();
        $code = $this->requestCode($account->email);

        $this->post(route('vendor.login.verify'), [
            'email' => $account->email,
            'code' => $code,
        ])->assertRedirect(route('vendor.dashboard'));

        $this->assertSame('Pending', $vendor->fresh()->status);
        $this->get(route('vendor.documents.index'))
            ->assertOk()
            ->assertSeeText('Upload Document')
            ->assertSee('name="document_file"', false);
    }

    private function requestCode(string $email): string
    {
        $this->post(route('vendor.login.submit'), ['email' => $email])
            ->assertRedirect(route('vendor.login.code'))
            ->assertSessionHas('status');

        return $this->latestLoginCode();
    }

    private function latestLoginCode(): string
    {
        $code = null;
        Mail::assertSent(VendorLoginCodeMail::class, function (VendorLoginCodeMail $mail) use (&$code): bool {
            $code = $mail->loginCode;
            $mail->assertHasSubject('Your StallSpace vendor sign-in code');
            $this->assertSame([], $mail->from);
            $this->assertSame('StallSpace System', config('mail.from.name'));
            $this->assertNotEmpty(config('mail.from.address'));
            $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
            $this->assertStringContainsString($code, $mail->render());
            $this->assertStringContainsString('15 minutes', $mail->render());

            return true;
        });

        $this->assertIsString($code);

        return $code;
    }

    private function registrationData(array $overrides = []): array
    {
        return array_replace([
            'first_name' => 'Nina',
            'middle_name' => '',
            'last_name' => 'Vendor',
            'business_name' => 'Fresh Market Goods',
            'business_type' => 'Fruits & Vegetables',
            'contact_number' => '09171234567',
            'email' => 'new.vendor@example.com',
            'address' => 'Calapan City',
        ], $overrides);
    }

    private function submitRegistration(array $overrides = []): int
    {
        $this->post(route('vendor.register.submit'), $this->registrationData($overrides))
            ->assertRedirect(route('vendor.login'));

        return (int) DB::table('vendor_self_registration_requests')
            ->orderByDesc('request_id')
            ->value('request_id');
    }

    private function createVendor(
        string $status = 'Pending',
        ?string $email = null,
        ?string $accessCode = null
    ): int {
        return (int) DB::table('vendor')->insertGetId([
            'first_name' => 'Test',
            'last_name' => 'Vendor',
            'business_name' => 'Test Business',
            'contact_number' => '0917'.str_pad((string) (DB::table('vendor')->count() + 1), 7, '0', STR_PAD_LEFT),
            'email' => $email,
            'address' => 'Calapan City',
            'status' => $status,
            'access_code' => $accessCode ?? bin2hex(random_bytes(16)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createAdministrator(string $username, bool $isActive = true): int
    {
        return (int) DB::table('administrator')->insertGetId([
            'first_name' => 'Additional',
            'last_name' => 'Administrator',
            'username' => $username,
            'password_hash' => Hash::make('not-a-real-password'),
            'is_active' => $isActive,
        ]);
    }

    private function createAccount(string $status): array
    {
        $email = 'account-'.(DB::table('vendor')->count() + 1).'@example.com';
        $vendorId = $this->createVendor($status, $email);
        $account = VendorAccount::query()->create([
            'vendor_id' => $vendorId,
            'email' => $email,
            'password_hash' => null,
        ]);

        return [$vendorId, $account];
    }
}
