<?php

namespace Tests\Feature;

use App\Jobs\SendMarketStaffActivationEmail;
use App\Http\Controllers\Admin\MarketStaffController;
use App\Mail\MarketStaffActivationMail;
use App\Models\MarketStaff;
use App\Services\MarketStaffActivationService;
use App\Services\MarketStaffResponsibilityPreviewService;
use App\Support\MailTransportPolicy;
use Illuminate\Http\Request;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketStaffAuthenticationTest extends TestCase
{
    private int $administratorId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
            $table->boolean('is_active')->default(true);
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('email', 100)->nullable()->unique();
            $table->string('contact_number', 11)->nullable();
            $table->string('status', 20)->default('Active');
            $table->boolean('activation_required')->default(false);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('first_name', 50)->nullable();
            $table->string('last_name', 50)->nullable();
            $table->string('status', 20)->default('Pending');
        });

        Schema::create('vendor_approval_requests', function (Blueprint $table): void {
            $table->increments('request_id');
            $table->string('request_type', 20);
            $table->integer('staff_id');
            $table->integer('vendor_id')->nullable();
            $table->string('status', 20)->default('Pending');
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->integer('staff_id');
            $table->string('stall_number', 20);
            $table->string('stall_status', 30)->nullable();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id');
            $table->date('reservation_date');
            $table->string('reservation_status', 30)->default('Pending');
            $table->string('contract_finalization_status', 60)->nullable();
            $table->decimal('total_amount', 10, 2)->default(0);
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
            $table->integer('staff_id')->nullable();
            $table->string('request_status', 20)->default('Pending');
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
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

        Schema::create('delinquency_cases', function (Blueprint $table): void {
            $table->bigIncrements('case_id');
            $table->integer('vendor_id')->nullable();
            $table->integer('reservation_id');
            $table->string('case_status', 40)->default('Open');
            $table->integer('operational_staff_id')->nullable();
        });

        Schema::create('rental_summary_review_cycles', function (Blueprint $table): void {
            $table->bigIncrements('cycle_id');
            $table->integer('reservation_id');
            $table->unsignedInteger('cycle_number');
            $table->string('status', 50)->default('Awaiting Staff Endorsements');
        });

        $staffCredentialsMigration = require base_path(
            'database/migrations/2026_12_08_134300_add_login_credentials_to_market_staff_table.php'
        );
        $staffCredentialsMigration->up();
        Schema::table('market_staff', function (Blueprint $table): void {
            $table->timestamp('activated_at')->nullable();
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

            $table->foreign('staff_id')
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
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
            $table->string('username', 50)->nullable();
            $table->string('user_agent', 512)->nullable();
        });

        $this->administratorId = DB::table('administrator')->insertGetId([
            'first_name' => 'Morgan',
            'last_name' => 'Admin',
            'username' => 'market-admin',
            'password_hash' => Hash::make('Administrator123!'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('market_staff_activation_tokens');
        Schema::dropIfExists('market_staff_blocks');
        Schema::dropIfExists('rental_summary_review_cycles');
        Schema::dropIfExists('delinquency_cases');
        Schema::dropIfExists('vendor_approval_requests');
        Schema::dropIfExists('installment_schedule_items');
        Schema::dropIfExists('installment_schedule');
        Schema::dropIfExists('payment');
        Schema::dropIfExists('reservation_request_stall');
        Schema::dropIfExists('reservation_requests');
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('market_staff');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_active_staff_can_log_in_with_a_regenerated_separate_session(): void
    {
        $staffId = $this->createStaff('active.staff', 'ActiveStaff123!');

        $this->withSession([
            'admin_id' => $this->administratorId,
            'super_admin_id' => 999,
            'vendor_id' => 888,
        ]);
        $previousSessionId = app('session.store')->getId();

        $response = $this->post(route('market-staff.login.submit'), [
            'username' => 'ACTIVE.STAFF',
            'password' => 'ActiveStaff123!',
        ]);

        $response->assertRedirect(route('market-staff.password.edit'))
            ->assertSessionHas('market_staff_id', $staffId)
            ->assertSessionHas('admin_id', $this->administratorId)
            ->assertSessionHas('super_admin_id', 999)
            ->assertSessionHas('vendor_id', 888);

        $this->assertNotSame($previousSessionId, app('session.store')->getId());
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'market_staff',
            'actor_id' => $staffId,
            'username' => 'active.staff',
            'action' => 'login',
            'module' => 'Authentication',
        ]);
    }

    public function test_inactive_staff_and_invalid_credentials_cannot_log_in(): void
    {
        $this->createStaff('inactive.staff', 'InactiveStaff123!', 'Inactive');
        $activeStaffId = $this->createStaff('valid.staff', 'ValidStaff123!');

        $this->post(route('market-staff.login.submit'), [
            'username' => 'inactive.staff',
            'password' => 'InactiveStaff123!',
        ])->assertSessionHasErrors('username');

        $this->post(route('market-staff.login.submit'), [
            'username' => 'valid.staff',
            'password' => 'WrongPassword123!',
        ])->assertSessionHasErrors('username')
            ->assertSessionMissing('market_staff_id');

        $this->assertSame(2, DB::table('audit_logs')
            ->where('actor_type', 'market_staff')
            ->where('action', 'failed_login')
            ->count());
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'market_staff',
            'actor_id' => null,
            'username' => 'valid.staff',
            'action' => 'failed_login',
        ]);
        $this->assertNotNull(MarketStaff::find($activeStaffId));
        $this->assertStringNotContainsString(
            'WrongPassword123!',
            DB::table('audit_logs')->get()->toJson()
        );
    }

    public function test_staff_only_session_cannot_access_administrator_or_super_admin_routes(): void
    {
        $staffId = $this->createStaff('route.staff', 'RouteStaff123!', 'Active', false);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'));

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('super-admin.dashboard'))
            ->assertRedirect(route('super-admin.login'));

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('admin.market-staff.create'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_only_market_administrators_can_manage_staff_credentials(): void
    {
        $staffData = [
            'first_name' => 'Protected',
            'last_name' => 'Account',
            'status' => 'Active',
            'username' => 'protected.staff',
            'password' => 'Protected123!',
            'password_confirmation' => 'Protected123!',
        ];

        $this->post(route('admin.market-staff.store'), $staffData)
            ->assertRedirect(route('admin.login'));

        $this->withSession(['super_admin_id' => 999])
            ->post(route('admin.market-staff.store'), $staffData)
            ->assertRedirect(route('admin.login'));

        $this->assertDatabaseMissing('market_staff', [
            'username' => 'protected.staff',
        ]);
    }

    public function test_logout_invalidates_staff_authentication_without_clearing_other_role_sessions(): void
    {
        $staffId = $this->createStaff('logout.staff', 'LogoutStaff123!', 'Active', false);

        $this->withSession([
            'market_staff_id' => $staffId,
            'admin_id' => $this->administratorId,
            'super_admin_id' => 999,
            'vendor_id' => 888,
        ]);
        $previousSessionId = app('session.store')->getId();

        $this->post(route('market-staff.logout'))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionMissing('market_staff_id')
            ->assertSessionHas('admin_id', $this->administratorId)
            ->assertSessionHas('super_admin_id', 999)
            ->assertSessionHas('vendor_id', 888);

        $this->assertNotSame($previousSessionId, app('session.store')->getId());
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'market_staff',
            'actor_id' => $staffId,
            'action' => 'logout',
            'module' => 'Authentication',
        ]);
    }

    public function test_first_login_requires_password_change_before_dashboard_access(): void
    {
        $staffId = $this->createStaff('first.login', 'InitialStaff123!');

        $this->post(route('market-staff.login.submit'), [
            'username' => 'first.login',
            'password' => 'InitialStaff123!',
        ])->assertRedirect(route('market-staff.password.edit'));

        $this->get(route('market-staff.dashboard'))
            ->assertRedirect(route('market-staff.password.edit'));

        $this->get(route('market-staff.profile.edit'))
            ->assertRedirect(route('market-staff.password.edit'));

        $this->get(route('market-staff.vendors.index'))
            ->assertRedirect(route('market-staff.password.edit'));

        $this->get(route('market-staff.password.edit'))
            ->assertOk()
            ->assertSeeText('Change your password');

        $previousSessionId = app('session.store')->getId();

        $this->put(route('market-staff.password.update'), [
            'password' => 'ChangedStaff456!',
            'password_confirmation' => 'ChangedStaff456!',
        ])->assertRedirect(route('market-staff.dashboard'));

        $this->assertNotSame($previousSessionId, app('session.store')->getId());
        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staffId,
            'must_change_password' => false,
        ]);
        $this->assertTrue(Hash::check(
            'ChangedStaff456!',
            MarketStaff::findOrFail($staffId)->password_hash
        ));

        $this->get(route('market-staff.dashboard'))
            ->assertOk()
            ->assertSeeText('Assigned vendors');

        $this->post(route('market-staff.logout'))
            ->assertRedirect(route('market-staff.login'));

        $this->post(route('market-staff.login.submit'), [
            'username' => 'first.login',
            'password' => 'ChangedStaff456!',
        ])->assertRedirect(route('market-staff.dashboard'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'market_staff',
            'actor_id' => $staffId,
            'action' => 'password_changed',
            'module' => 'Authentication',
        ]);
    }

    public function test_admin_registration_generates_username_without_initial_password_and_preserves_legacy_setup(): void
    {
        Queue::fake();
        Mail::fake();

        $response = $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'New',
                'last_name' => 'Staff',
                'email' => 'new.staff@example.test',
                'status' => 'Active',
            ]);
        $response->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success', function (string $message): bool {
                return str_contains($message, 'marketstaff_0001');
            });

        $newStaff = MarketStaff::where('email', 'new.staff@example.test')->firstOrFail();
        $this->assertSame('marketstaff_0001', $newStaff->username);
        $this->assertNull($newStaff->password_hash);
        $this->assertTrue($newStaff->activation_required);
        $this->assertFalse($newStaff->must_change_password);
        Queue::assertPushed(SendMarketStaffActivationEmail::class, 1);

        $existingWithoutCredentials = MarketStaff::findOrFail(
            $this->createStaffRecord('Existing', 'NoLogin')
        );

        $this->withSession(['admin_id' => $this->administratorId])
            ->put(route('admin.market-staff.update', $existingWithoutCredentials), [
                'first_name' => 'Existing',
                'last_name' => 'NoLogin',
                'status' => 'Active',
                'username' => 'existing.staff',
                'password' => 'SetupStaff123!',
                'password_confirmation' => 'SetupStaff123!',
            ])
            ->assertRedirect(route('admin.market-staff.index'));

        $existingWithoutCredentials->refresh();
        $this->assertSame('existing.staff', $existingWithoutCredentials->username);
        $this->assertTrue($existingWithoutCredentials->must_change_password);
        $this->assertTrue(Hash::check('SetupStaff123!', $existingWithoutCredentials->password_hash));

        $this->withSession(['admin_id' => $this->administratorId])
            ->get(route('admin.market-staff.edit', $newStaff))
            ->assertOk()
            ->assertSeeText('marketstaff_0001')
            ->assertSeeText('The account is awaiting activation.')
            ->assertDontSee('Initial password');

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => $this->administratorId,
            'action' => 'staff_registered',
            'module' => 'Market Staff Management',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => $this->administratorId,
            'action' => 'credentials_configured',
            'module' => 'Market Staff Management',
        ]);
    }

    public function test_automatic_usernames_are_unique_and_avoid_preserved_usernames(): void
    {
        Queue::fake();
        Mail::fake();

        $this->createStaffRecord(
            'Legacy',
            'Collision',
            username: 'marketstaff_0002',
            passwordHash: Hash::make('LegacyStaff123!')
        );

        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'First',
                'last_name' => 'Account',
                'email' => 'first.account@example.test',
                'status' => 'Active',
            ])
            ->assertRedirect(route('admin.market-staff.index'));

        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'Second',
                'last_name' => 'Account',
                'email' => 'second.account@example.test',
                'status' => 'Active',
            ])
            ->assertRedirect(route('admin.market-staff.index'));

        $this->assertDatabaseHas('market_staff', [
            'email' => 'first.account@example.test',
            'username' => 'marketstaff_0002_1',
        ]);
        $this->assertDatabaseHas('market_staff', [
            'email' => 'second.account@example.test',
            'username' => 'marketstaff_0003',
        ]);
        $this->assertSame(
            DB::table('market_staff')->count(),
            DB::table('market_staff')->distinct()->count('username')
        );
    }

    public function test_new_staff_registration_rejects_manually_supplied_credentials(): void
    {
        Queue::fake();

        $this->withSession(['admin_id' => $this->administratorId])
            ->get(route('admin.market-staff.create'))
            ->assertOk()
            ->assertDontSee('Initial password')
            ->assertDontSee('Confirm initial password');

        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'Automatic',
                'last_name' => 'Credentials',
                'email' => 'auto.no.password@example.test',
                'status' => 'Active',
            ])
            ->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHasNoErrors();

        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'Manual',
                'last_name' => 'Credentials',
                'email' => 'manual.credentials@example.test',
                'status' => 'Active',
                'username' => 'manual.staff',
                'password' => 'ManualStaff123!',
                'password_confirmation' => 'ManualStaff123!',
            ])
            ->assertSessionHasErrors(['username', 'password', 'password_confirmation']);

        $this->assertDatabaseMissing('market_staff', [
            'email' => 'manual.credentials@example.test',
        ]);
    }

    public function test_sync_activation_delivery_reports_success_only_after_mail_transport_accepts_it(): void
    {
        config([
            'queue.default' => 'sync',
            'mail.default' => 'smtp',
        ]);
        Mail::fake();

        $response = $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'Sync',
                'last_name' => 'Delivery',
                'email' => 'sync.delivery@example.test',
                'status' => 'Active',
            ]);

        $response->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success', function (string $message): bool {
                return str_contains($message, 'accepted by the configured mail transport')
                    && ! str_contains($message, 'queued for delivery');
            });

        $staff = MarketStaff::query()
            ->where('email', 'sync.delivery@example.test')
            ->firstOrFail();

        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'sent',
        ]);
        Mail::assertSent(MarketStaffActivationMail::class, 1);
    }

    public function test_sync_activation_delivery_failure_is_reported_without_claiming_success(): void
    {
        config(['queue.default' => 'sync']);
        config(['mail.default' => 'smtp']);
        $pendingMail = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $pendingMail->shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('SMTP transport unavailable.'));
        Mail::shouldReceive('to')
            ->once()
            ->with('sync.failure@example.test')
            ->andReturn($pendingMail);

        $response = $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'Sync',
                'last_name' => 'Failure',
                'email' => 'sync.failure@example.test',
                'status' => 'Active',
            ]);

        $response->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('warning', function (string $message): bool {
                return str_contains($message, 'mail transport outcome is unknown')
                    && ! str_contains($message, 'accepted by the configured mail transport');
            });

        $staff = MarketStaff::query()
            ->where('email', 'sync.failure@example.test')
            ->firstOrFail();

        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'unconfirmed',
        ]);
    }

    public function test_queued_activation_delivery_is_not_reported_as_already_sent(): void
    {
        Queue::fake();

        $response = $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'Queued',
                'last_name' => 'Delivery',
                'email' => 'queued.delivery@example.test',
                'status' => 'Active',
            ]);

        $response->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success', function (string $message): bool {
                return str_contains($message, 'queued for delivery')
                    && str_contains($message, 'not yet confirmed')
                    && ! str_contains($message, 'accepted by the configured mail transport');
            });

        $staff = MarketStaff::query()
            ->where('email', 'queued.delivery@example.test')
            ->firstOrFail();

        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'queued',
        ]);
        Queue::assertPushed(SendMarketStaffActivationEmail::class, 1);
    }

    public function test_inactive_staff_receives_no_activation_email_until_admin_activates_the_account(): void
    {
        Queue::fake();
        Mail::fake();

        $staff = $this->registerStaffAccount(
            'inactive.approval@example.test',
            'Inactive'
        );

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        $this->assertDatabaseMissing('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
        ]);

        $this->withSession(['admin_id' => $this->administratorId])
            ->patch(route('admin.market-staff.status', $staff))
            ->assertRedirect();

        Queue::assertPushed(SendMarketStaffActivationEmail::class, 1);
        $this->assertSame('Active', $staff->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_editing_inactive_pending_staff_to_active_queues_activation(): void
    {
        Queue::fake();
        $staff = $this->registerStaffAccount(
            'edit.reactivation@example.test',
            'Inactive'
        );

        $this->withSession(['admin_id' => $this->administratorId])
            ->put(route('admin.market-staff.update', $staff), [
                'first_name' => 'Inactive',
                'last_name' => 'Staff',
                'email' => 'edit.reactivation@example.test',
                'status' => 'Active',
            ])
            ->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success', function (string $message): bool {
                return str_contains($message, 'queued for delivery');
            });

        Queue::assertPushed(SendMarketStaffActivationEmail::class, 1);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'queued',
        ]);
    }

    public function test_stale_admin_edit_cannot_deactivate_reactivated_staff_during_delivery(): void
    {
        Queue::fake();
        $staff = $this->registerStaffAccount(
            'stale.edit.reactivation@example.test',
            'Inactive'
        );
        $staleRouteModel = $staff->fresh();

        $this->from(route('admin.market-staff.index'))
            ->withSession(['admin_id' => $this->administratorId])
            ->patch(route('admin.market-staff.status', $staff))
            ->assertRedirect(route('admin.market-staff.index'));

        $staff->refresh();
        $this->assertSame('Active', $staff->status);

        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $tokenHash = hash('sha256', $job->token);
        $activationId = (int) DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->value('activation_id');
        $activation = app(MarketStaffActivationService::class);
        $lease = $activation->claimDelivery($activationId, $tokenHash);
        $this->assertNotNull($lease);
        $this->assertTrue($activation->beginSmtpDelivery(
            $activationId,
            $tokenHash,
            $lease['owner'],
            $staff->email
        ));

        $request = Request::create('/admin/market-staff/'.$staff->staff_id, 'PUT', [
            'first_name' => $staff->first_name,
            'last_name' => $staff->last_name,
            'email' => $staff->email,
            'status' => 'Inactive',
        ]);
        $request->setLaravelSession($this->app['session.store']);
        $request->session()->put('admin_id', $this->administratorId);

        app(MarketStaffController::class)->update(
            $request,
            $staleRouteModel,
            $activation,
            app(MarketStaffResponsibilityPreviewService::class)
        );

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staff->staff_id,
            'status' => 'Active',
        ]);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $activationId,
            'delivery_status' => 'sending',
            'delivery_lease_owner' => $lease['owner'],
        ]);
    }

    public function test_activation_email_contains_the_generated_username_and_only_a_hashed_token_is_persisted(): void
    {
        Queue::fake();
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $staff = $this->registerStaffAccount('activate.me@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $this->assertInstanceOf(SendMarketStaffActivationEmail::class, $job);

        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));

        Mail::assertSent(MarketStaffActivationMail::class, 1);
        $mail = Mail::sent(MarketStaffActivationMail::class)->first();
        $this->assertSame($staff->full_name, $mail->staffName);
        $this->assertSame('marketstaff_0001', $mail->username);
        $this->assertStringContainsString('activate.me@example.test', $mail->to[0]['address']);

        $activationPath = parse_url($mail->activationUrl, PHP_URL_PATH);
        $this->assertMatchesRegularExpression('#/activate/[a-f0-9]{64}$#', $activationPath);
        preg_match('#/activate/([a-f0-9]{64})$#', $activationPath, $matches);
        $token = $matches[1];

        $challenge = DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->first();
        $this->assertSame(hash('sha256', $token), $challenge->token_hash);
        $this->assertSame('sent', $challenge->delivery_status);
        $this->assertNotNull($challenge->sent_at);
        $this->assertStringNotContainsString(
            $token,
            DB::table('market_staff_activation_tokens')->get()->toJson()
        );

        $this->get(route('market-staff.activation.form', ['token' => $token]))
            ->assertOk()
            ->assertSeeText('Create your password');
    }

    public function test_valid_activation_creates_password_allows_login_and_token_cannot_be_reused(): void
    {
        Queue::fake();
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $staff = $this->registerStaffAccount('activated.staff@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));
        $mail = Mail::sent(MarketStaffActivationMail::class)->first();
        preg_match(
            '#/activate/([a-f0-9]{64})$#',
            parse_url($mail->activationUrl, PHP_URL_PATH),
            $matches
        );
        $token = $matches[1];

        $passwordData = [
            'password' => 'ActivatedStaff123!',
            'password_confirmation' => 'ActivatedStaff123!',
        ];

        $this->post(route('market-staff.activation.submit', ['token' => $token]), $passwordData)
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionHas('success');

        $staff->refresh();
        $this->assertFalse($staff->activation_required);
        $this->assertNotNull($staff->activated_at);
        $this->assertTrue(Hash::check('ActivatedStaff123!', $staff->password_hash));
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'consumed',
        ]);

        $this->post(route('market-staff.login.submit'), [
            'username' => $staff->username,
            'password' => 'ActivatedStaff123!',
        ])->assertRedirect(route('market-staff.dashboard'))
            ->assertSessionHas('market_staff_id', $staff->staff_id);

        $this->get(route('market-staff.activation.form', ['token' => $token]))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionHasErrors('activation');

        $this->post(route('market-staff.activation.submit', ['token' => $token]), $passwordData)
            ->assertSessionHasErrors('activation');
    }

    public function test_resending_activation_replaces_the_only_valid_token(): void
    {
        Queue::fake();
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $staff = $this->registerStaffAccount('resend.staff@example.test');
        Queue::pushed(SendMarketStaffActivationEmail::class)
            ->first()
            ->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));
        $firstMail = Mail::sent(MarketStaffActivationMail::class)->first();
        preg_match(
            '#/activate/([a-f0-9]{64})$#',
            parse_url($firstMail->activationUrl, PHP_URL_PATH),
            $matches
        );
        $previousToken = $matches[1];
        $previousHash = hash('sha256', $previousToken);

        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.activation.resend', $staff))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(
            1,
            DB::table('market_staff_activation_tokens')
                ->where('staff_id', $staff->staff_id)
                ->count()
        );
        $this->assertNotSame(
            $previousHash,
            DB::table('market_staff_activation_tokens')
                ->where('staff_id', $staff->staff_id)
                ->value('token_hash')
        );

        $this->get(route('market-staff.activation.form', ['token' => $previousToken]))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionHasErrors('activation');

        Queue::pushed(SendMarketStaffActivationEmail::class)
            ->last()
            ->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));
        Mail::assertSentTimes(MarketStaffActivationMail::class, 2);
    }

    public function test_invalid_and_expired_activation_tokens_are_rejected(): void
    {
        Queue::fake();
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $this->get(route('market-staff.activation.form', [
            'token' => str_repeat('a', 64),
        ]))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionHasErrors('activation');

        $staff = $this->registerStaffAccount('expired.staff@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));
        $mail = Mail::sent(MarketStaffActivationMail::class)->first();
        preg_match(
            '#/activate/([a-f0-9]{64})$#',
            parse_url($mail->activationUrl, PHP_URL_PATH),
            $matches
        );
        $token = $matches[1];

        DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->update(['expires_at' => now()->subSecond()]);

        $this->get(route('market-staff.activation.form', ['token' => $token]))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionHasErrors('activation');

        $this->post(route('market-staff.activation.submit', ['token' => $token]), [
            'password' => 'ExpiredStaff123!',
            'password_confirmation' => 'ExpiredStaff123!',
        ])->assertSessionHasErrors('activation');

        $this->withSession(['admin_id' => $this->administratorId])
            ->get(route('admin.market-staff.show', $staff))
            ->assertOk()
            ->assertSeeText('Expired')
            ->assertSeeText('Retry activation email');
    }

    public function test_expired_queued_activation_job_is_skipped_and_can_be_resent(): void
    {
        Queue::fake();
        Mail::fake();

        $staff = $this->registerStaffAccount('expired.queued@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $tokenHash = hash('sha256', $job->token);

        DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->update(['expires_at' => now()->subSecond()]);

        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));

        Mail::assertNothingSent();
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'token_hash' => $tokenHash,
            'delivery_status' => 'expired',
        ]);

        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.activation.resend', $staff))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'queued',
        ]);
        $this->assertNotSame(
            $tokenHash,
            DB::table('market_staff_activation_tokens')
                ->where('staff_id', $staff->staff_id)
                ->value('token_hash')
        );
    }

    public function test_email_change_invalidates_queued_job_and_old_job_cannot_change_new_status(): void
    {
        Queue::fake();
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $staff = $this->registerStaffAccount('before.change@example.test');
        $oldJob = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $oldHash = hash('sha256', $oldJob->token);

        $this->withSession(['admin_id' => $this->administratorId])
            ->put(route('admin.market-staff.update', $staff), [
                'first_name' => 'Activation',
                'last_name' => 'Test',
                'email' => 'after.change@example.test',
                'status' => 'Active',
            ])
            ->assertRedirect(route('admin.market-staff.index'));

        $newHash = DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->value('token_hash');
        $this->assertNotSame($oldHash, $newHash);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'token_hash' => $newHash,
            'delivery_status' => 'queued',
        ]);

        $oldJob->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));
        $oldJob->failed(new \RuntimeException('Old activation attempt.'));

        Mail::assertNothingSent();
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'token_hash' => $newHash,
            'delivery_status' => 'queued',
        ]);

        Queue::pushed(SendMarketStaffActivationEmail::class)
            ->last()
            ->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));

        Mail::assertSent(MarketStaffActivationMail::class, 1);
        $mail = Mail::sent(MarketStaffActivationMail::class)->first();
        $this->assertSame('after.change@example.test', $mail->to[0]['address']);
    }

    public function test_email_change_is_rejected_while_activation_delivery_lease_is_active(): void
    {
        Queue::fake();
        Mail::fake();

        $staff = $this->registerStaffAccount('lease.active@example.test');
        DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->update([
                'delivery_status' => 'sending',
                'last_attempted_at' => now(),
                'delivery_lease_owner' => '01234567-89ab-4cde-8fab-0123456789ab',
                'delivery_lease_token_hash' => DB::table('market_staff_activation_tokens')
                    ->where('staff_id', $staff->staff_id)
                    ->value('token_hash'),
                'delivery_lease_recipient' => 'lease.active@example.test',
                'delivery_lease_expires_at' => now()->addMinutes(2),
            ]);

        $this->withSession(['admin_id' => $this->administratorId])
            ->put(route('admin.market-staff.update', $staff), [
                'first_name' => 'Activation',
                'last_name' => 'Test',
                'email' => 'lease.changed@example.test',
                'status' => 'Active',
            ])
            ->assertSessionHasErrors('email');

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staff->staff_id,
            'email' => 'lease.active@example.test',
        ]);
        Queue::assertPushedTimes(SendMarketStaffActivationEmail::class, 1);
        Mail::assertNothingSent();
    }

    public function test_delivery_lease_has_a_unique_owner_and_stale_owner_cannot_mutate_it(): void
    {
        Queue::fake();

        $staff = $this->registerStaffAccount('lease.owner@example.test');
        $challenge = DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->first();
        $tokenHash = $challenge->token_hash;
        $activation = app(MarketStaffActivationService::class);
        $firstLease = $activation->claimDelivery((int) $challenge->activation_id, $tokenHash);

        $this->assertNotNull($firstLease);
        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
            $firstLease['owner']
        );
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challenge->activation_id,
            'delivery_lease_owner' => $firstLease['owner'],
            'delivery_lease_token_hash' => $tokenHash,
            'delivery_lease_recipient' => 'lease.owner@example.test',
        ]);

        DB::table('market_staff_activation_tokens')
            ->where('activation_id', $challenge->activation_id)
            ->update(['delivery_lease_expires_at' => now()->subSecond()]);

        $secondLease = $activation->claimDelivery((int) $challenge->activation_id, $tokenHash);
        $this->assertNotNull($secondLease);
        $this->assertNotSame($firstLease['owner'], $secondLease['owner']);

        $this->assertFalse($activation->releaseBeforeSmtp(
            (int) $challenge->activation_id,
            $tokenHash,
            $firstLease['owner'],
            'lease.owner@example.test',
            true
        ));
        $this->assertFalse($activation->beginSmtpDelivery(
            (int) $challenge->activation_id,
            $tokenHash,
            $firstLease['owner'],
            'lease.owner@example.test'
        ));
        $this->assertTrue($activation->beginSmtpDelivery(
            (int) $challenge->activation_id,
            $tokenHash,
            $secondLease['owner'],
            'lease.owner@example.test'
        ));
        $this->assertFalse($activation->markDeliverySent(
            (int) $challenge->activation_id,
            $tokenHash,
            $firstLease['owner'],
            'lease.owner@example.test'
        ));
        $this->assertFalse($activation->markDeliveryUnconfirmed(
            (int) $challenge->activation_id,
            $tokenHash,
            $firstLease['owner'],
            'lease.owner@example.test',
            'Stale attempt.'
        ));
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challenge->activation_id,
            'delivery_lease_owner' => $secondLease['owner'],
            'delivery_status' => 'sending',
        ]);
        $this->assertTrue($activation->markDeliverySent(
            (int) $challenge->activation_id,
            $tokenHash,
            $secondLease['owner'],
            'lease.owner@example.test'
        ));
    }

    public function test_superseded_job_cannot_send_when_a_different_owner_holds_the_lease(): void
    {
        Queue::fake();
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $this->registerStaffAccount('stale.owner@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $tokenHash = hash('sha256', $job->token);
        $challengeId = (int) DB::table('market_staff_activation_tokens')
            ->where('token_hash', $tokenHash)
            ->value('activation_id');
        $lease = app(MarketStaffActivationService::class)
            ->claimDelivery($challengeId, $tokenHash);

        $this->assertNotNull($lease);
        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));

        Mail::assertNothingSent();
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challengeId,
            'delivery_lease_owner' => $lease['owner'],
            'delivery_status' => 'processing',
        ]);
    }

    public function test_activation_link_near_expiry_cannot_enter_smtp_delivery(): void
    {
        Queue::fake();
        $staff = $this->registerStaffAccount('near.expiry@example.test');
        $challenge = DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->first();
        $activation = app(MarketStaffActivationService::class);
        $lease = $activation->claimDelivery(
            (int) $challenge->activation_id,
            $challenge->token_hash
        );

        $this->assertNotNull($lease);
        DB::table('market_staff_activation_tokens')
            ->where('activation_id', $challenge->activation_id)
            ->update(['expires_at' => now()->addSeconds(10)]);

        $this->assertFalse($activation->beginSmtpDelivery(
            (int) $challenge->activation_id,
            $challenge->token_hash,
            $lease['owner'],
            $staff->email
        ));
        $this->assertFalse($activation->releaseBeforeSmtp(
            (int) $challenge->activation_id,
            $challenge->token_hash,
            'ffffffff-ffff-4fff-8fff-ffffffffffff',
            $staff->email,
            false
        ));

        config(['mail.default' => 'smtp']);
        $pendingMail = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $pendingMail->shouldReceive('send')->never();
        Mail::shouldReceive('to')
            ->once()
            ->with($staff->email)
            ->andReturn($pendingMail);

        $activationSpy = \Mockery::mock(MarketStaffActivationService::class)->makePartial();
        $activationSpy->shouldReceive('claimDelivery')
            ->once()
            ->andReturn($lease);
        $activationSpy->shouldReceive('beginSmtpDelivery')
            ->once()
            ->with(
                (int) $challenge->activation_id,
                $challenge->token_hash,
                $lease['owner'],
                $staff->email
            )
            ->passthru();
        $activationSpy->shouldReceive('releaseBeforeSmtp')
            ->once()
            ->with(
                (int) $challenge->activation_id,
                $challenge->token_hash,
                $lease['owner'],
                $staff->email,
                false
            )
            ->passthru();

        Queue::pushed(SendMarketStaffActivationEmail::class)
            ->first()
            ->handle(app(MailTransportPolicy::class), $activationSpy);

        $this->assertFalse($activation->releaseBeforeSmtp(
            (int) $challenge->activation_id,
            $challenge->token_hash,
            $lease['owner'],
            $staff->email,
            false
        ));
        $this->assertFalse($activation->releaseBeforeSmtp(
            (int) $challenge->activation_id,
            $challenge->token_hash,
            $lease['owner'],
            $staff->email,
            false
        ));
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challenge->activation_id,
            'delivery_status' => 'failed',
            'delivery_lease_owner' => null,
        ]);
    }

    public function test_duplicate_claim_preserves_live_sending_lease_after_challenge_expiry(): void
    {
        Queue::fake();
        $staff = $this->registerStaffAccount('expired.while.sending@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $tokenHash = hash('sha256', $job->token);
        $challenge = DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->first();
        $activation = app(MarketStaffActivationService::class);
        $lease = $activation->claimDelivery((int) $challenge->activation_id, $tokenHash);

        $this->assertNotNull($lease);
        $this->assertTrue($activation->beginSmtpDelivery(
            (int) $challenge->activation_id,
            $tokenHash,
            $lease['owner'],
            $staff->email
        ));

        DB::table('market_staff_activation_tokens')
            ->where('activation_id', $challenge->activation_id)
            ->update(['expires_at' => now()->subSecond()]);

        $this->assertNull(
            $activation->claimDelivery((int) $challenge->activation_id, $tokenHash)
        );
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challenge->activation_id,
            'delivery_status' => 'sending',
            'delivery_lease_owner' => $lease['owner'],
        ]);

        try {
            $activation->updateProfileContactDetails(
                $staff,
                'expired.while.sending.changed@example.test',
                null
            );
            $this->fail('A live SMTP lease must block a profile email change.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->withSession(['admin_id' => $this->administratorId])
            ->patch(route('admin.market-staff.status', $staff))
            ->assertRedirect(route('admin.market-staff.show', $staff))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staff->staff_id,
            'email' => 'expired.while.sending@example.test',
            'status' => 'Active',
        ]);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challenge->activation_id,
            'delivery_status' => 'sending',
            'delivery_lease_owner' => $lease['owner'],
        ]);
    }

    public function test_expired_sending_lease_becomes_unconfirmed_and_resend_uses_a_fresh_token(): void
    {
        Queue::fake();

        $staff = $this->registerStaffAccount('lease.recovery@example.test');
        $challenge = DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->first();
        $tokenHash = $challenge->token_hash;
        $activation = app(MarketStaffActivationService::class);
        $lease = $activation->claimDelivery((int) $challenge->activation_id, $tokenHash);
        $this->assertNotNull($lease);
        $this->assertTrue($activation->beginSmtpDelivery(
            (int) $challenge->activation_id,
            $tokenHash,
            $lease['owner'],
            $staff->email
        ));

        DB::table('market_staff_activation_tokens')
            ->where('activation_id', $challenge->activation_id)
            ->update(['delivery_lease_expires_at' => now()->subSecond()]);

        $this->assertNull($activation->claimDelivery((int) $challenge->activation_id, $tokenHash));
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challenge->activation_id,
            'delivery_status' => 'unconfirmed',
            'delivery_lease_owner' => null,
        ]);
        $this->assertFalse($activation->markDeliverySent(
            (int) $challenge->activation_id,
            $tokenHash,
            $lease['owner'],
            $staff->email
        ));

        $activation->retry($staff);
        $this->assertNotSame(
            $tokenHash,
            DB::table('market_staff_activation_tokens')
                ->where('activation_id', $challenge->activation_id)
                ->value('token_hash')
        );
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challenge->activation_id,
            'delivery_status' => 'queued',
            'delivery_lease_owner' => null,
        ]);
    }

    public function test_profile_email_change_is_centralized_and_does_not_reactivate_activated_staff(): void
    {
        $staffId = $this->createStaff(
            'profile.activated',
            'ActivatedStaff123!',
            'Active',
            false
        );
        DB::table('market_staff')
            ->where('staff_id', $staffId)
            ->update([
                'email' => 'activated.before@example.test',
                'activation_required' => false,
                'activated_at' => now(),
            ]);

        $this->withSession(['market_staff_id' => $staffId])
            ->put(route('market-staff.profile.update'), [
                'email' => 'activated.after@example.test',
                'contact_number' => '09123456789',
            ])
            ->assertRedirect(route('market-staff.profile.edit'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staffId,
            'email' => 'activated.after@example.test',
            'activation_required' => false,
        ]);
        $this->assertNotNull(
            DB::table('market_staff')->where('staff_id', $staffId)->value('activated_at')
        );
        $this->assertDatabaseMissing('market_staff_activation_tokens', [
            'staff_id' => $staffId,
        ]);
    }

    public function test_profile_email_change_uses_activation_coordination_for_pending_staff(): void
    {
        Queue::fake();
        $staff = $this->registerStaffAccount('pending.profile.before@example.test');
        $oldJob = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $oldHash = hash('sha256', $oldJob->token);

        $status = app(MarketStaffActivationService::class)->updateProfileContactDetails(
            $staff,
            'pending.profile.after@example.test',
            null
        );

        $this->assertSame('queued', $status);
        $newHash = DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->value('token_hash');
        $this->assertNotSame($oldHash, $newHash);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'token_hash' => $newHash,
            'delivery_status' => 'queued',
        ]);
    }

    public function test_profile_email_change_cannot_supersede_an_active_activation_lease(): void
    {
        Queue::fake();
        $staff = $this->registerStaffAccount('profile.lease.before@example.test');
        $challenge = DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->first();
        DB::table('market_staff_activation_tokens')
            ->where('activation_id', $challenge->activation_id)
            ->update([
                'delivery_status' => 'sending',
                'delivery_lease_owner' => '21234567-89ab-4cde-8fab-0123456789ab',
                'delivery_lease_token_hash' => $challenge->token_hash,
                'delivery_lease_recipient' => 'profile.lease.before@example.test',
                'delivery_lease_expires_at' => now()->addMinutes(2),
            ]);

        try {
            app(MarketStaffActivationService::class)->updateProfileContactDetails(
                $staff,
                'profile.lease.after@example.test',
                null
            );
            $this->fail('A profile email change must not supersede a live delivery lease.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staff->staff_id,
            'email' => 'profile.lease.before@example.test',
        ]);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'activation_id' => $challenge->activation_id,
            'delivery_status' => 'sending',
            'delivery_lease_owner' => '21234567-89ab-4cde-8fab-0123456789ab',
        ]);
    }

    public function test_admin_email_change_during_smtp_is_blocked_without_holding_a_database_lock(): void
    {
        Queue::fake();
        config(['mail.default' => 'smtp']);

        $staff = $this->registerStaffAccount('smtp.race@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $send = function () use ($staff): void {
            $this->withSession(['admin_id' => $this->administratorId])
                ->put(route('admin.market-staff.update', $staff), [
                    'first_name' => 'Activation',
                    'last_name' => 'Test',
                    'email' => 'smtp.race.changed@example.test',
                    'status' => 'Active',
                ])
                ->assertSessionHasErrors('email');
        };
        $pendingMail = new class($send) {
            public function __construct(private \Closure $send) {}

            public function send(MarketStaffActivationMail $mail): void
            {
                ($this->send)();
            }
        };
        Mail::shouldReceive('to')
            ->once()
            ->with($staff->email)
            ->andReturn($pendingMail);

        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staff->staff_id,
            'email' => 'smtp.race@example.test',
        ]);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'sent',
            'delivery_lease_owner' => null,
        ]);
    }

    public function test_mail_configuration_enforces_smtp_and_queue_timeout_margins(): void
    {
        config(['mail.mailers.smtp.timeout' => 20]);

        $activation = app(MarketStaffActivationService::class);
        $job = new SendMarketStaffActivationEmail(1, str_repeat('a', 64));

        $this->assertSame(60, $job->timeout);
        $this->assertSame(20, config('mail.mailers.smtp.timeout'));
        $activation->assertDeliveryRuntimeConfiguration();

        config([
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => 89,
        ]);

        try {
            $activation->assertDeliveryRuntimeConfiguration();
            $this->fail('An unsafe retry_after override must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('retry_after', $exception->getMessage());
        }

        config([
            'queue.default' => 'sync',
            'mail.mailers.smtp.timeout' => 21,
        ]);

        try {
            $activation->assertDeliveryRuntimeConfiguration();
            $this->fail('An SMTP timeout without cleanup margin must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('SMTP timeout', $exception->getMessage());
        }
    }

    public function test_ambiguous_smtp_failure_is_unconfirmed_and_same_job_is_not_retried(): void
    {
        Queue::fake();
        config(['mail.default' => 'smtp']);

        $staff = $this->registerStaffAccount('ambiguous.smtp@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $sendCount = 0;
        $pendingMail = new class(function () use (&$sendCount): void {
            $sendCount++;

            throw new \RuntimeException('Transport result is ambiguous.');
        }) {
            public function __construct(private \Closure $send) {}

            public function send(MarketStaffActivationMail $mail): void
            {
                ($this->send)();
            }
        };
        Mail::shouldReceive('to')
            ->once()
            ->with($staff->email)
            ->andReturn($pendingMail);

        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));
        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));

        $this->assertSame(1, $sendCount);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'unconfirmed',
            'delivery_lease_owner' => null,
        ]);

        $oldHash = hash('sha256', $job->token);
        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.activation.resend', $staff))
            ->assertRedirect()
            ->assertSessionHas('success', function (string $message): bool {
                return str_contains($message, 'queued for delivery')
                    && str_contains($message, 'Previously issued links are no longer valid.');
            });
        $this->assertNotSame(
            $oldHash,
            DB::table('market_staff_activation_tokens')
                ->where('staff_id', $staff->staff_id)
                ->value('token_hash')
        );
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'queued',
            'delivery_lease_owner' => null,
        ]);
        Queue::assertPushedTimes(SendMarketStaffActivationEmail::class, 2);
    }

    public function test_deactivated_staff_invalidates_queued_activation_job(): void
    {
        Queue::fake();
        Mail::fake();

        $staff = $this->registerStaffAccount('deactivated.queued@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();

        $this->withSession(['admin_id' => $this->administratorId])
            ->patch(route('admin.market-staff.status', $staff))
            ->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staff->staff_id,
            'status' => 'Inactive',
        ]);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'invalidated',
        ]);

        $job->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));

        Mail::assertNothingSent();
    }

    public function test_deactivation_is_rejected_while_activation_delivery_lease_is_active(): void
    {
        Queue::fake();

        $staff = $this->registerStaffAccount('deactivation.lease@example.test');
        DB::table('market_staff_activation_tokens')
            ->where('staff_id', $staff->staff_id)
            ->update([
                'delivery_status' => 'sending',
                'last_attempted_at' => now(),
                'delivery_lease_owner' => '11234567-89ab-4cde-8fab-0123456789ab',
                'delivery_lease_token_hash' => DB::table('market_staff_activation_tokens')
                    ->where('staff_id', $staff->staff_id)
                    ->value('token_hash'),
                'delivery_lease_recipient' => 'deactivation.lease@example.test',
                'delivery_lease_expires_at' => now()->addMinutes(2),
            ]);

        $this->withSession(['admin_id' => $this->administratorId])
            ->patch(route('admin.market-staff.status', $staff))
            ->assertRedirect(route('admin.market-staff.show', $staff))
            ->assertSessionHas('error', function (string $message): bool {
                return str_contains($message, 'activation email is still being delivered');
            });

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staff->staff_id,
            'status' => 'Active',
        ]);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'sending',
        ]);
    }

    public function test_unactivated_staff_cannot_log_in_and_email_failure_can_be_retried(): void
    {
        Queue::fake();
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $staff = $this->registerStaffAccount('retry.staff@example.test');
        $job = Queue::pushed(SendMarketStaffActivationEmail::class)->first();
        $tokenHash = hash('sha256', $job->token);

        $this->post(route('market-staff.login.submit'), [
            'username' => $staff->username,
            'password' => 'AnyPassword123!',
        ])->assertSessionHasErrors('username')
            ->assertSessionMissing('market_staff_id');

        $this->withSession(['market_staff_id' => $staff->staff_id])
            ->get(route('market-staff.dashboard'))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionMissing('market_staff_id');

        $job->failed(new \RuntimeException('Transport failure.'));

        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'token_hash' => $tokenHash,
            'delivery_status' => 'failed',
            'last_delivery_error' => 'Activation email could not be delivered. An Admin can retry activation.',
        ]);
        $this->assertStringNotContainsString(
            $job->token,
            DB::table('market_staff_activation_tokens')->get()->toJson()
        );

        $this->withSession(['admin_id' => $this->administratorId])
            ->get(route('admin.market-staff.show', $staff))
            ->assertOk()
            ->assertSeeText('Activation email could not be delivered. An Admin can retry activation.')
            ->assertSeeText('Retry activation email');

        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.activation.resend', $staff))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'queued',
            'delivery_attempts' => 0,
        ]);
        $this->assertNotSame(
            $tokenHash,
            DB::table('market_staff_activation_tokens')
                ->where('staff_id', $staff->staff_id)
                ->value('token_hash')
        );
        Queue::assertPushedTimes(SendMarketStaffActivationEmail::class, 2);

        $retryJob = Queue::pushed(SendMarketStaffActivationEmail::class)->last();
        $retryJob->handle(app(MailTransportPolicy::class), app(MarketStaffActivationService::class));
        Mail::assertSent(MarketStaffActivationMail::class, 1);
        $this->assertDatabaseHas('market_staff_activation_tokens', [
            'staff_id' => $staff->staff_id,
            'delivery_status' => 'sent',
            'delivery_attempts' => 1,
        ]);
    }

    public function test_password_reset_forces_first_login_change_and_hashes_are_not_rendered(): void
    {
        $staffId = $this->createStaff('reset.staff', 'BeforeReset123!', 'Active', false);
        $staff = MarketStaff::findOrFail($staffId);
        $passwordHash = $staff->password_hash;

        $this->withSession(['admin_id' => $this->administratorId])
            ->get(route('admin.market-staff.edit', $staff))
            ->assertOk()
            ->assertDontSee($passwordHash)
            ->assertDontSee('BeforeReset123!')
            ->assertSeeText('Configured')
            ->assertSeeText('Not required');

        $this->get(route('admin.market-staff.index'))
            ->assertOk()
            ->assertDontSee($passwordHash)
            ->assertSeeText('Ready to sign in');

        $this->put(route('admin.market-staff.update', $staff), [
            'first_name' => 'Staff',
            'last_name' => 'Member',
            'status' => 'Active',
            'password' => 'AfterReset456!',
            'password_confirmation' => 'AfterReset456!',
        ])->assertRedirect(route('admin.market-staff.index'));

        $this->post(route('market-staff.login.submit'), [
            'username' => 'reset.staff',
            'password' => 'AfterReset456!',
        ])->assertRedirect(route('market-staff.password.edit'));

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => $staffId,
            'must_change_password' => true,
        ]);
    }

    public function test_deactivated_staff_session_is_rejected_on_the_next_protected_request(): void
    {
        $staffId = $this->createStaff('deactivated.staff', 'Deactivated123!', 'Active', false);

        $this->withSession(['market_staff_id' => $staffId])
            ->get(route('market-staff.dashboard'))
            ->assertOk();

        DB::table('market_staff')
            ->where('staff_id', $staffId)
            ->update(['status' => 'Inactive']);

        $this->get(route('market-staff.dashboard'))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionMissing('market_staff_id');
    }

    private function registerStaffAccount(
        string $email,
        string $status = 'Active'
    ): MarketStaff {
        $this->withSession(['admin_id' => $this->administratorId])
            ->post(route('admin.market-staff.store'), [
                'first_name' => 'Activation',
                'last_name' => 'Test',
                'email' => $email,
                'status' => $status,
            ])
            ->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success');

        return MarketStaff::query()
            ->where('email', $email)
            ->firstOrFail();
    }

    private function createStaff(
        string $username,
        string $password,
        string $status = 'Active',
        bool $mustChangePassword = true
    ): int {
        return $this->createStaffRecord(
            'Test',
            'Staff',
            $status,
            $username,
            Hash::make($password),
            $mustChangePassword
        );
    }

    private function createStaffRecord(
        string $firstName,
        string $lastName,
        string $status = 'Active',
        ?string $username = null,
        ?string $passwordHash = null,
        bool $mustChangePassword = false
    ): int {
        return DB::table('market_staff')->insertGetId([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'status' => $status,
            'username' => $username,
            'password_hash' => $passwordHash,
            'must_change_password' => $mustChangePassword,
        ]);
    }
}
