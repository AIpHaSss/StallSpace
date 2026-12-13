<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SuperAdminActivityLogsTest extends TestCase
{
    private int $superAdminId;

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

        $authenticationDetailsMigration = require base_path(
            'database/migrations/2026_12_08_000003_add_authentication_details_to_audit_logs_table.php'
        );
        $authenticationDetailsMigration->up();

        $this->superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'activity-owner',
            'password_hash' => Hash::make('SuperPassword123!'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('super_admins');

        parent::tearDown();
    }

    public function test_only_super_admin_can_view_activity_log_list_and_details(): void
    {
        $activityId = $this->insertActivity([
            'actor_type' => 'vendor',
            'actor_id' => 19,
            'actor_name' => 'Public Market Vendor',
            'module' => 'Vendor Portal',
            'action' => 'activation_code_verified',
            'description' => 'Vendor verified the activation code and signed in.',
            'affected_record_id' => 'vendor-19',
        ]);

        $this->get(route('super-admin.activity-logs.index'))
            ->assertRedirect(route('super-admin.login'));

        foreach ([
            ['admin_id' => 17],
            ['market_staff_id' => 28],
            ['vendor_id' => 39],
        ] as $session) {
            $this->withSession($session)
                ->get(route('super-admin.activity-logs.index'))
                ->assertRedirect(route('super-admin.login'));

            $this->withSession($session)
                ->get(route('super-admin.activity-logs.show', $activityId))
                ->assertRedirect(route('super-admin.login'));
        }

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.activity-logs.index'))
            ->assertOk()
            ->assertSeeText('Activity Logs')
            ->assertSeeText('Vendor Portal')
            ->assertSeeText('Public Market Vendor')
            ->assertSeeText('Activities today')
            ->assertSeeText('Most Active Modules');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.activity-logs.show', $activityId))
            ->assertOk()
            ->assertSeeText('Audit record #'.$activityId)
            ->assertSeeText('Vendor')
            ->assertSeeText('Vendor Portal')
            ->assertSeeText('Activation Code Verified')
            ->assertSeeText('vendor-19')
            ->assertSeeText('Exact timestamp')
            ->assertSeeText('Read only');
    }

    public function test_search_and_each_filter_can_be_applied_and_combined(): void
    {
        $activityId = $this->insertActivity([
            'actor_type' => 'admin',
            'actor_name' => 'Filter Actor',
            'username' => 'filter-user',
            'module' => 'Reservations',
            'action' => 'created',
            'description' => 'Created a pending reservation.',
            'affected_record_id' => 'reservation-445',
            'created_at' => now()->startOfDay()->addHours(8),
        ]);
        $this->insertActivity([
            'actor_type' => 'super_admin',
            'actor_name' => 'Different Actor',
            'username' => 'different-user',
            'module' => 'Payments',
            'action' => 'payment_recorded',
            'description' => 'Recorded a payment.',
            'affected_record_id' => 'payment-8',
            'created_at' => now()->subDays(5),
        ]);

        $session = $this->withSession(['super_admin_id' => $this->superAdminId]);

        $session->get(route('super-admin.activity-logs.index', ['search' => 'Filter Actor']))
            ->assertOk()
            ->assertSeeText('filter-user');

        $session->get(route('super-admin.activity-logs.index', ['search' => 'filter-user']))
            ->assertOk()
            ->assertSeeText('reservation-445');

        $session->get(route('super-admin.activity-logs.index', ['record_id' => '445']))
            ->assertOk()
            ->assertSeeText('Filter Actor')
            ->assertDontSeeText('Different Actor');

        $session->get(route('super-admin.activity-logs.index', ['actor_type' => 'admin']))
            ->assertOk()
            ->assertSeeText('Filter Actor')
            ->assertDontSeeText('Different Actor');

        $session->get(route('super-admin.activity-logs.index', ['module' => 'Reservations']))
            ->assertOk()
            ->assertSeeText('Filter Actor')
            ->assertDontSeeText('Different Actor');

        $session->get(route('super-admin.activity-logs.index', ['action' => 'created']))
            ->assertOk()
            ->assertSeeText('Filter Actor')
            ->assertDontSeeText('Different Actor');

        $date = now()->toDateString();
        $session->get(route('super-admin.activity-logs.index', [
            'date_from' => $date,
            'date_to' => $date,
        ]))
            ->assertOk()
            ->assertSeeText('Filter Actor')
            ->assertDontSeeText('Different Actor');

        $response = $session->get(route('super-admin.activity-logs.index', [
            'search' => 'filter-user',
            'record_id' => '445',
            'actor_type' => 'admin',
            'module' => 'Reservations',
            'action' => 'created',
            'date_from' => $date,
            'date_to' => $date,
        ]))
            ->assertOk()
            ->assertSeeText('Filter Actor')
            ->assertDontSeeText('Different Actor')
            ->assertSee('record_id=445', false);

        $this->assertSame(
            $activityId,
            $response->viewData('activities')->first()['audit_id']
        );
    }

    public function test_activity_pagination_preserves_active_filters_and_summaries_are_database_driven(): void
    {
        $occurredAt = now()->startOfDay()->addHours(9);

        for ($index = 0; $index < 340; $index++) {
            $this->insertActivity([
                'actor_type' => 'admin',
                'actor_name' => 'Paged Actor',
                'username' => 'paged-user',
                'module' => 'Reservations',
                'action' => 'created',
                'description' => 'Created a pending reservation.',
                'affected_record_id' => 'staff-'.$index,
                'created_at' => $occurredAt->copy()->addMinutes($index),
            ]);
        }

        $response = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.activity-logs.index', [
                'search' => 'paged-user',
                'module' => 'Reservations',
            ]))
            ->assertOk()
            ->assertSee('page=2', false)
            ->assertSee('search=paged-user', false)
            ->assertSee('module=Reservations', false)
            ->assertSeeText('Showing 1–20 of 340 records')
            ->assertSee('aria-current="page">1</span>', false)
            ->assertSee('aria-disabled="true">Previous</span>', false)
            ->assertSee('rel="next"', false)
            ->assertSee('&hellip;', false)
            ->assertSee('aria-label="Page 17"', false)
            ->assertDontSee('aria-label="Page 9"', false);

        $paginator = $response->viewData('activities');
        $this->assertSame(340, $paginator->total());
        $this->assertSame(17, $paginator->lastPage());
        $this->assertSame(340, $response->viewData('summaries')['total']);
        $this->assertSame(340, $response->viewData('summaries')['today']);
        $this->assertSame(340, $response->viewData('summaries')['recent']);
        $this->assertSame('Reservations', $response->viewData('mostActiveModules')->first()->module);

        $pageTwo = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.activity-logs.index', [
                'search' => 'paged-user',
                'module' => 'Reservations',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertSeeText('Showing 21–40 of 340 records')
            ->assertSee('aria-current="page">2</span>', false)
            ->assertSee('page=1', false)
            ->assertSee('page=3', false);

        $lastPage = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.activity-logs.index', [
                'search' => 'paged-user',
                'module' => 'Reservations',
                'page' => 17,
            ]))
            ->assertOk()
            ->assertSeeText('Showing 321–340 of 340 records')
            ->assertSee('aria-current="page">17</span>', false)
            ->assertSee('page=16', false)
            ->assertSee('aria-disabled="true">Next</span>', false);

        $this->assertSame(2, $pageTwo->viewData('activities')->currentPage());
        $this->assertSame(17, $lastPage->viewData('activities')->currentPage());
    }

    public function test_details_redact_credential_like_values_and_logs_are_read_only(): void
    {
        $activityId = $this->insertActivity([
            'actor_type' => 'super_admin',
            'actor_name' => 'Owner',
            'username' => 'activity-owner',
            'module' => 'Authentication',
            'action' => 'login',
            'description' => 'Auth event password=NeverExposeThis token=AnotherSecret session_id=SessionSecret',
            'affected_record_id' => 'subject-7',
            'user_agent' => 'Browser/1.0 authorization=BearerSecret',
        ]);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.activity-logs.show', $activityId))
            ->assertOk()
            ->assertSeeText('password=[redacted]')
            ->assertSeeText('token=[redacted]')
            ->assertSeeText('session_id=[redacted]')
            ->assertSeeText('authorization=[redacted]')
            ->assertDontSee('NeverExposeThis')
            ->assertDontSee('AnotherSecret')
            ->assertDontSee('SessionSecret')
            ->assertDontSee('BearerSecret');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->patch(route('super-admin.activity-logs.show', $activityId))
            ->assertStatus(405);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->delete(route('super-admin.activity-logs.show', $activityId))
            ->assertStatus(405);

        $this->assertSame(1, DB::table('audit_logs')->count());
    }

    private function insertActivity(array $overrides = []): int
    {
        return (int) DB::table('audit_logs')->insertGetId(array_merge([
            'actor_type' => 'super_admin',
            'actor_id' => $this->superAdminId,
            'actor_name' => 'Sam Owner',
            'username' => null,
            'user_agent' => null,
            'action' => 'updated',
            'module' => 'System Settings',
            'description' => 'Updated application settings.',
            'affected_record_id' => null,
            'ip_address' => '203.0.113.12',
            'created_at' => now(),
        ], $overrides));
    }
}
