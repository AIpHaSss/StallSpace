<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SuperAdminAuthenticationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $superAdminsMigration = require base_path(
            'database/migrations/2026_12_08_000001_create_super_admins_table.php'
        );
        $superAdminsMigration->up();

        $auditLogsMigration = require base_path(
            'database/migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditLogsMigration->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('super_admins');

        parent::tearDown();
    }

    public function test_super_admin_can_sign_in_and_out_without_clearing_other_portal_sessions(): void
    {
        $superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'sam-owner',
            'password_hash' => Hash::make('a-secure-password'),
            'is_active' => true,
        ]);
        $passwordHash = DB::table('super_admins')
            ->where('super_admin_id', $superAdminId)
            ->value('password_hash');

        $this->withSession([
            'admin_id' => 12,
            'vendor_id' => 24,
        ]);
        $previousSessionId = app('session.store')->getId();

        $this->post(route('super-admin.login.submit'), [
            'login_id' => 'SA-0001',
            'password' => 'a-secure-password',
        ])
            ->assertRedirect(route('super-admin.dashboard'))
            ->assertSessionHas('super_admin_id', $superAdminId)
            ->assertSessionHas('admin_id', 12)
            ->assertSessionHas('vendor_id', 24);

        $this->assertNotSame($previousSessionId, app('session.store')->getId());
        $this->get(route('super-admin.dashboard'))
            ->assertOk()
            ->assertSeeText('Super Admin dashboard')
            ->assertSeeText('Administrator Management')
            ->assertSeeText('System Settings')
            ->assertSeeText('SA-0001');

        $this->post(route('super-admin.logout'))
            ->assertRedirect(route('super-admin.login'))
            ->assertSessionMissing('super_admin_id')
            ->assertSessionHas('admin_id', 12)
            ->assertSessionHas('vendor_id', 24);

        $this->assertDatabaseHas('super_admins', [
            'super_admin_id' => $superAdminId,
        ]);
        $this->assertNotNull(DB::table('super_admins')->where('super_admin_id', $superAdminId)->value('last_login_at'));
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'super_admin',
            'actor_id' => $superAdminId,
            'actor_name' => 'Sam Owner',
            'action' => 'login',
            'module' => 'Authentication',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'super_admin',
            'actor_id' => $superAdminId,
            'actor_name' => 'Sam Owner',
            'action' => 'logout',
            'module' => 'Authentication',
        ]);
        $this->assertNotSame(
            'a-secure-password',
            DB::table('super_admins')->where('super_admin_id', $superAdminId)->value('password_hash')
        );
        $this->assertSame(
            $passwordHash,
            DB::table('super_admins')->where('super_admin_id', $superAdminId)->value('password_hash')
        );
    }

    public function test_super_admin_creation_command_reports_its_generated_login_id(): void
    {
        $this->artisan('super-admin:create')
            ->expectsQuestion('First name', 'Created')
            ->expectsQuestion('Last name', 'Owner')
            ->expectsQuestion('Username', 'created-owner')
            ->expectsQuestion('Password (minimum 12 characters)', 'StrongPassword123!')
            ->expectsQuestion('Confirm password', 'StrongPassword123!')
            ->expectsOutput('Super Administrator account created successfully. Login ID: SA-0001')
            ->assertExitCode(0);

        $this->assertDatabaseHas('super_admins', [
            'super_admin_id' => 1,
            'username' => 'created-owner',
            'is_active' => true,
        ]);
        $this->assertTrue(Hash::check(
            'StrongPassword123!',
            DB::table('super_admins')->where('super_admin_id', 1)->value('password_hash')
        ));
    }

    public function test_market_administrator_session_cannot_access_super_admin_dashboard(): void
    {
        $this->withSession(['admin_id' => 12])
            ->get(route('super-admin.dashboard'))
            ->assertRedirect(route('super-admin.login'))
            ->assertSessionHas('admin_id', 12)
            ->assertSessionMissing('super_admin_id');
    }

    public function test_super_admin_login_page_requests_a_login_id(): void
    {
        $this->get(route('super-admin.login'))
            ->assertOk()
            ->assertSeeText('Login ID')
            ->assertSee('placeholder="SA-0001"', false)
            ->assertDontSee('name="username"', false);
    }

    public function test_inactive_super_admin_cannot_sign_in_or_keep_an_existing_session(): void
    {
        $superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'inactive-owner',
            'password_hash' => Hash::make('a-secure-password'),
            'is_active' => false,
        ]);

        $this->post(route('super-admin.login.submit'), [
            'login_id' => 'SA-0001',
            'password' => 'a-secure-password',
        ])
            ->assertRedirect()
            ->assertSessionMissing('super_admin_id');

        $this->withSession([
            'super_admin_id' => $superAdminId,
            'admin_id' => 12,
        ])->get(route('super-admin.dashboard'))
            ->assertRedirect(route('super-admin.login'))
            ->assertSessionMissing('super_admin_id')
            ->assertSessionHas('admin_id', 12);
    }

    public function test_super_admin_login_rejects_username_malformed_and_wrong_role_ids_and_bad_passwords(): void
    {
        DB::table('super_admins')->insert([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'sam-owner',
            'password_hash' => Hash::make('a-secure-password'),
            'is_active' => true,
        ]);

        foreach ([
            ['username' => 'sam-owner'],
            ['login_id' => 'ADM-0001'],
            ['login_id' => 'SA-1'],
            ['login_id' => 'SA-00001'],
            ['login_id' => 'SA-0001', 'password' => 'incorrect-password'],
        ] as $credentials) {
            $ipAddress = inet_ntop(random_bytes(16));
            $this->withServerVariables(['REMOTE_ADDR' => $ipAddress])
                ->from(route('super-admin.login'))
                ->post(route('super-admin.login.submit'), [
                    ...$credentials,
                    'password' => $credentials['password'] ?? 'a-secure-password',
                ])
                ->assertRedirect(route('super-admin.login'))
                ->assertSessionMissing('super_admin_id')
                ->assertSessionHasErrors('login_id');
        }
    }

    public function test_super_admin_login_ids_above_four_digits_authenticate_without_truncation(): void
    {
        DB::table('super_admins')->insert([
            'super_admin_id' => 10000,
            'first_name' => 'Large',
            'last_name' => 'Identifier',
            'username' => 'large-id-owner',
            'password_hash' => Hash::make('a-secure-password'),
            'is_active' => true,
        ]);

        $this->post(route('super-admin.login.submit'), [
            'login_id' => 'SA-10000',
            'password' => 'a-secure-password',
        ])
            ->assertRedirect(route('super-admin.dashboard'))
            ->assertSessionHas('super_admin_id', 10000);
    }

    public function test_super_admin_login_is_limited_to_five_failed_attempts_per_minute(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('super-admin.login'))->post(route('super-admin.login.submit'), [
                'login_id' => 'SA-9999',
                'password' => 'incorrect',
            ])->assertRedirect(route('super-admin.login'));
        }

        $this->from(route('super-admin.login'))->post(route('super-admin.login.submit'), [
            'login_id' => 'SA-9999',
            'password' => 'incorrect',
        ])
            ->assertStatus(429)
            ->assertSeeText('Too many login attempts');
    }

    public function test_super_admin_ip_throttle_covers_attempts_across_different_login_ids(): void
    {
        $ipAddress = inet_ntop(random_bytes(16));

        for ($attempt = 100; $attempt < 110; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ipAddress])
                ->from(route('super-admin.login'))
                ->post(route('super-admin.login.submit'), [
                    'login_id' => 'SA-'.str_pad((string) $attempt, 4, '0', STR_PAD_LEFT),
                    'password' => 'incorrect',
                ])
                ->assertRedirect(route('super-admin.login'));
        }

        $this->withServerVariables(['REMOTE_ADDR' => $ipAddress])
            ->from(route('super-admin.login'))
            ->post(route('super-admin.login.submit'), [
                'login_id' => 'SA-0110',
                'password' => 'incorrect',
            ])
            ->assertStatus(429)
            ->assertSeeText('Too many login attempts');
    }
}
