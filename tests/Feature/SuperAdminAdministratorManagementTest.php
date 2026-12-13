<?php

namespace Tests\Feature;

use App\Models\SuperAdmin;
use App\Rules\PasswordByteLimit;
use App\Support\SystemSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Tests\TestCase;

class SuperAdminAdministratorManagementTest extends TestCase
{
    private int $superAdminId;

    private int $secondSuperAdminId;

    private int $inactiveSuperAdminId;

    private int $existingAdministratorId;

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

        $this->existingAdministratorId = DB::table('administrator')->insertGetId([
            'first_name' => 'Existing',
            'last_name' => 'Administrator',
            'username' => 'existing-admin',
            'password_hash' => Hash::make('OldPassword123!'),
        ]);

        $statusMigration = require base_path(
            'database/migrations/2026_12_08_000002_add_is_active_to_administrator_table.php'
        );
        $statusMigration->up();

        $passwordMigration = require base_path(
            'database/migrations/2026_12_14_000001_add_must_change_password_to_administrator_table.php'
        );
        $passwordMigration->up();

        $superAdminsMigration = require base_path(
            'database/migrations/2026_12_08_000001_create_super_admins_table.php'
        );
        $superAdminsMigration->up();

        $auditLogsMigration = require base_path(
            'database/migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditLogsMigration->up();

        $this->superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'sam-owner',
            'password_hash' => Hash::make('SuperPassword123!'),
            'is_active' => true,
        ]);
        $this->secondSuperAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Taylor',
            'last_name' => 'Owner',
            'username' => 'taylor-owner',
            'password_hash' => Hash::make('AnotherSuperPassword123!'),
            'is_active' => true,
        ]);
        $this->inactiveSuperAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Inactive',
            'last_name' => 'Owner',
            'username' => 'inactive-owner',
            'password_hash' => Hash::make('InactiveSuperPassword123!'),
            'is_active' => false,
        ]);

        $notificationsMigration = require base_path(
            'database/migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationsMigration->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('super_admins');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_super_admin_can_search_filter_paginate_and_view_administrator_accounts(): void
    {
        $this->assertDatabaseHas('administrator', [
            'admin_id' => $this->existingAdministratorId,
            'is_active' => true,
        ]);
        DB::table('audit_logs')->insert([
            'actor_type' => 'admin',
            'actor_id' => $this->existingAdministratorId,
            'actor_name' => 'Existing Administrator',
            'action' => 'login',
            'module' => 'Authentication',
            'description' => 'Administrator signed in.',
            'created_at' => now(),
        ]);

        for ($index = 0; $index < 16; $index++) {
            DB::table('administrator')->insert([
                'first_name' => 'Market',
                'last_name' => 'Admin '.$index,
                'username' => 'market-admin-'.$index,
                'password_hash' => Hash::make('OldPassword123!'),
                'is_active' => $index % 2 === 0,
            ]);
        }

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.administrators.index'))
            ->assertOk()
            ->assertSeeText('Administrator Management')
            ->assertSeeText('ADM-0001')
            ->assertSeeText('Market Admin 0')
            ->assertSeeText('Next');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.administrators.index', [
                'q' => 'Market Admin 1',
                'status' => 'inactive',
            ]))
            ->assertOk()
            ->assertSeeText('market-admin-1')
            ->assertDontSeeText('market-admin-10')
            ->assertSeeText('Clear filters');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.administrators.index', ['q' => 'ADM-0001']))
            ->assertOk()
            ->assertSeeText('existing-admin')
            ->assertSeeText('ADM-0001');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.administrators.show', $this->existingAdministratorId))
            ->assertOk()
            ->assertSeeText('Existing Administrator')
            ->assertSeeText('ADM-0001')
            ->assertSeeText('existing-admin')
            ->assertSeeText('Account created')
            ->assertSeeText('Administrator signed in.')
            ->assertDontSeeText('OldPassword123!');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.administrators.create'))
            ->assertOk()
            ->assertSeeText('Create an active Market Administrator account')
            ->assertSeeText('system will generate a unique username')
            ->assertDontSee('name="username"', false)
            ->assertDontSee('name="password"', false)
            ->assertDontSee('name="password_confirmation"', false);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.administrators.edit', $this->existingAdministratorId))
            ->assertOk()
            ->assertSeeText('Update profile information')
            ->assertSeeText('ADM-0001')
            ->assertDontSee('name="password"', false);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.administrators.password.edit', $this->existingAdministratorId))
            ->assertOk()
            ->assertSeeText('Confirm new password')
            ->assertSeeText('ADM-0001')
            ->assertDontSee('OldPassword123!');
    }

    public function test_dashboard_counts_administrator_statuses_after_the_migration(): void
    {
        DB::table('administrator')->insert([
            'first_name' => 'Inactive',
            'last_name' => 'Administrator',
            'username' => 'inactive-admin',
            'password_hash' => Hash::make('OldPassword123!'),
            'is_active' => false,
        ]);

        $response = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.dashboard'))
            ->assertOk();

        $html = $response->getContent();
        $this->assertMatchesRegularExpression(
            '/<span class="stat-label">Active Administrators<\\/span>\\s*<strong class="stat-value unavailable">\\s*1\\s*<\\/strong>/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<span class="stat-label">Inactive Administrators<\\/span>\\s*<strong class="stat-value unavailable">\\s*1\\s*<\\/strong>/s',
            $html
        );
    }

    public function test_super_admin_can_create_an_account_with_one_time_generated_credentials(): void
    {
        $existingPasswordHash = DB::table('administrator')
            ->where('admin_id', $this->existingAdministratorId)
            ->value('password_hash');

        $response = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.administrators.store'), array_merge(
                $this->validAccountData(),
                [
                    'username' => 'existing-admin',
                    'password' => 'ClientSuppliedPassword123!',
                    'password_confirmation' => 'ClientSuppliedPassword123!',
                ]
            ))
            ->assertOk()
            ->assertViewIs('super-admin.administrators.created')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSessionMissing('temporary_password');

        $credentials = $response->viewData('credentials');
        $temporaryPassword = $credentials['temporary_password'];
        $this->assertStringNotContainsString(
            $temporaryPassword,
            serialize(app('session.store')->all())
        );
        $this->assertSame('New Admin', $credentials['full_name']);
        $this->assertSame('ADM-0002', $credentials['login_id']);
        $this->assertSame('marketadmin0001', $credentials['username']);
        $this->assertNotSame('ClientSuppliedPassword123!', $temporaryPassword);
        $this->assertGreaterThanOrEqual(
            app(SystemSettings::class)->minimumPasswordLength(),
            strlen($temporaryPassword)
        );
        $this->assertTrue(Validator::make(['password' => $temporaryPassword], [
            'password' => [
                'required',
                'string',
                'max:255',
                new PasswordByteLimit,
                Password::min(app(SystemSettings::class)->minimumPasswordLength())
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ],
        ])->passes());
        $response->assertSeeText('New Admin')
            ->assertSeeText('ADM-0002')
            ->assertSeeText('marketadmin0001')
            ->assertSeeText($temporaryPassword);

        $created = DB::table('administrator')->where('admin_id', 2)->first();

        $this->assertSame('marketadmin0001', $created->username);
        $this->assertSame(1, (int) $created->is_active);
        $this->assertSame(1, (int) $created->must_change_password);
        $this->assertNotSame($temporaryPassword, $created->password_hash);
        $this->assertTrue(Hash::check($temporaryPassword, $created->password_hash));
        $this->assertFalse(Hash::check('ClientSuppliedPassword123!', $created->password_hash));
        $this->assertSame('existing-admin', DB::table('administrator')
            ->where('admin_id', $this->existingAdministratorId)
            ->value('username'));
        $this->assertSame($existingPasswordHash, DB::table('administrator')
            ->where('admin_id', $this->existingAdministratorId)
            ->value('password_hash'));
        $auditDescriptions = DB::table('audit_logs')
            ->where('module', 'Administrator Management')
            ->where('affected_record_id', (string) $created->admin_id)
            ->pluck('description')
            ->implode(' ');
        $this->assertStringNotContainsString($temporaryPassword, $auditDescriptions);
        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.administrators.show', 2))
            ->assertOk()
            ->assertSeeText('ADM-0002')
            ->assertDontSeeText($temporaryPassword);

        foreach ([$this->superAdminId, $this->secondSuperAdminId] as $superAdminId) {
            $notification = SuperAdmin::query()
                ->findOrFail($superAdminId)
                ->notifications()
                ->sole();
            $this->assertSame('administrator.account.created', $notification->data['event_type']);
            $this->assertStringContainsString('created and activated', $notification->data['message']);
            $this->assertSame([
                'route' => 'super-admin.administrators.show',
                'parameters' => ['administrator' => 2],
            ], $notification->data['destination']);
            $payload = json_encode($notification->data);
            $this->assertStringNotContainsString($temporaryPassword, $payload);
            $this->assertStringNotContainsString($created->password_hash, $payload);
        }
        $this->assertSame(
            0,
            SuperAdmin::query()->findOrFail($this->inactiveSuperAdminId)->notifications()->count()
        );

        $this->assertSame(2, DB::table('administrator')->count());
    }

    public function test_generated_usernames_skip_existing_names_and_remain_unique(): void
    {
        DB::table('administrator')->insert([
            'first_name' => 'Custom',
            'last_name' => 'Username',
            'username' => 'marketadmin0001',
            'password_hash' => Hash::make('ExistingPassword123!'),
        ]);

        $firstResponse = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.administrators.store'), $this->validAccountData())
            ->assertOk();
        $firstCredentials = $firstResponse->viewData('credentials');

        $secondResponse = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.administrators.store'), $this->validAccountData())
            ->assertOk();
        $secondCredentials = $secondResponse->viewData('credentials');

        $this->assertSame('marketadmin0002', $firstCredentials['username']);
        $this->assertSame('marketadmin0003', $secondCredentials['username']);
        $this->assertSame(
            1,
            DB::table('administrator')
                ->where('username', 'marketadmin0002')
                ->count()
        );
        $this->assertSame(
            1,
            DB::table('administrator')
                ->where('username', 'marketadmin0003')
                ->count()
        );
    }

    public function test_new_administrator_must_change_password_before_accessing_admin_pages(): void
    {
        $creationResponse = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.administrators.store'), $this->validAccountData())
            ->assertOk();
        $credentials = $creationResponse->viewData('credentials');
        $ipAddress = inet_ntop(random_bytes(16));

        $this->withServerVariables(['REMOTE_ADDR' => $ipAddress])
            ->post(route('admin.login.submit'), [
                'login_id' => $credentials['login_id'],
                'password' => $credentials['temporary_password'],
            ])
            ->assertRedirect(route('admin.password.edit'))
            ->assertSessionHas('admin_id', $credentials['administrator_id']);

        $this->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.password.edit'));
        $this->get(route('admin.notifications.index'))
            ->assertRedirect(route('admin.password.edit'));
        $this->get(route('admin.password.edit'))
            ->assertOk()
            ->assertSeeText('A password change is required');
    }

    public function test_forced_password_change_validates_password_and_unblocks_admin_afterward(): void
    {
        $creationResponse = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.administrators.store'), $this->validAccountData())
            ->assertOk();
        $credentials = $creationResponse->viewData('credentials');

        $this->withServerVariables(['REMOTE_ADDR' => inet_ntop(random_bytes(16))])
            ->post(route('admin.login.submit'), [
                'login_id' => $credentials['login_id'],
                'password' => $credentials['temporary_password'],
            ])
            ->assertRedirect(route('admin.password.edit'));

        $this->from(route('admin.password.edit'))
            ->put(route('admin.password.update'), [
                'password' => 'Short1!',
                'password_confirmation' => 'Short1!',
            ])
            ->assertRedirect(route('admin.password.edit'))
            ->assertSessionHasErrors('password');

        $this->from(route('admin.password.edit'))
            ->put(route('admin.password.update'), [
                'password' => 'AnotherStrongPassword123!',
                'password_confirmation' => 'DifferentStrongPassword123!',
            ])
            ->assertRedirect(route('admin.password.edit'))
            ->assertSessionHasErrors('password');

        $this->from(route('admin.password.edit'))
            ->put(route('admin.password.update'), [
                'password' => $credentials['temporary_password'],
                'password_confirmation' => $credentials['temporary_password'],
            ])
            ->assertRedirect(route('admin.password.edit'))
            ->assertSessionHasErrors('password');

        $previousSessionId = app('session.store')->getId();
        $this->put(route('admin.password.update'), [
            'password' => 'NewPermanentPassword123!',
            'password_confirmation' => 'NewPermanentPassword123!',
        ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('admin_id', $credentials['administrator_id'])
            ->assertSessionHas('success', 'Your password has been updated.');

        $this->assertNotSame($previousSessionId, app('session.store')->getId());
        $this->assertDatabaseHas('administrator', [
            'admin_id' => $credentials['administrator_id'],
            'must_change_password' => false,
        ]);
        $passwordHash = DB::table('administrator')
            ->where('admin_id', $credentials['administrator_id'])
            ->value('password_hash');
        $this->assertTrue(Hash::check('NewPermanentPassword123!', $passwordHash));
        $this->assertFalse(Hash::check($credentials['temporary_password'], $passwordHash));
        $this->get(route('admin.password.edit'))
            ->assertRedirect(route('admin.dashboard'));

        $this->post(route('admin.logout'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_id');
        $this->from(route('admin.login'))
            ->post(route('admin.login.submit'), [
                'login_id' => $credentials['login_id'],
                'password' => $credentials['temporary_password'],
            ])
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_id')
            ->assertSessionHasErrors('login_id');
        $this->post(route('admin.login.submit'), [
            'login_id' => $credentials['login_id'],
            'password' => 'NewPermanentPassword123!',
        ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('admin_id', $credentials['administrator_id']);
    }

    public function test_admin_can_log_out_while_a_password_change_is_required(): void
    {
        $creationResponse = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.administrators.store'), $this->validAccountData())
            ->assertOk();
        $credentials = $creationResponse->viewData('credentials');

        $this->withSession(['admin_id' => $credentials['administrator_id']])
            ->post(route('admin.logout'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_id');
    }

    public function test_notification_storage_failure_does_not_undo_administrator_creation(): void
    {
        Schema::dropIfExists('notifications');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.administrators.store'), $this->validAccountData())
            ->assertOk()
            ->assertViewIs('super-admin.administrators.created');

        $this->assertDatabaseHas('administrator', [
            'admin_id' => 2,
            'username' => 'marketadmin0001',
            'is_active' => true,
            'must_change_password' => true,
        ]);
        $this->assertFalse(Schema::hasTable('notifications'));
    }

    public function test_super_admin_can_edit_profile_without_changing_the_password(): void
    {
        $passwordHash = DB::table('administrator')
            ->where('admin_id', $this->existingAdministratorId)
            ->value('password_hash');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->from(route('super-admin.administrators.edit', $this->existingAdministratorId))
            ->put(route('super-admin.administrators.update', $this->existingAdministratorId), [
                'first_name' => 'Updated',
                'last_name' => 'Administrator',
                'username' => 'updated-admin',
            ])
            ->assertRedirect(route('super-admin.administrators.show', $this->existingAdministratorId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('administrator', [
            'admin_id' => $this->existingAdministratorId,
            'first_name' => 'Updated',
            'username' => 'updated-admin',
            'password_hash' => $passwordHash,
        ]);

        DB::table('administrator')->insert([
            'first_name' => 'Other',
            'last_name' => 'Administrator',
            'username' => 'reserved-name',
            'password_hash' => Hash::make('OldPassword123!'),
            'is_active' => true,
        ]);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->from(route('super-admin.administrators.edit', $this->existingAdministratorId))
            ->put(route('super-admin.administrators.update', $this->existingAdministratorId), [
                'first_name' => 'Updated',
                'last_name' => 'Administrator',
                'username' => 'reserved-name',
            ])
            ->assertRedirect(route('super-admin.administrators.edit', $this->existingAdministratorId))
            ->assertSessionHasErrors('username');
    }

    public function test_super_admin_can_activate_and_deactivate_accounts_and_sessions_are_revoked(): void
    {
        DB::table('administrator')
            ->where('admin_id', $this->existingAdministratorId)
            ->update(['is_active' => false]);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->patch(route('super-admin.administrators.status', $this->existingAdministratorId), [
                'is_active' => 1,
            ])
            ->assertRedirect(route('super-admin.administrators.show', $this->existingAdministratorId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('administrator', [
            'admin_id' => $this->existingAdministratorId,
            'is_active' => true,
        ]);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->patch(route('super-admin.administrators.status', $this->existingAdministratorId), [
                'is_active' => 0,
            ])
            ->assertRedirect(route('super-admin.administrators.show', $this->existingAdministratorId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('administrator', [
            'admin_id' => $this->existingAdministratorId,
            'is_active' => false,
        ]);
        foreach ([$this->superAdminId, $this->secondSuperAdminId] as $superAdminId) {
            $notifications = SuperAdmin::query()
                ->findOrFail($superAdminId)
                ->notifications()
                ->get();
            $this->assertCount(2, $notifications);
            $categories = $notifications
                ->map(fn ($notification): string => $notification->data['event_type'])
                ->sort()
                ->values()
                ->all();
            $this->assertSame([
                'administrator.account.activated',
                'administrator.account.deactivated',
            ], $categories);
        }
        $this->assertSame(
            0,
            SuperAdmin::query()->findOrFail($this->inactiveSuperAdminId)->notifications()->count()
        );

        $this->withSession(['admin_id' => $this->existingAdministratorId])
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_id')
            ->assertSessionHasErrors('login_id');

        $deletedAdministratorId = DB::table('administrator')->insertGetId([
            'first_name' => 'Deleted',
            'last_name' => 'Administrator',
            'username' => 'deleted-admin',
            'password_hash' => Hash::make('OldPassword123!'),
            'is_active' => true,
        ]);
        DB::table('administrator')->where('admin_id', $deletedAdministratorId)->delete();

        $this->withSession(['admin_id' => $deletedAdministratorId])
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_id');
    }

    public function test_inactive_administrators_cannot_log_in(): void
    {
        DB::table('administrator')
            ->where('admin_id', $this->existingAdministratorId)
            ->update(['is_active' => false]);

        $this->from(route('admin.login'))->post(route('admin.login.submit'), [
            'login_id' => 'ADM-0001',
            'password' => 'OldPassword123!',
        ])
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_id')
            ->assertSessionHasErrors('login_id');
    }

    public function test_existing_market_admin_can_authenticate_with_derived_id_without_password_reset(): void
    {
        $passwordHash = DB::table('administrator')
            ->where('admin_id', $this->existingAdministratorId)
            ->value('password_hash');

        $this->withSession([
            'super_admin_id' => $this->superAdminId,
            'vendor_id' => 28,
        ]);
        $previousSessionId = app('session.store')->getId();

        $this->post(route('admin.login.submit'), [
            'login_id' => 'ADM-0001',
            'password' => 'OldPassword123!',
        ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('admin_id', $this->existingAdministratorId)
            ->assertSessionHas('super_admin_id', $this->superAdminId)
            ->assertSessionHas('vendor_id', 28);

        $this->assertNotSame($previousSessionId, app('session.store')->getId());
        $this->assertSame(
            $passwordHash,
            DB::table('administrator')
                ->where('admin_id', $this->existingAdministratorId)
                ->value('password_hash')
        );
        $this->assertTrue(Hash::check(
            'OldPassword123!',
            DB::table('administrator')
                ->where('admin_id', $this->existingAdministratorId)
                ->value('password_hash')
        ));
        $this->assertDatabaseHas('administrator', [
            'admin_id' => $this->existingAdministratorId,
            'must_change_password' => false,
        ]);
        $this->withSession(['admin_id' => $this->existingAdministratorId])
            ->get(route('admin.password.edit'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_market_admin_login_rejects_wrong_role_malformed_ids_and_incorrect_passwords(): void
    {
        foreach ([
            'ADM-1',
            'ADM-00001',
            'SA-0001',
            'existing-admin',
        ] as $loginId) {
            $this->withServerVariables(['REMOTE_ADDR' => inet_ntop(random_bytes(16))])
                ->from(route('admin.login'))
                ->post(route('admin.login.submit'), [
                    'login_id' => $loginId,
                    'password' => 'OldPassword123!',
                ])
                ->assertRedirect(route('admin.login'))
                ->assertSessionMissing('admin_id')
                ->assertSessionHasErrors('login_id');
        }

        $this->withServerVariables(['REMOTE_ADDR' => inet_ntop(random_bytes(16))])
            ->from(route('admin.login'))
            ->post(route('admin.login.submit'), [
                'login_id' => 'ADM-0001',
                'password' => 'incorrect-password',
            ])
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_id')
            ->assertSessionHasErrors('login_id');
    }

    public function test_market_admin_login_ids_above_four_digits_authenticate_without_truncation(): void
    {
        DB::table('administrator')->insert([
            'admin_id' => 10000,
            'first_name' => 'Large',
            'last_name' => 'Identifier',
            'username' => 'large-id-admin',
            'password_hash' => Hash::make('LargeIdPassword123!'),
            'is_active' => true,
        ]);

        $this->post(route('admin.login.submit'), [
            'login_id' => 'ADM-10000',
            'password' => 'LargeIdPassword123!',
        ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('admin_id', 10000);
    }

    public function test_super_admin_can_reset_password_with_confirmation_and_hashed_storage(): void
    {
        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->from(route('super-admin.administrators.password.edit', $this->existingAdministratorId))
            ->put(route('super-admin.administrators.password.update', $this->existingAdministratorId), [
                'password' => 'ResetPassword123!',
                'password_confirmation' => 'DifferentPassword123!',
            ])
            ->assertRedirect(route('super-admin.administrators.password.edit', $this->existingAdministratorId))
            ->assertSessionHasErrors('password');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->put(route('super-admin.administrators.password.update', $this->existingAdministratorId), [
                'password' => 'ResetPassword123!',
                'password_confirmation' => 'ResetPassword123!',
            ])
            ->assertRedirect(route('super-admin.administrators.show', $this->existingAdministratorId))
            ->assertSessionHas('success');

        $passwordHash = DB::table('administrator')
            ->where('admin_id', $this->existingAdministratorId)
            ->value('password_hash');

        $this->assertNotSame('ResetPassword123!', $passwordHash);
        $this->assertTrue(Hash::check('ResetPassword123!', $passwordHash));

        foreach ([$this->superAdminId, $this->secondSuperAdminId] as $superAdminId) {
            $notification = SuperAdmin::query()
                ->findOrFail($superAdminId)
                ->notifications()
                ->sole();
            $this->assertSame('administrator.account.password_reset', $notification->data['event_type']);
            $payload = json_encode($notification->data);
            $this->assertStringNotContainsString('ResetPassword123!', $payload);
            $this->assertStringNotContainsString($passwordHash, $payload);
            $this->assertStringNotContainsString('password_hash', $payload);
        }
        $this->assertSame(
            0,
            SuperAdmin::query()->findOrFail($this->inactiveSuperAdminId)->notifications()->count()
        );

        $this->post(route('admin.login.submit'), [
            'login_id' => 'ADM-0001',
            'password' => 'ResetPassword123!',
        ])->assertRedirect(route('admin.dashboard'));
    }

    public function test_all_management_actions_are_audited_with_super_admin_actor_and_account_id(): void
    {
        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.administrators.store'), $this->validAccountData());

        $administratorId = (int) DB::table('administrator')
            ->where('username', 'marketadmin0001')
            ->value('admin_id');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->put(route('super-admin.administrators.update', $administratorId), [
                'first_name' => 'New',
                'last_name' => 'Admin Updated',
                'username' => 'new-admin-updated',
            ]);

        foreach ([false, true] as $isActive) {
            $this->withSession(['super_admin_id' => $this->superAdminId])
                ->patch(route('super-admin.administrators.status', $administratorId), [
                    'is_active' => $isActive,
                ]);
        }

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->put(route('super-admin.administrators.password.update', $administratorId), [
                'password' => 'ResetPassword123!',
                'password_confirmation' => 'ResetPassword123!',
            ]);

        foreach (['created', 'updated', 'deactivated', 'activated', 'password_reset'] as $action) {
            $this->assertDatabaseHas('audit_logs', [
                'actor_type' => 'super_admin',
                'actor_id' => $this->superAdminId,
                'action' => $action,
                'module' => 'Administrator Management',
                'affected_record_id' => (string) $administratorId,
            ]);
        }
    }

    public function test_unauthenticated_and_market_administrator_sessions_cannot_access_management(): void
    {
        $this->get(route('super-admin.administrators.index'))
            ->assertRedirect(route('super-admin.login'));

        $this->get(route('super-admin.administrators.create'))
            ->assertRedirect(route('super-admin.login'));

        $this->withSession(['admin_id' => $this->existingAdministratorId])
            ->get(route('super-admin.administrators.index'))
            ->assertRedirect(route('super-admin.login'));

        $this->withSession(['admin_id' => $this->existingAdministratorId])
            ->post(route('super-admin.administrators.store'), $this->validAccountData())
            ->assertRedirect(route('super-admin.login'));
    }

    private function validAccountData(): array
    {
        return [
            'first_name' => 'New',
            'last_name' => 'Admin',
        ];
    }
}
