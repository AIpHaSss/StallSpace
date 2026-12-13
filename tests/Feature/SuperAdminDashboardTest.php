<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SuperAdminDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
            $table->timestamp('created_at')->nullable()->useCurrent();
        });

        foreach ([
            '2026_12_08_000001_create_super_admins_table.php',
            '2026_12_02_011700_create_audit_logs_table.php',
        ] as $migrationFile) {
            $migration = require base_path('database/migrations/'.$migrationFile);
            $migration->up();
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('super_admins');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_dashboard_shows_database_statistics_health_and_latest_audit_activities(): void
    {
        $superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'sam-owner',
            'password_hash' => Hash::make('a-secure-password'),
            'is_active' => true,
            'last_login_at' => now()->subHour(),
        ]);

        DB::table('administrator')->insert([
            [
                'first_name' => 'Ari',
                'last_name' => 'One',
                'username' => 'ari-one',
                'password_hash' => Hash::make('a-secure-password'),
            ],
            [
                'first_name' => 'Bea',
                'last_name' => 'Two',
                'username' => 'bea-two',
                'password_hash' => Hash::make('a-secure-password'),
            ],
        ]);

        $actorTypes = ['super_admin', 'admin', 'vendor'];
        for ($index = 0; $index < 11; $index++) {
            DB::table('audit_logs')->insert([
                'actor_type' => $actorTypes[$index % count($actorTypes)],
                'actor_id' => $superAdminId,
                'actor_name' => 'Actor '.$index,
                'action' => 'updated',
                'module' => 'Dashboard test',
                'description' => 'Activity '.$index,
                'created_at' => now()->subMinutes($index),
            ]);
        }

        $this->withSession(['super_admin_id' => $superAdminId])
            ->get(route('super-admin.dashboard'))
            ->assertOk()
            ->assertSee('class="portal-nav-link is-active"', false)
            ->assertSee('href="'.route('super-admin.dashboard').'"', false)
            ->assertSee('data-portal-sidebar-width-toggle', false)
            ->assertSee('data-preference-key="stallspace.super-admin-sidebar.'.$superAdminId.'.width"', false)
            ->assertSee('title="Administrator Management"', false)
            ->assertSeeText('Sign out')
            ->assertDontSeeText('Super Admin Portal')
            ->assertSeeText('SUPER ADMIN WORKSPACE')
            ->assertSeeText('Welcome, Sam Owner')
            ->assertSeeText('Manage administrator accounts, system availability, and platform activity.')
            ->assertSeeText('SA')
            ->assertSeeText('Market Administrators')
            ->assertSee('<strong class="stat-value">2</strong>', false)
            ->assertSeeText('Not tracked')
            ->assertSeeText('Apply the administrator status migration to track this')
            ->assertSeeText('Account active')
            ->assertSeeText('Database connection')
            ->assertSeeText('Connected')
            ->assertSeeText('Configured storage')
            ->assertSeeText('Available')
            ->assertSeeText('Operational')
            ->assertSeeText('Super Admin')
            ->assertSeeText('Market Administrator')
            ->assertSeeText('Vendor')
            ->assertSeeText('Activity 0')
            ->assertSeeText('Activity 9')
            ->assertDontSeeText('Activity 10')
            ->assertSeeText('Failed sign-in attempts are rate-limited to five per minute.')
            ->assertSeeText('Not stored. The current system has no persistent failed-login log.')
            ->assertSeeText('Last successful sign-in');
    }
}
