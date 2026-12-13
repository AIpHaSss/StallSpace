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

        $this->withSession([
            'admin_id' => 12,
            'vendor_id' => 24,
        ])->post(route('super-admin.login.submit'), [
            'username' => 'sam-owner',
            'password' => 'a-secure-password',
        ])
            ->assertRedirect(route('super-admin.dashboard'))
            ->assertSessionHas('super_admin_id', $superAdminId)
            ->assertSessionHas('admin_id', 12)
            ->assertSessionHas('vendor_id', 24);

        $this->get(route('super-admin.dashboard'))
            ->assertOk()
            ->assertSeeText('Super Admin dashboard')
            ->assertSeeText('Administrator Management')
            ->assertSeeText('System Settings');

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
    }

    public function test_market_administrator_session_cannot_access_super_admin_dashboard(): void
    {
        $this->withSession(['admin_id' => 12])
            ->get(route('super-admin.dashboard'))
            ->assertRedirect(route('super-admin.login'))
            ->assertSessionHas('admin_id', 12)
            ->assertSessionMissing('super_admin_id');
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
            'username' => 'inactive-owner',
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

    public function test_super_admin_login_is_limited_to_five_failed_attempts_per_minute(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('super-admin.login'))->post(route('super-admin.login.submit'), [
                'username' => 'unknown',
                'password' => 'incorrect',
            ])->assertRedirect(route('super-admin.login'));
        }

        $this->from(route('super-admin.login'))->post(route('super-admin.login.submit'), [
            'username' => 'unknown',
            'password' => 'incorrect',
        ])
            ->assertStatus(429)
            ->assertSeeText('Too many login attempts');
    }
}
