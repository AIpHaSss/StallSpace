<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class AdministratorMustChangePasswordMigrationTest extends TestCase
{
    private Migration $migration;

    private int $existingAdministratorId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('administrator');
        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
        });

        $this->existingAdministratorId = DB::table('administrator')->insertGetId([
            'first_name' => 'Existing',
            'last_name' => 'Administrator',
            'username' => 'existing-admin',
            'password_hash' => 'existing-password-hash',
        ]);

        $this->migration = require base_path(
            'database/migrations/2026_12_14_000001_add_must_change_password_to_administrator_table.php'
        );
        $this->migration->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_forward_migration_preserves_existing_accounts_and_defaults_password_change_to_false(): void
    {
        $this->assertDatabaseHas('administrator', [
            'admin_id' => $this->existingAdministratorId,
            'first_name' => 'Existing',
            'last_name' => 'Administrator',
            'username' => 'existing-admin',
            'password_hash' => 'existing-password-hash',
            'must_change_password' => false,
        ]);

        $this->assertSame(1, DB::table('administrator')->count());
    }

    public function test_rollback_succeeds_when_no_administrator_requires_a_password_change(): void
    {
        $recordsBeforeRollback = $this->administratorRecords(includePasswordChangeFlag: false);

        $this->migration->down();

        $this->assertFalse(Schema::hasColumn('administrator', 'must_change_password'));
        $this->assertSame(
            $recordsBeforeRollback,
            $this->administratorRecords(includePasswordChangeFlag: false)
        );
    }

    public function test_rollback_is_blocked_without_changing_column_or_administrator_records(): void
    {
        DB::table('administrator')->insert([
            'first_name' => 'Temporary',
            'last_name' => 'Account',
            'username' => 'temporary-admin',
            'password_hash' => 'temporary-password-hash',
            'must_change_password' => true,
        ]);
        $recordsBeforeRollback = $this->administratorRecords();

        try {
            $this->migration->down();
            $this->fail('Rollback should be blocked while a temporary password is still active.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'until all affected administrators have changed their temporary passwords or have been safely handled',
                $exception->getMessage()
            );
        }

        $this->assertTrue(Schema::hasColumn('administrator', 'must_change_password'));
        $this->assertSame($recordsBeforeRollback, $this->administratorRecords());
    }

    public function test_rollback_is_a_no_op_when_the_administrator_table_is_missing(): void
    {
        Schema::dropIfExists('administrator');

        $this->migration->down();

        $this->assertFalse(Schema::hasTable('administrator'));
    }

    public function test_rollback_is_a_no_op_when_the_password_change_column_is_missing(): void
    {
        Schema::table('administrator', function (Blueprint $table): void {
            $table->dropColumn('must_change_password');
        });
        $recordsBeforeRollback = $this->administratorRecords(includePasswordChangeFlag: false);

        $this->migration->down();

        $this->assertTrue(Schema::hasTable('administrator'));
        $this->assertFalse(Schema::hasColumn('administrator', 'must_change_password'));
        $this->assertSame(
            $recordsBeforeRollback,
            $this->administratorRecords(includePasswordChangeFlag: false)
        );
    }

    private function administratorRecords(bool $includePasswordChangeFlag = true): array
    {
        $columns = [
            'admin_id',
            'first_name',
            'last_name',
            'username',
            'password_hash',
        ];

        if ($includePasswordChangeFlag) {
            $columns[] = 'must_change_password';
        }

        return DB::table('administrator')
            ->select($columns)
            ->orderBy('admin_id')
            ->get()
            ->map(static fn (object $record): array => (array) $record)
            ->all();
    }
}
