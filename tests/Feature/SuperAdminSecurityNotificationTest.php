<?php

namespace Tests\Feature;

use App\Models\SuperAdmin;
use App\Support\PortalNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SuperAdminSecurityNotificationTest extends TestCase
{
    private int $firstActiveSuperAdminId;

    private int $secondActiveSuperAdminId;

    private int $inactiveSuperAdminId;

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

        $superAdminsMigration = require base_path(
            'database/migrations/2026_12_08_000001_create_super_admins_table.php'
        );
        $superAdminsMigration->up();

        $auditLogsMigration = require base_path(
            'database/migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditLogsMigration->up();

        $securityFieldsMigration = require base_path(
            'database/migrations/2026_12_08_000003_add_authentication_details_to_audit_logs_table.php'
        );
        $securityFieldsMigration->up();

        $notificationsMigration = require base_path(
            'database/migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationsMigration->up();

        $this->firstActiveSuperAdminId = $this->createSuperAdmin('active-security-one');
        $this->secondActiveSuperAdminId = $this->createSuperAdmin('active-security-two');
        $this->inactiveSuperAdminId = $this->createSuperAdmin('inactive-security', false);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('administrator');
        Schema::dropIfExists('super_admins');

        parent::tearDown();
    }

    public function test_market_administrator_failed_logins_notify_super_admins_once_at_the_threshold(): void
    {
        $username = 'sensitive-market-username';
        $password = 'SensitiveMarketPassword123!';
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.51']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('admin.login'))
                ->post(route('admin.login.submit'), [
                    'username' => $username,
                    'password' => $password,
                ])
                ->assertRedirect(route('admin.login'));
        }

        $this->from(route('admin.login'))
            ->post(route('admin.login.submit'), [
                'username' => $username,
                'password' => $password,
            ])
            ->assertStatus(429);

        $this->assertThresholdNotifications(
            'security.failed_login_threshold',
            'Market Administrator',
            $username,
            $password
        );
        $this->assertSame(
            6,
            DB::table('audit_logs')
                ->where('actor_type', 'admin')
                ->where('action', 'failed_login')
                ->count()
        );
    }

    public function test_super_admin_failed_logins_notify_super_admins_once_at_the_threshold(): void
    {
        $username = 'sensitive-super-admin-username';
        $password = 'SensitiveSuperAdminPassword123!';
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.52']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('super-admin.login'))
                ->post(route('super-admin.login.submit'), [
                    'username' => $username,
                    'password' => $password,
                ])
                ->assertRedirect(route('super-admin.login'));
        }

        $this->from(route('super-admin.login'))
            ->post(route('super-admin.login.submit'), [
                'username' => $username,
                'password' => $password,
            ])
            ->assertStatus(429);

        $this->assertThresholdNotifications(
            'security.failed_login_threshold',
            'Super Admin',
            $username,
            $password
        );
        $this->assertSame(
            6,
            DB::table('audit_logs')
                ->where('actor_type', 'super_admin')
                ->where('action', 'failed_login')
                ->count()
        );
    }

    public function test_super_admin_accounts_cannot_read_each_others_notifications(): void
    {
        $firstSuperAdmin = SuperAdmin::query()->findOrFail($this->firstActiveSuperAdminId);
        app(PortalNotificationService::class)->send(
            $firstSuperAdmin,
            category: 'security.account.private_test',
            title: 'Private account notice',
            message: 'This notice belongs to only one Super Admin.',
        );

        $this->withSession(['super_admin_id' => $this->secondActiveSuperAdminId])
            ->get(route('super-admin.notifications.index'))
            ->assertOk()
            ->assertDontSeeText('Private account notice')
            ->assertDontSeeText('This notice belongs to only one Super Admin.');

        $this->assertSame(
            1,
            $firstSuperAdmin->notifications()->count()
        );
        $this->assertSame(
            0,
            SuperAdmin::query()
                ->findOrFail($this->secondActiveSuperAdminId)
                ->notifications()
                ->count()
        );
    }

    private function assertThresholdNotifications(
        string $category,
        string $accountLabel,
        string $username,
        string $password
    ): void {
        foreach ([$this->firstActiveSuperAdminId, $this->secondActiveSuperAdminId] as $superAdminId) {
            $notification = SuperAdmin::query()
                ->findOrFail($superAdminId)
                ->notifications()
                ->sole();

            $this->assertSame($category, $notification->data['event_type']);
            $this->assertStringContainsString('five failed '.$accountLabel.' login attempts', $notification->data['message']);
            $this->assertSame([
                'route' => 'super-admin.security-center',
                'parameters' => [],
            ], $notification->data['destination']);

            $payload = json_encode($notification->data);
            $this->assertStringNotContainsString($username, $payload);
            $this->assertStringNotContainsString($password, $payload);
            $this->assertStringNotContainsString('password_hash', $payload);
            $this->assertStringNotContainsString('session_id', $payload);
        }

        $this->assertSame(
            0,
            SuperAdmin::query()
                ->findOrFail($this->inactiveSuperAdminId)
                ->notifications()
                ->count()
        );
    }

    private function createSuperAdmin(string $username, bool $active = true): int
    {
        return (int) DB::table('super_admins')->insertGetId([
            'first_name' => 'Security',
            'last_name' => 'Owner',
            'username' => $username,
            'password_hash' => Hash::make('AValidPassword123!'),
            'is_active' => $active,
        ]);
    }
}
