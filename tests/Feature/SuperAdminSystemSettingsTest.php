<?php

namespace Tests\Feature;

use App\Rules\PasswordByteLimit;
use App\Support\SystemSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Tests\TestCase;

class SuperAdminSystemSettingsTest extends TestCase
{
    private int $superAdminId;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget('stallspace.system-settings.system-name');
        Cache::forget('stallspace.system-settings.maintenance-mode');

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
            $table->timestamp('created_at')->nullable()->useCurrent();
        });

        $administratorStatusMigration = require base_path(
            'database/migrations/2026_12_08_000002_add_is_active_to_administrator_table.php'
        );
        $administratorStatusMigration->up();

        $administratorPasswordMigration = require base_path(
            'database/migrations/2026_12_14_000001_add_must_change_password_to_administrator_table.php'
        );
        $administratorPasswordMigration->up();

        $superAdminsMigration = require base_path(
            'database/migrations/2026_12_08_000001_create_super_admins_table.php'
        );
        $superAdminsMigration->up();

        $auditLogsMigration = require base_path(
            'database/migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditLogsMigration->up();

        $settingsMigration = require base_path(
            'database/migrations/2026_12_08_125410_create_system_settings_table.php'
        );
        $settingsMigration->up();

        $this->superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'settings-owner',
            'password_hash' => Hash::make('SuperPassword123!'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('super_admins');
        Schema::dropIfExists('administrator');

        Cache::forget('stallspace.system-settings.system-name');
        Cache::forget('stallspace.system-settings.maintenance-mode');

        parent::tearDown();
    }

    public function test_only_super_admin_can_view_or_update_system_settings(): void
    {
        $this->get(route('super-admin.settings.index'))
            ->assertRedirect(route('super-admin.login'));

        foreach ([
            ['admin_id' => 17],
            ['market_staff_id' => 28],
            ['vendor_id' => 39],
        ] as $session) {
            $this->withSession($session)
                ->get(route('super-admin.settings.index'))
                ->assertRedirect(route('super-admin.login'));

            $this->withSession($session)
                ->patch(route('super-admin.settings.general'), [
                    'system_name' => 'Unauthorized update',
                ])
                ->assertRedirect(route('super-admin.login'));
        }

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.settings.index'))
            ->assertOk()
            ->assertSeeText('General Settings')
            ->assertSeeText('Application Settings')
            ->assertSeeText('Security Settings')
            ->assertSeeText('Backup Information')
            ->assertSeeText('System Information');

        $this->assertSame(0, DB::table('system_settings')->count());
    }

    public function test_general_settings_validate_persist_and_audit_each_changed_value(): void
    {
        $before = app(SystemSettings::class)->values()['system_name'];

        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.general'), [
                'system_name' => 'StallSpace Market Portal',
                'organization_name' => 'Calapan City Public Market',
                'contact_email' => 'market@example.test',
                'contact_number' => '+63 (43) 123-4567',
                'office_address' => 'Calapan City, Oriental Mindoro',
            ])
            ->assertRedirect(route('super-admin.settings.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('system_settings', [
            'setting_key' => 'system_name',
            'setting_value' => 'StallSpace Market Portal',
        ]);
        $this->assertDatabaseHas('system_settings', [
            'setting_key' => 'contact_email',
            'setting_value' => 'market@example.test',
        ]);
        $this->assertSame('StallSpace Market Portal', app(SystemSettings::class)->systemName());

        $audit = DB::table('audit_logs')
            ->where('module', 'System Settings')
            ->where('affected_record_id', 'setting:system_name')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('super_admin', $audit->actor_type);
        $this->assertSame($this->superAdminId, (int) $audit->actor_id);
        $this->assertStringContainsString('General Settings', $audit->description);
        $this->assertStringContainsString($before, $audit->description);
        $this->assertStringContainsString('StallSpace Market Portal', $audit->description);
        $this->assertNotNull($audit->created_at);
        $this->assertSame(5, DB::table('audit_logs')->where('module', 'System Settings')->count());
    }

    public function test_general_settings_reject_invalid_email_and_overlong_values(): void
    {
        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.general'), [
                'system_name' => 'Valid system name',
                'contact_email' => 'not-an-email',
            ])
            ->assertSessionHasErrors('contact_email');

        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.general'), [
                'system_name' => str_repeat('x', 101),
                'contact_email' => 'valid@example.test',
            ])
            ->assertSessionHasErrors('system_name');

        $this->assertSame(0, DB::table('system_settings')->count());
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_application_maintenance_mode_blocks_public_routes_but_keeps_super_admin_access(): void
    {
        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.application'), [
                'maintenance_mode' => '1',
                'confirmed' => '1',
            ])
            ->assertRedirect(route('super-admin.settings.index'))
            ->assertSessionHas('success');

        $this->assertTrue(app(SystemSettings::class)->maintenanceEnabled());
        $this->assertFalse(app()->isDownForMaintenance());

        $this->get(route('vendor.verify'))
            ->assertStatus(503)
            ->assertSeeText('System maintenance is in progress');

        $this->asSuperAdmin()
            ->get(route('super-admin.system-health'))
            ->assertOk()
            ->assertSeeText('Maintenance mode')
            ->assertSeeText('Enabled');

        $this->withSession(['super_admin_id' => null])
            ->get(route('super-admin.login'))
            ->assertOk()
            ->assertSeeText('Super Administrator');

        $this->asSuperAdmin()
            ->get(route('super-admin.settings.index'))
            ->assertOk()
            ->assertSeeText('Enabled');

        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.application'), [
                'maintenance_mode' => '0',
                'confirmed' => '1',
            ])
            ->assertRedirect(route('super-admin.settings.index'))
            ->assertSessionHas('success');

        $this->assertFalse(app(SystemSettings::class)->maintenanceEnabled());
        $this->get(route('vendor.verify'))->assertRedirect(route('vendor.login'));
        $this->assertSame(2, DB::table('audit_logs')
            ->where('affected_record_id', 'setting:maintenance_mode')
            ->count());
    }

    public function test_enabling_maintenance_mode_requires_confirmation(): void
    {
        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.application'), [
                'maintenance_mode' => '1',
            ])
            ->assertSessionHasErrors('confirmed');

        $this->assertFalse(app(SystemSettings::class)->maintenanceEnabled());
        $this->assertSame(0, DB::table('system_settings')->count());
    }

    public function test_password_minimum_is_configurable_without_weakening_existing_rules(): void
    {
        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.security'), [
                'minimum_password_length' => '8',
            ])
            ->assertSessionHasErrors('minimum_password_length');

        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.security'), [
                'minimum_password_length' => '16',
            ])
            ->assertRedirect(route('super-admin.settings.index'))
            ->assertSessionHas('success');

        $this->assertSame(16, app(SystemSettings::class)->minimumPasswordLength());

        $response = $this->asSuperAdmin()
            ->post(route('super-admin.administrators.store'), [
                'first_name' => 'New',
                'last_name' => 'Administrator',
                'username' => 'new-settings-admin',
                'password' => 'ShortPass123!',
                'password_confirmation' => 'ShortPass123!',
            ])
            ->assertOk()
            ->assertViewIs('super-admin.administrators.created');

        $credentials = $response->viewData('credentials');
        $this->assertSame('marketadmin0001', $credentials['username']);
        $this->assertGreaterThanOrEqual(16, strlen($credentials['temporary_password']));
        $this->assertTrue(Validator::make(['password' => $credentials['temporary_password']], [
            'password' => [
                'required',
                'string',
                'max:255',
                new PasswordByteLimit,
                Password::min(16)->mixedCase()->numbers()->symbols(),
            ],
        ])->passes());
        $this->assertTrue(Hash::check(
            $credentials['temporary_password'],
            DB::table('administrator')
                ->where('admin_id', $credentials['administrator_id'])
                ->value('password_hash')
        ));

        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.security'), [
                'minimum_password_length' => '72',
            ])
            ->assertRedirect(route('super-admin.settings.index'));

        $this->assertSame(72, app(SystemSettings::class)->minimumPasswordLength());

        $response = $this->asSuperAdmin()
            ->post(route('super-admin.administrators.store'), [
                'first_name' => 'Byte',
                'last_name' => 'Limited',
                'username' => 'byte-limited-admin',
                'password' => 'Aa1!'.str_repeat('x', 69),
                'password_confirmation' => 'Aa1!'.str_repeat('x', 69),
            ])
            ->assertOk()
            ->assertViewIs('super-admin.administrators.created');

        $credentials = $response->viewData('credentials');
        $this->assertSame('marketadmin0002', $credentials['username']);
        $this->assertSame(72, strlen($credentials['temporary_password']));
        $this->assertTrue(Validator::make(['password' => $credentials['temporary_password']], [
            'password' => [
                'required',
                'string',
                'max:255',
                new PasswordByteLimit,
                Password::min(72)->mixedCase()->numbers()->symbols(),
            ],
        ])->passes());

        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.security'), [
                'minimum_password_length' => '73',
            ])
            ->assertSessionHasErrors('minimum_password_length');

        $this->assertSame(72, app(SystemSettings::class)->minimumPasswordLength());
        $this->assertSame(2, DB::table('audit_logs')
            ->where('affected_record_id', 'setting:minimum_password_length')
            ->count());
    }

    public function test_settings_show_actual_backup_overview_and_runtime_information_without_secrets(): void
    {
        Storage::fake('backups');
        $older = 'database-backup-20261201-090000-abcdef123456.sql';
        $newer = 'database-backup-20261202-100000-fedcba654321.sql';
        Storage::disk('backups')->put($older, 'older');
        Storage::disk('backups')->put($newer, 'latest backup content');
        Storage::disk('backups')->put('not-a-managed-backup.sql', 'ignored');

        $secret = 'settings-database-password-secret';
        config(['database.connections.sqlite.password' => $secret]);

        $response = $this->asSuperAdmin()
            ->get(route('super-admin.settings.index'))
            ->assertOk()
            ->assertSeeText(config('app.name'))
            ->assertSeeText(app()->version())
            ->assertSeeText(PHP_VERSION)
            ->assertSeeText(config('database.connections.'.config('database.default').'.driver'))
            ->assertSeeText(app()->environment())
            ->assertSeeText(config('app.timezone'))
            ->assertSeeText(number_format((int) config('session.lifetime')).' minutes')
            ->assertDontSee('APP_KEY');

        $overview = $response->viewData('backupOverview');
        $this->assertSame(2, $overview['count']);
        $this->assertSame(strlen('older') + strlen('latest backup content'), $overview['total_size']);
        $this->assertSame($newer, $overview['backups'][0]['filename']);
        $this->assertStringNotContainsString($secret, $response->getContent());
    }

    public function test_security_settings_and_audit_logs_never_store_database_credentials(): void
    {
        $secret = 'never-store-this-database-secret';
        config(['database.connections.sqlite.password' => $secret]);

        $this->asSuperAdmin()
            ->patch(route('super-admin.settings.security'), [
                'minimum_password_length' => '20',
            ])
            ->assertRedirect(route('super-admin.settings.index'));

        $response = $this->asSuperAdmin()
            ->get(route('super-admin.settings.index'))
            ->assertOk();

        $this->assertStringNotContainsString($secret, $response->getContent());
        $this->assertStringNotContainsString(
            $secret,
            (string) DB::table('audit_logs')->value('description')
        );
        $this->assertStringNotContainsString(
            $secret,
            (string) DB::table('system_settings')->pluck('setting_value')->implode('|')
        );
    }

    private function asSuperAdmin(): self
    {
        return $this->withSession(['super_admin_id' => $this->superAdminId]);
    }
}
