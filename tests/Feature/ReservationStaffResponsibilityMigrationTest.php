<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\ReservationRequest;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReservationStaffResponsibilityMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        DB::statement('PRAGMA foreign_keys = ON');
        $this->createLegacySchema();
        $this->insertLegacyRecords();

        $migration = require database_path(
            'migrations/2026_12_12_000000_add_staff_responsibility_to_reservation_stall_tables.php'
        );
        $migration->up();
    }

    public function test_schema_and_conservative_backfill_use_only_historical_attribution(): void
    {
        $requestColumns = collect(DB::select("PRAGMA table_info('reservation_request_stall')"))
            ->keyBy('name');
        $reservationColumns = collect(DB::select("PRAGMA table_info('reservation_stall')"))
            ->keyBy('name');

        $this->assertSame(0, (int) $requestColumns['responsible_staff_id']->notnull);
        $this->assertSame(0, (int) $reservationColumns['responsible_staff_id']->notnull);
        $this->assertSame('integer', strtolower($requestColumns['responsible_staff_id']->type));
        $this->assertSame('integer', strtolower($reservationColumns['responsible_staff_id']->type));
        $this->assertSame('varchar', strtolower($reservationColumns['staff_verification_status']->type));
        $this->assertSame(1, (int) $reservationColumns['staff_verification_status']->notnull);
        $this->assertSame(
            "'Pending'",
            $reservationColumns['staff_verification_status']->dflt_value
        );
        $this->assertSame(0, (int) $reservationColumns['staff_verified_by_id']->notnull);
        $this->assertSame(0, (int) $reservationColumns['staff_verified_by_name']->notnull);
        $this->assertSame(0, (int) $reservationColumns['staff_verified_at']->notnull);
        $this->assertSame(0, (int) $reservationColumns['staff_verification_remarks']->notnull);

        $this->assertIndexExists(
            'reservation_request_stall',
            'reservation_request_stall_responsible_staff_index'
        );
        $this->assertIndexExists(
            'reservation_stall',
            'reservation_stall_responsible_staff_index'
        );
        $this->assertIndexExists(
            'reservation_stall',
            'reservation_stall_staff_verified_by_index'
        );

        $this->assertForeignKeyExists(
            'reservation_request_stall',
            'responsible_staff_id'
        );
        $this->assertForeignKeyExists(
            'reservation_stall',
            'responsible_staff_id'
        );
        $this->assertForeignKeyExists(
            'reservation_stall',
            'staff_verified_by_id'
        );

        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 201,
            'stall_id' => 501,
            'responsible_staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 101,
            'stall_id' => 501,
            'responsible_staff_id' => 1,
            'staff_verification_status' => 'Pending',
        ]);

        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 202,
            'stall_id' => 502,
            'responsible_staff_id' => 2,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 102,
            'stall_id' => 502,
            'responsible_staff_id' => 2,
        ]);

        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 203,
            'stall_id' => 503,
            'responsible_staff_id' => null,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 204,
            'stall_id' => 505,
            'responsible_staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 103,
            'stall_id' => 504,
            'responsible_staff_id' => null,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 104,
            'stall_id' => 505,
            'responsible_staff_id' => null,
        ]);

        $this->assertDatabaseHas('reservation', [
            'reservation_id' => 101,
            'staff_id' => 1,
        ]);
        $this->assertDatabaseHas('payment', [
            'payment_id' => 1,
            'reservation_id' => 101,
            'staff_id' => 1,
        ]);

        $reservationColumns = collect(DB::select("PRAGMA table_info('reservation')"))
            ->keyBy('name');
        $paymentColumns = collect(DB::select("PRAGMA table_info('payment')"))
            ->keyBy('name');
        $this->assertSame(1, (int) $reservationColumns['staff_id']->notnull);
        $this->assertSame(1, (int) $paymentColumns['staff_id']->notnull);

        $reservation = Reservation::query()->findOrFail(101);
        $responsibility = $reservation->stallResponsibilities()->firstOrFail();
        $this->assertSame(1, (int) $responsibility->responsible_staff_id);
        $this->assertSame(1, (int) $responsibility->responsibleStaff->staff_id);

        $request = ReservationRequest::query()->findOrFail(201);
        $requestResponsibility = $request->stallResponsibilities()->firstOrFail();
        $this->assertSame(1, (int) $requestResponsibility->responsibleStaff->staff_id);
    }

    public function test_staff_foreign_keys_reject_unknown_staff_ids(): void
    {
        try {
            DB::table('reservation_stall')->insert([
                'reservation_id' => 110,
                'stall_id' => 510,
                'responsible_staff_id' => 999,
            ]);
            $this->fail('The reservation-stall staff foreign key was not enforced.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        try {
            DB::table('reservation_request_stall')->insert([
                'request_id' => 210,
                'stall_id' => 511,
                'responsible_staff_id' => 999,
            ]);
            $this->fail('The request-stall staff foreign key was not enforced.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        try {
            DB::table('reservation_stall')->insert([
                'reservation_id' => 111,
                'stall_id' => 512,
                'staff_verified_by_id' => 999,
            ]);
            $this->fail('The verifier foreign key was not enforced.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function createLegacySchema(): void
    {
        Schema::create('market_staff', function (Blueprint $table): void {
            $table->integer('staff_id')->primary();
            $table->string('first_name');
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->integer('stall_id')->primary();
            $table->integer('staff_id');
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->integer('reservation_id')->primary();
            $table->integer('staff_id');
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->primary(['reservation_id', 'stall_id']);
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigInteger('request_id')->primary();
            $table->string('request_source');
            $table->integer('staff_id')->nullable();
            $table->string('request_status');
            $table->integer('reservation_id')->nullable();
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->bigInteger('request_id');
            $table->integer('stall_id');
            $table->primary(['request_id', 'stall_id']);
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->integer('payment_id')->primary();
            $table->integer('reservation_id');
            $table->integer('staff_id');
        });
    }

    private function insertLegacyRecords(): void
    {
        DB::table('market_staff')->insert([
            ['staff_id' => 1, 'first_name' => 'One'],
            ['staff_id' => 2, 'first_name' => 'Two'],
        ]);

        DB::table('stall')->insert([
            ['stall_id' => 501, 'staff_id' => 2],
            ['stall_id' => 502, 'staff_id' => 1],
            ['stall_id' => 503, 'staff_id' => 1],
            ['stall_id' => 504, 'staff_id' => 1],
            ['stall_id' => 505, 'staff_id' => 1],
        ]);

        DB::table('reservation')->insert([
            ['reservation_id' => 101, 'staff_id' => 1],
            ['reservation_id' => 102, 'staff_id' => 2],
            ['reservation_id' => 103, 'staff_id' => 1],
            ['reservation_id' => 104, 'staff_id' => 2],
        ]);

        DB::table('reservation_stall')->insert([
            ['reservation_id' => 101, 'stall_id' => 501],
            ['reservation_id' => 102, 'stall_id' => 502],
            ['reservation_id' => 103, 'stall_id' => 504],
            ['reservation_id' => 104, 'stall_id' => 505],
        ]);

        DB::table('reservation_requests')->insert([
            [
                'request_id' => 201,
                'request_source' => 'staff',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 101,
            ],
            [
                'request_id' => 202,
                'request_source' => 'vendor',
                'staff_id' => null,
                'request_status' => 'Approved',
                'reservation_id' => 102,
            ],
            [
                'request_id' => 203,
                'request_source' => 'vendor',
                'staff_id' => null,
                'request_status' => 'Pending',
                'reservation_id' => null,
            ],
            [
                'request_id' => 204,
                'request_source' => 'staff',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 104,
            ],
        ]);

        DB::table('reservation_request_stall')->insert([
            ['request_id' => 201, 'stall_id' => 501],
            ['request_id' => 202, 'stall_id' => 502],
            ['request_id' => 203, 'stall_id' => 503],
            ['request_id' => 204, 'stall_id' => 505],
        ]);

        DB::table('payment')->insert([
            ['payment_id' => 1, 'reservation_id' => 101, 'staff_id' => 1],
        ]);
    }

    private function assertIndexExists(string $table, string $indexName): void
    {
        $indexes = DB::select("PRAGMA index_list('{$table}')");

        $this->assertTrue(
            collect($indexes)->contains(
                fn ($index): bool => $index->name === $indexName
            ),
            "Expected index {$indexName} on {$table}."
        );
    }

    private function assertForeignKeyExists(string $table, string $column): void
    {
        $foreignKeys = DB::select("PRAGMA foreign_key_list('{$table}')");

        $this->assertTrue(
            collect($foreignKeys)->contains(
                fn ($foreignKey): bool => $foreignKey->from === $column
                    && $foreignKey->table === 'market_staff'
                    && $foreignKey->to === 'staff_id'
            ),
            "Expected {$column} on {$table} to reference market_staff.staff_id."
        );
    }
}
