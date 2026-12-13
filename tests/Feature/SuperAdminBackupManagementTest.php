<?php

namespace Tests\Feature;

use App\Models\SuperAdmin;
use App\Support\DatabaseBackupException;
use App\Support\DatabaseBackupManager;
use App\Support\MySqlDumpExporter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class SuperAdminBackupManagementTest extends TestCase
{
    private int $superAdminId;

    private int $inactiveSuperAdminId;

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

        $this->superAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Sam',
            'last_name' => 'Owner',
            'username' => 'backup-owner',
            'password_hash' => Hash::make('SuperPassword123!'),
            'is_active' => true,
        ]);
        $this->inactiveSuperAdminId = DB::table('super_admins')->insertGetId([
            'first_name' => 'Inactive',
            'last_name' => 'Owner',
            'username' => 'inactive-backup-owner',
            'password_hash' => Hash::make('InactivePassword123!'),
            'is_active' => false,
        ]);

        $notificationsMigration = require base_path(
            'database/migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationsMigration->up();

        Storage::fake('backups');
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('super_admins');

        parent::tearDown();
    }

    public function test_only_super_admin_can_access_backup_management_routes(): void
    {
        $filename = 'database-backup-20261201-090000-abcdef123456.sql';
        Storage::disk('backups')->put($filename, 'backup contents');

        $this->get(route('super-admin.backups.index'))
            ->assertRedirect(route('super-admin.login'));
        $this->get(route('super-admin.backups.download', $filename))
            ->assertRedirect(route('super-admin.login'));
        $this->delete(route('super-admin.backups.destroy', $filename), ['confirmed' => 'yes'])
            ->assertRedirect(route('super-admin.login'));

        foreach ([
            ['admin_id' => 17],
            ['market_staff_id' => 28],
            ['vendor_id' => 39],
        ] as $session) {
            $this->withSession($session)
                ->get(route('super-admin.backups.index'))
                ->assertRedirect(route('super-admin.login'));

            $this->withSession($session)
                ->post(route('super-admin.backups.store'))
                ->assertRedirect(route('super-admin.login'));

            $this->withSession($session)
                ->get(route('super-admin.backups.download', $filename))
                ->assertRedirect(route('super-admin.login'));

            $this->withSession($session)
                ->delete(route('super-admin.backups.destroy', $filename), ['confirmed' => 'yes'])
                ->assertRedirect(route('super-admin.login'));
        }

        $this->assertTrue(Storage::disk('backups')->exists($filename));

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.backups.index'))
            ->assertOk()
            ->assertSeeText('Backup Management')
            ->assertSeeText('Create database backup')
            ->assertSeeText('No automatic deletion');
    }

    public function test_super_admin_can_create_a_backup_and_creation_is_audited(): void
    {
        $this->fakeExporter(function (string $destination): void {
            file_put_contents($destination, "-- test database export\n");
        });

        $response = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.backups.store'))
            ->assertRedirect(route('super-admin.backups.index'))
            ->assertSessionHas('success');

        $filename = array_values(array_filter(
            Storage::disk('backups')->files(),
            static fn (string $file): bool => str_ends_with($file, '.sql')
        ))[0];

        $this->assertMatchesRegularExpression(
            '/\Adatabase-backup-\d{8}-\d{6}-[a-z0-9]{12}\.sql\z/',
            $filename
        );
        $this->assertSame(
            "-- test database export\n",
            file_get_contents(Storage::disk('backups')->path($filename))
        );
        $checksum = hash('sha256', "-- test database export\n");
        $this->assertSame(
            $checksum,
            trim(file_get_contents(Storage::disk('backups')->path($filename.'.sha256')))
        );
        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.backups.index'))
            ->assertOk()
            ->assertSeeText($checksum)
            ->assertSeeText('do not prove a backup can be restored');
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'super_admin',
            'actor_id' => $this->superAdminId,
            'action' => 'backup_created',
            'module' => 'Backup Management',
            'affected_record_id' => $filename,
        ]);
        $notification = SuperAdmin::query()
            ->findOrFail($this->superAdminId)
            ->notifications()
            ->sole();
        $this->assertSame('system.backup.completed', $notification->data['event_type']);
        $this->assertSame($filename, $notification->data['related_record_id']);
        $this->assertSame([
            'route' => 'super-admin.backups.index',
            'parameters' => [],
        ], $notification->data['destination']);
        $this->assertSame(
            0,
            SuperAdmin::query()->findOrFail($this->inactiveSuperAdminId)->notifications()->count()
        );
        $response->assertDontSee('SuperPassword123!');
        $this->assertStringNotContainsString(
            'SuperPassword123!',
            (string) DB::table('audit_logs')->value('description')
        );
    }

    public function test_failed_backup_is_reported_without_retaining_a_partial_file(): void
    {
        $exporter = Mockery::mock(MySqlDumpExporter::class);
        $exporter->shouldReceive('export')
            ->once()
            ->andThrow(new DatabaseBackupException('Database export failed.'));
        $this->app->instance(MySqlDumpExporter::class, $exporter);

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.backups.store'))
            ->assertRedirect(route('super-admin.backups.index'))
            ->assertSessionHas('error', 'Database export failed.');

        $this->assertSame([], Storage::disk('backups')->files());
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'backup_created',
            'module' => 'Backup Management',
        ]);
        $notification = SuperAdmin::query()
            ->findOrFail($this->superAdminId)
            ->notifications()
            ->sole();
        $this->assertSame('system.backup.failed', $notification->data['event_type']);
        $this->assertSame(
            0,
            SuperAdmin::query()->findOrFail($this->inactiveSuperAdminId)->notifications()->count()
        );
    }

    public function test_backup_history_lists_only_completed_backup_files_and_download_is_protected(): void
    {
        $older = 'database-backup-20261201-090000-abcdef123456.sql';
        $newer = 'database-backup-20261202-100000-fedcba654321.sql';
        Storage::disk('backups')->put($older, 'older backup');
        Storage::disk('backups')->put($newer, 'newer backup');
        Storage::disk('backups')->put('unrecognized.sql', 'not a managed backup');
        Storage::disk('backups')->put(
            'database-backup-20261203-110000-aabbccddeeff.sql',
            ''
        );

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.backups.index'))
            ->assertOk()
            ->assertSeeText($newer)
            ->assertSeeText($older)
            ->assertDontSeeText('unrecognized.sql')
            ->assertSeeText('Available');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.backups.download', $newer))
            ->assertOk()
            ->assertDownload($newer);
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'super_admin',
            'actor_id' => $this->superAdminId,
            'action' => 'backup_downloaded',
            'module' => 'Backup Management',
            'description' => 'Downloaded database backup '.$newer,
            'affected_record_id' => $newer,
        ]);
        $this->assertNotNull(
            DB::table('audit_logs')
                ->where('action', 'backup_downloaded')
                ->where('affected_record_id', $newer)
                ->value('created_at')
        );

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.backups.download', 'unrecognized.sql'))
            ->assertNotFound();
    }

    public function test_backup_deletion_requires_confirmation_and_is_audited(): void
    {
        $filename = 'database-backup-20261201-090000-abcdef123456.sql';
        Storage::disk('backups')->put($filename, 'backup contents');

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->delete(route('super-admin.backups.destroy', $filename))
            ->assertSessionHasErrors('confirmed');

        $this->assertTrue(Storage::disk('backups')->exists($filename));

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->delete(route('super-admin.backups.destroy', $filename), ['confirmed' => 'yes'])
            ->assertRedirect(route('super-admin.backups.index'))
            ->assertSessionHas('success');

        $this->assertFalse(Storage::disk('backups')->exists($filename));
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'super_admin',
            'action' => 'backup_deleted',
            'module' => 'Backup Management',
            'affected_record_id' => $filename,
        ]);
    }

    public function test_invalid_backup_paths_cannot_download_or_delete_files_outside_storage(): void
    {
        $outsidePath = dirname(Storage::disk('backups')->path(''))
            .DIRECTORY_SEPARATOR.'outside-backup.sql';
        file_put_contents($outsidePath, 'must remain untouched');

        try {
            $this->withSession(['super_admin_id' => $this->superAdminId])
                ->get('/super-admin/backups/%2e%2e%2foutside-backup.sql/download')
                ->assertNotFound();

            $this->withSession(['super_admin_id' => $this->superAdminId])
                ->delete('/super-admin/backups/%2e%2e%2foutside-backup.sql', ['confirmed' => 'yes'])
                ->assertNotFound();

            $this->assertSame('must remain untouched', file_get_contents($outsidePath));
        } finally {
            unlink($outsidePath);
        }
    }

    public function test_backup_views_and_audit_records_do_not_expose_database_credentials(): void
    {
        $secret = 'backup-test-database-password';
        config(['database.connections.mysql.password' => $secret]);

        $this->fakeExporter(function (string $destination): void {
            file_put_contents($destination, "-- safe database export\n");
        });

        $this->withSession(['super_admin_id' => $this->superAdminId])
            ->post(route('super-admin.backups.store'))
            ->assertRedirect(route('super-admin.backups.index'));

        $response = $this->withSession(['super_admin_id' => $this->superAdminId])
            ->get(route('super-admin.backups.index'))
            ->assertOk();

        $this->assertStringNotContainsString($secret, $response->getContent());
        $this->assertStringNotContainsString(
            $secret,
            (string) DB::table('audit_logs')->value('description')
        );
        $this->assertSame(1, count(array_filter(
            Storage::disk('backups')->files(),
            static fn (string $file): bool => str_ends_with($file, '.sql')
        )));
    }

    public function test_backup_collision_does_not_overwrite_existing_backup(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');
        Str::createRandomStringsUsing(static fn (): string => 'abcdef123456');
        $filename = 'database-backup-20261211-080000-abcdef123456.sql';
        Storage::disk('backups')->put($filename, 'existing valid backup');
        $exporter = Mockery::mock(MySqlDumpExporter::class);
        $exporter->shouldReceive('export')
            ->once()
            ->andReturnUsing(static function (string $destination): void {
                file_put_contents($destination, 'new backup content');
            });
        $manager = new DatabaseBackupManager($exporter);

        try {
            try {
                $manager->create();
                $this->fail('Backup promotion must reject an existing filename.');
            } catch (DatabaseBackupException $exception) {
                $this->assertStringContainsString('without overwriting', $exception->getMessage());
            }
        } finally {
            Carbon::setTestNow();
            Str::createRandomStringsUsing();
        }

        $this->assertSame(
            'existing valid backup',
            file_get_contents(Storage::disk('backups')->path($filename))
        );
        $this->assertFalse(Storage::disk('backups')->exists($filename.'.sha256'));
        $this->assertSame([$filename], Storage::disk('backups')->files());
    }

    public function test_export_aborts_when_temporary_credential_permissions_cannot_be_secured(): void
    {
        $directory = sys_get_temp_dir()
            .DIRECTORY_SEPARATOR.'stallspace-backup-permissions-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $originalDefaultConnection = config('database.default');
        $originalMysqlConnection = config('database.connections.mysql');

        $exporter = new class($directory) extends MySqlDumpExporter
        {
            public ?string $credentialPath = null;

            public function __construct(private readonly string $directory) {}

            protected function privateDirectory(): string
            {
                return $this->directory;
            }

            protected function findDumpBinary(): ?string
            {
                return 'unused-mysqldump';
            }

            protected function secureCredentialFile(string $path): bool
            {
                $this->credentialPath = $path;

                return false;
            }
        };

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.database' => 'test_database',
        ]);

        try {
            try {
                $exporter->export($directory.DIRECTORY_SEPARATOR.'backup.sql');
                $this->fail('The export must abort when credential permissions cannot be secured.');
            } catch (DatabaseBackupException $exception) {
                $this->assertSame(
                    'Database client file permissions could not be secured. No backup was created.',
                    $exception->getMessage()
                );
            }

            $this->assertNotNull($exporter->credentialPath);
            $this->assertFileDoesNotExist($exporter->credentialPath);
            $remainingFiles = array_values(array_diff(scandir($directory), ['.', '..']));
            $this->assertSame([], $remainingFiles);
        } finally {
            config([
                'database.default' => $originalDefaultConnection,
                'database.connections.mysql' => $originalMysqlConnection,
            ]);
            rmdir($directory);
        }
    }

    public function test_native_exporter_refuses_non_mysql_connections(): void
    {
        config(['database.default' => 'sqlite']);

        try {
            (new MySqlDumpExporter)->export(storage_path('app/private/not-created.sql'));
            $this->fail('A SQLite connection must not be passed to mysqldump.');
        } catch (DatabaseBackupException $exception) {
            $this->assertStringContainsString('MySQL or MariaDB', $exception->getMessage());
        }
    }

    private function fakeExporter(callable $export): void
    {
        $exporter = Mockery::mock(MySqlDumpExporter::class);
        $exporter->shouldReceive('export')
            ->once()
            ->andReturnUsing($export);
        $this->app->instance(MySqlDumpExporter::class, $exporter);
    }
}
