<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SuperAdminSecurityCenterTest extends TestCase
{
    private int $superAdminId;

    private int $administratorId;

    protected function setUp(): void
    {
        parent::setUp();

        $superAdminsMigration = require base_path(
            'database/migrations/2026_12_08_000001_create_super_admins_table.php'
        );
        $superAdminsMigration->up();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
            $table->timestamp('created_at')->nullable()->useCurrent();
        });

        $statusMigration = require base_path(
            'database/migrations/2026_12_08_000002_add_is_active_to_administrator_table.php'
        );
        $statusMigration->up();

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

        $this->superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'security-owner',
            'password_hash' => Hash::make('SuperPassword123!'),
            'is_active' => true,
        ]);

        $this->administratorId = DB::table('administrator')->insertGetId([
            'first_name' => 'Market',
            'last_name' => 'Admin',
            'username' => 'market-admin',
            'password_hash' => Hash::make('AdminPassword123!'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('administrator');
        Schema::dropIfExists('super_admins');

        parent::tearDown();
    }

    public function test_only_super_admin_can_access_the_security_center(): void
    {
        $this->get(route('super-admin.security-center'))
            ->assertRedirect(route('super-admin.login'));

        foreach ([
            ['admin_id' => $this->administratorId],
            ['market_staff_id' => 17],
            ['vendor_id' => 29],
        ] as $session) {
            $this->withSession($session)
                ->get(route('super-admin.security-center'))
                ->assertRedirect(route('super-admin.login'));
        }

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.security-center'))
            ->assertOk()
            ->assertSeeText('Security Center')
            ->assertSeeText('Login Activity')
            ->assertSeeText('Failed Login Attempts')
            ->assertSeeText('Security Events');
    }

    public function test_super_admin_successful_login_logout_and_failed_attempts_are_recorded(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.15',
            'HTTP_USER_AGENT' => 'StallSpaceTestBrowser/1.0 password=SensitiveUserAgentSecret',
        ])->post(route('super-admin.login.submit'), [
            'username' => 'security-owner',
            'password' => 'SuperPassword123!',
        ])->assertRedirect(route('super-admin.dashboard'));

        $login = DB::table('audit_logs')
            ->where('module', 'Authentication')
            ->where('action', 'login')
            ->first();

        $this->assertSame('super_admin', $login->actor_type);
        $this->assertSame($this->superAdminId, (int) $login->actor_id);
        $this->assertSame('security-owner', $login->username);
        $this->assertSame('198.51.100.15', $login->ip_address);
        $this->assertSame(
            'StallSpaceTestBrowser/1.0 password=[redacted]',
            $login->user_agent
        );
        $this->assertStringNotContainsString('SensitiveUserAgentSecret', json_encode($login));

        $this->post(route('super-admin.logout'))
            ->assertRedirect(route('super-admin.login'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'super_admin',
            'actor_id' => $this->superAdminId,
            'username' => 'security-owner',
            'action' => 'logout',
            'user_agent' => 'StallSpaceTestBrowser/1.0 password=[redacted]',
        ]);

        $this->from(route('super-admin.login'))->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.16',
            'HTTP_USER_AGENT' => 'FailedAttemptBrowser/2.0',
        ])->post(route('super-admin.login.submit'), [
            'username' => 'unknown-owner',
            'password' => 'NeverStoreThisPassword123!',
        ])->assertRedirect(route('super-admin.login'));

        $failure = DB::table('audit_logs')
            ->where('module', 'Authentication')
            ->where('action', 'failed_login')
            ->first();

        $this->assertSame('super_admin', $failure->actor_type);
        $this->assertNull($failure->actor_id);
        $this->assertSame('unknown-owner', $failure->username);
        $this->assertSame('198.51.100.16', $failure->ip_address);
        $this->assertSame('FailedAttemptBrowser/2.0', $failure->user_agent);
        $this->assertStringNotContainsString('NeverStoreThisPassword123!', json_encode($failure));
        $this->assertStringNotContainsString('password_hash', json_encode($failure));
        $this->assertStringNotContainsString('session_id', json_encode($failure));
    }

    public function test_market_administrator_successful_and_failed_logins_are_recorded_without_wrong_account_association(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.21',
            'HTTP_USER_AGENT' => 'MarketBrowser/3.0',
        ])->post(route('admin.login.submit'), [
            'username' => 'market-admin',
            'password' => 'AdminPassword123!',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => $this->administratorId,
            'username' => 'market-admin',
            'action' => 'login',
            'ip_address' => '203.0.113.21',
            'user_agent' => 'MarketBrowser/3.0',
        ]);

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));

        $this->from(route('admin.login'))->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.22',
            'HTTP_USER_AGENT' => 'MarketBrowser/3.0',
        ])->post(route('admin.login.submit'), [
            'username' => 'not-a-market-account',
            'password' => 'WrongPassword123!',
        ])->assertRedirect(route('admin.login'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => null,
            'username' => 'not-a-market-account',
            'action' => 'failed_login',
            'ip_address' => '203.0.113.22',
        ]);
    }

    public function test_rate_limited_login_submissions_are_recorded_without_changing_the_throttle(): void
    {
        $loginAttempts = [
            [
                'route' => 'super-admin.login.submit',
                'back' => 'super-admin.login',
                'username' => 'limited-super-admin',
                'account_type' => 'super_admin',
            ],
            [
                'route' => 'admin.login.submit',
                'back' => 'admin.login',
                'username' => 'limited-market-admin',
                'account_type' => 'admin',
            ],
        ];

        foreach ($loginAttempts as $attemptGroup) {
            $this->withServerVariables(['REMOTE_ADDR' => inet_ntop(random_bytes(16))]);

            for ($attempt = 0; $attempt < 6; $attempt++) {
                $response = $this->from(route($attemptGroup['back']))
                    ->post(route($attemptGroup['route']), [
                        'username' => $attemptGroup['username'],
                        'password' => 'IncorrectPassword123!',
                    ]);

                if ($attempt < 5) {
                    $response->assertRedirect(route($attemptGroup['back']));
                } else {
                    $response->assertStatus(429);
                }
            }

            $this->assertSame(
                6,
                DB::table('audit_logs')
                    ->where('actor_type', $attemptGroup['account_type'])
                    ->where('username', $attemptGroup['username'])
                    ->where('action', 'failed_login')
                    ->count()
            );
        }
    }

    public function test_administrator_security_events_include_the_affected_username(): void
    {
        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->patch(route('super-admin.administrators.status', $this->administratorId), [
                'is_active' => false,
            ])
            ->assertRedirect(route('super-admin.administrators.show', $this->administratorId));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'super_admin',
            'actor_id' => $this->superAdminId,
            'username' => 'market-admin',
            'action' => 'deactivated',
            'module' => 'Administrator Management',
            'affected_record_id' => (string) $this->administratorId,
        ]);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.security-center', [
                'username' => 'market-admin',
                'account_type' => 'super_admin',
                'event_type' => 'deactivated',
            ]))
            ->assertOk()
            ->assertSeeText('Administrator Deactivated')
            ->assertSeeText('market-admin')
            ->assertSeeText('Sam Owner');
    }

    public function test_filtering_search_pagination_and_repeated_attempt_summaries_work_together(): void
    {
        $occurredAt = now()->startOfDay()->addHours(8);

        for ($attempt = 0; $attempt < 12; $attempt++) {
            DB::table('audit_logs')->insert([
                'actor_type' => 'admin',
                'actor_id' => null,
                'actor_name' => null,
                'username' => 'target-user',
                'user_agent' => 'SecurityTestBrowser',
                'action' => 'failed_login',
                'module' => 'Authentication',
                'description' => 'Failed Market Administrator login attempt.',
                'ip_address' => '192.0.2.44',
                'created_at' => $occurredAt->copy()->addMinutes($attempt),
            ]);
        }

        DB::table('audit_logs')->insert([
            'actor_type' => 'super_admin',
            'actor_id' => $this->superAdminId,
            'actor_name' => 'Sam Owner',
            'username' => 'other-user',
            'user_agent' => 'OtherBrowser',
            'action' => 'failed_login',
            'module' => 'Authentication',
            'description' => 'Failed Super Administrator login attempt.',
            'ip_address' => '192.0.2.45',
            'created_at' => $occurredAt->copy()->addDay(),
        ]);

        $response = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.security-center', [
                'username' => 'target-user',
                'account_type' => 'market_administrator',
                'event_type' => 'failed_login',
                'date_from' => $occurredAt->toDateString(),
                'date_to' => $occurredAt->toDateString(),
            ]))
            ->assertOk()
            ->assertSeeText('target-user')
            ->assertSeeText('192.0.2.44')
            ->assertSeeText('12 attempts')
            ->assertSee('name="account_type"', false)
            ->assertSee('value="market_administrator" selected', false)
            ->assertSee('failed_page=2', false)
            ->assertSee('username=target-user', false);

        $failedPaginator = $response->viewData('failedAttempts');
        $this->assertSame(2, $failedPaginator->lastPage());
        $this->assertSame(12, $failedPaginator->total());

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.security-center', ['event_type' => 'password_reset']))
            ->assertOk()
            ->assertSeeText('No matching failed login attempts.')
            ->assertSeeText('No matching login activity.');
    }

    public function test_security_logs_do_not_have_credential_or_session_storage_columns(): void
    {
        $columns = Schema::getColumnListing('audit_logs');

        $this->assertNotContains('password', $columns);
        $this->assertNotContains('password_hash', $columns);
        $this->assertNotContains('session_id', $columns);
        $this->assertNotContains('token', $columns);
    }
}
