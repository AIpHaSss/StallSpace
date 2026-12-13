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
    }

    public function test_schema_and_pending_backfill_preserve_per_stall_ownership(): void
    {
        DB::table('market_staff')->insert([
            ['staff_id' => 3, 'first_name' => 'Three', 'status' => 'Inactive', 'activation_required' => false],
        ]);
        DB::table('stall')->insert([
            ['stall_id' => 506, 'staff_id' => 1],
            ['stall_id' => 507, 'staff_id' => 2],
        ]);
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Pending',
                'reservation_id' => null,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            ['request_id' => 205, 'stall_id' => 506],
            ['request_id' => 205, 'stall_id' => 507],
        ]);

        $this->runMigration();

        $reservationColumns = collect(DB::select("PRAGMA table_info('reservation')"))
            ->keyBy('name');
        $paymentColumns = collect(DB::select("PRAGMA table_info('payment')"))
            ->keyBy('name');
        $this->assertSame(1, (int) $reservationColumns['staff_id']->notnull);
        $this->assertSame(1, (int) $paymentColumns['staff_id']->notnull);

        $requestResponsibilityColumn = $this->column(
            'reservation_request_stall',
            'responsible_staff_id'
        );
        $reservationResponsibilityColumn = $this->column(
            'reservation_stall',
            'responsible_staff_id'
        );
        $verificationStatusColumn = $this->column(
            'reservation_stall',
            'staff_verification_status'
        );
        $this->assertSame(0, (int) $requestResponsibilityColumn->notnull);
        $this->assertSame(0, (int) $reservationResponsibilityColumn->notnull);
        $this->assertSame('integer', strtolower($requestResponsibilityColumn->type));
        $this->assertSame('integer', strtolower($reservationResponsibilityColumn->type));
        $this->assertSame('varchar', strtolower($verificationStatusColumn->type));
        $this->assertSame(1, (int) $verificationStatusColumn->notnull);
        $this->assertSame(
            "'Pending'",
            $verificationStatusColumn->dflt_value
        );
        foreach ([
            'staff_verified_by_id',
            'staff_verified_by_name',
            'staff_verified_at',
            'staff_verification_remarks',
        ] as $column) {
            $this->assertSame(0, (int) $this->column('reservation_stall', $column)->notnull);
        }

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
        $this->assertForeignKeyExists('reservation_request_stall', 'responsible_staff_id');
        $this->assertForeignKeyExists('reservation_stall', 'responsible_staff_id');
        $this->assertForeignKeyExists('reservation_stall', 'staff_verified_by_id');

        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 203,
            'stall_id' => 503,
            'responsible_staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 205,
            'stall_id' => 506,
            'responsible_staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 205,
            'stall_id' => 507,
            'responsible_staff_id' => 2,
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

        DB::table('reservation_stall')
            ->where('reservation_id', 101)
            ->where('stall_id', 501)
            ->update(['responsible_staff_id' => 2]);
        $reservation = Reservation::query()->findOrFail(101);
        $responsibility = $reservation->stallResponsibilities()->firstOrFail();
        $this->assertSame(2, (int) $responsibility->responsible_staff_id);
        $this->assertSame(2, (int) $responsibility->responsibleStaff->staff_id);

        $request = ReservationRequest::query()->findOrFail(203);
        $requestResponsibility = $request->stallResponsibilities()->firstOrFail();
        $this->assertSame(1, (int) $requestResponsibility->responsibleStaff->staff_id);
    }

    public function test_approved_request_assignments_without_provenance_remain_unassigned(): void
    {
        $this->addPartialResponsibilityColumns();

        DB::table('stall')->insert([
            ['stall_id' => 506, 'staff_id' => 2],
            ['stall_id' => 507, 'staff_id' => 2],
        ]);
        DB::table('reservation')->insert([
            [
                'reservation_id' => 105,
                'staff_id' => 1,
                'contract_finalization_status' => null,
            ],
            [
                'reservation_id' => 106,
                'staff_id' => 1,
                'contract_finalization_status' => null,
            ],
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => 105,
                'stall_id' => 506,
                'responsible_staff_id' => 2,
            ],
            [
                'reservation_id' => 106,
                'stall_id' => 507,
                'responsible_staff_id' => 1,
            ],
        ]);
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 105,
            ],
            [
                'request_id' => 206,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 106,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            [
                'request_id' => 205,
                'stall_id' => 506,
                'responsible_staff_id' => 2,
            ],
            [
                'request_id' => 206,
                'stall_id' => 507,
                'responsible_staff_id' => 1,
            ],
        ]);

        $this->runMigration();

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 105,
            'stall_id' => 506,
            'responsible_staff_id' => null,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 106,
            'stall_id' => 507,
            'responsible_staff_id' => null,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 206,
            'stall_id' => 507,
            'responsible_staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 205,
            'stall_id' => 506,
            'responsible_staff_id' => 2,
        ]);

        foreach ([101, 102, 104] as $reservationId) {
            $this->assertDatabaseHas('reservation_stall', [
                'reservation_id' => $reservationId,
                'responsible_staff_id' => null,
            ]);
        }
    }

    public function test_later_reservation_repair_is_not_replaced_by_stale_approved_request_assignment(): void
    {
        $this->addPartialResponsibilityColumns();

        DB::table('market_staff')->insert([
            'staff_id' => 3,
            'first_name' => 'Three',
        ]);
        DB::table('stall')->insert([
            'stall_id' => 506,
            'staff_id' => 3,
        ]);
        DB::table('reservation')->insert([
            'reservation_id' => 105,
            'staff_id' => 1,
            'contract_finalization_status' => null,
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => 105,
                'stall_id' => 506,
                'responsible_staff_id' => 3,
            ],
        ]);
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 105,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            [
                'request_id' => 205,
                'stall_id' => 506,
                'responsible_staff_id' => 2,
            ],
        ]);

        $this->runMigration();

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 105,
            'stall_id' => 506,
            'responsible_staff_id' => 3,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 205,
            'stall_id' => 506,
            'responsible_staff_id' => 2,
        ]);
    }

    public function test_approved_multi_stall_reservation_keeps_each_current_responsibility(): void
    {
        $this->addPartialResponsibilityColumns();

        DB::table('market_staff')->insert([
            ['staff_id' => 3, 'first_name' => 'Three'],
            ['staff_id' => 4, 'first_name' => 'Four'],
        ]);
        DB::table('stall')->insert([
            ['stall_id' => 506, 'staff_id' => 3],
            ['stall_id' => 507, 'staff_id' => 4],
        ]);
        DB::table('reservation')->insert([
            'reservation_id' => 105,
            'staff_id' => 1,
            'contract_finalization_status' => null,
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => 105,
                'stall_id' => 506,
                'responsible_staff_id' => 3,
            ],
            [
                'reservation_id' => 105,
                'stall_id' => 507,
                'responsible_staff_id' => 4,
            ],
        ]);
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 105,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            [
                'request_id' => 205,
                'stall_id' => 506,
                'responsible_staff_id' => 1,
            ],
            [
                'request_id' => 205,
                'stall_id' => 507,
                'responsible_staff_id' => 2,
            ],
        ]);

        $this->runMigration();

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 105,
            'stall_id' => 506,
            'responsible_staff_id' => 3,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 105,
            'stall_id' => 507,
            'responsible_staff_id' => 4,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 205,
            'stall_id' => 506,
            'responsible_staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 205,
            'stall_id' => 507,
            'responsible_staff_id' => 2,
        ]);
    }

    public function test_approved_request_without_child_stalls_is_rejected_before_schema_changes(): void
    {
        DB::table('reservation')->insert([
            'reservation_id' => 105,
            'staff_id' => 1,
            'contract_finalization_status' => null,
        ]);
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 105,
            ],
        ]);

        try {
            $this->runMigration();
            $this->fail('The migration accepted an approved request without any request-stall pairs.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('no request-stall pair', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('reservation_request_stall', 'responsible_staff_id'));
        $this->assertFalse(Schema::hasColumn('reservation_stall', 'responsible_staff_id'));
    }

    public function test_approved_legacy_request_without_child_stalls_is_rejected_before_schema_changes(): void
    {
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'legacy',
                'staff_id' => null,
                'request_status' => 'Approved',
                'reservation_id' => null,
            ],
        ]);

        try {
            $this->runMigration();
            $this->fail('The migration accepted an approved legacy request without request-stall pairs.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('no request-stall pair', $exception->getMessage());
        }

        $this->assertResponsibilitySchemaWasNotAdded();
    }

    public function test_approved_unknown_source_request_without_child_stalls_is_rejected_before_schema_changes(): void
    {
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'future_source',
                'staff_id' => null,
                'request_status' => 'Approved',
                'reservation_id' => null,
            ],
        ]);

        try {
            $this->runMigration();
            $this->fail('The migration accepted an approved request with an unknown source and no request-stall pairs.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('no request-stall pair', $exception->getMessage());
        }

        $this->assertResponsibilitySchemaWasNotAdded();
    }

    public function test_approved_request_without_reservation_link_or_child_stalls_is_rejected_before_schema_changes(): void
    {
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => null,
            ],
        ]);

        try {
            $this->runMigration();
            $this->fail('The migration accepted an approved request without a reservation link or request-stall pairs.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('no request-stall pair', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('reservation_request_stall', 'responsible_staff_id'));
        foreach ([
            'responsible_staff_id',
            'staff_verification_status',
            'staff_verified_by_id',
            'staff_verified_by_name',
            'staff_verified_at',
            'staff_verification_remarks',
        ] as $column) {
            $this->assertFalse(Schema::hasColumn('reservation_stall', $column));
        }
        $this->assertIndexAbsent(
            'reservation_request_stall',
            'reservation_request_stall_responsible_staff_index'
        );
        $this->assertIndexAbsent(
            'reservation_stall',
            'reservation_stall_responsible_staff_index'
        );
        $this->assertIndexAbsent(
            'reservation_stall',
            'reservation_stall_staff_verified_by_index'
        );
        $this->assertForeignKeyAbsent('reservation_request_stall', 'responsible_staff_id');
        $this->assertForeignKeyAbsent('reservation_stall', 'responsible_staff_id');
        $this->assertForeignKeyAbsent('reservation_stall', 'staff_verified_by_id');
    }

    public function test_approved_legacy_request_stall_without_reservation_link_is_rejected_before_schema_changes(): void
    {
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'legacy',
                'staff_id' => null,
                'request_status' => 'Approved',
                'reservation_id' => null,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            ['request_id' => 205, 'stall_id' => 501],
        ]);

        try {
            $this->runMigration();
            $this->fail('The migration accepted an approved legacy request-stall pair without a reservation link.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('approved request-stall pair', $exception->getMessage());
        }

        $this->assertResponsibilitySchemaWasNotAdded();
    }

    public function test_approved_request_stall_without_reservation_link_is_rejected_before_schema_changes(): void
    {
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => null,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            ['request_id' => 205, 'stall_id' => 501],
        ]);

        try {
            $this->runMigration();
            $this->fail('The migration accepted an approved request-stall pair without a reservation link.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('approved request-stall pair', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('reservation_request_stall', 'responsible_staff_id'));
        $this->assertFalse(Schema::hasColumn('reservation_stall', 'responsible_staff_id'));
    }

    public function test_finalized_reservation_responsibility_is_not_overwritten(): void
    {
        $this->addPartialResponsibilityColumns();

        DB::table('stall')->insert(['stall_id' => 506, 'staff_id' => 2]);
        DB::table('reservation')->insert([
            [
                'reservation_id' => 105,
                'staff_id' => 1,
                'contract_finalization_status' => 'Finalized',
            ],
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => 105,
                'stall_id' => 506,
                'responsible_staff_id' => 1,
            ],
        ]);
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 105,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            [
                'request_id' => 205,
                'stall_id' => 506,
                'responsible_staff_id' => 2,
            ],
        ]);

        $this->runMigration();

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 105,
            'stall_id' => 506,
            'responsible_staff_id' => 1,
        ]);
    }

    public function test_partial_legacy_coordinator_backfill_is_cleared_when_ambiguous(): void
    {
        $this->addPartialResponsibilityColumns();

        DB::table('reservation_request_stall')
            ->where('request_id', 201)
            ->where('stall_id', 501)
            ->update(['responsible_staff_id' => 1]);
        DB::table('reservation_stall')
            ->where('reservation_id', 101)
            ->where('stall_id', 501)
            ->update(['responsible_staff_id' => 1]);

        $this->runMigration();

        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 201,
            'stall_id' => 501,
            'responsible_staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 101,
            'stall_id' => 501,
            'responsible_staff_id' => null,
        ]);
    }

    public function test_cleanup_resets_verification_and_preserves_unrelated_records(): void
    {
        $this->addPartialResponsibilityColumns();
        Schema::table('reservation_stall', function (Blueprint $table): void {
            $table->string('staff_verification_status', 30)->default('Pending');
            $table->integer('staff_verified_by_id')->nullable();
            $table->string('staff_verified_by_name', 150)->nullable();
            $table->timestamp('staff_verified_at')->nullable();
            $table->text('staff_verification_remarks')->nullable();
        });

        DB::table('reservation_request_stall')
            ->where('request_id', 201)
            ->where('stall_id', 501)
            ->update(['responsible_staff_id' => 1]);
        DB::table('reservation_stall')
            ->where('reservation_id', 101)
            ->where('stall_id', 501)
            ->update([
                'responsible_staff_id' => 1,
                'staff_verification_status' => 'Verified',
                'staff_verified_by_id' => 1,
                'staff_verified_by_name' => 'One',
                'staff_verified_at' => '2026-12-01 10:00:00',
                'staff_verification_remarks' => 'Verified before responsibility cleanup.',
            ]);
        DB::table('stall')->insert(['stall_id' => 506, 'staff_id' => 2]);
        DB::table('reservation')->insert([
            'reservation_id' => 105,
            'staff_id' => 2,
            'contract_finalization_status' => null,
        ]);
        DB::table('reservation_stall')->insert([
            [
                'reservation_id' => 105,
                'stall_id' => 506,
                'responsible_staff_id' => 2,
                'staff_verification_status' => 'Verified',
                'staff_verified_by_id' => 2,
                'staff_verified_by_name' => 'Two',
                'staff_verified_at' => '2026-12-02 10:00:00',
                'staff_verification_remarks' => 'Unrelated verified assignment.',
            ],
        ]);

        $this->runMigration();

        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 101,
            'stall_id' => 501,
            'responsible_staff_id' => null,
            'staff_verification_status' => 'Pending',
            'staff_verified_by_id' => null,
            'staff_verified_by_name' => null,
            'staff_verified_at' => null,
            'staff_verification_remarks' => null,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 105,
            'stall_id' => 506,
            'responsible_staff_id' => 2,
            'staff_verification_status' => 'Verified',
            'staff_verified_by_id' => 2,
            'staff_verified_by_name' => 'Two',
            'staff_verified_at' => '2026-12-02 10:00:00',
            'staff_verification_remarks' => 'Unrelated verified assignment.',
        ]);
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => 105,
            'staff_id' => 2,
        ]);
        $this->assertDatabaseHas('stall', [
            'stall_id' => 506,
            'staff_id' => 2,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 201,
            'stall_id' => 501,
            'responsible_staff_id' => 1,
        ]);
    }

    public function test_ineligible_or_ambiguous_pending_requests_remain_unassigned(): void
    {
        DB::table('market_staff')->insert([
            [
                'staff_id' => 3,
                'first_name' => 'Inactive',
                'status' => 'Inactive',
                'activation_required' => false,
            ],
            [
                'staff_id' => 4,
                'first_name' => 'Unactivated',
                'status' => 'Active',
                'activation_required' => true,
            ],
        ]);
        DB::table('stall')->insert([
            ['stall_id' => 506, 'staff_id' => 3],
            ['stall_id' => 507, 'staff_id' => 4],
            ['stall_id' => 508, 'staff_id' => 2],
        ]);
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Pending',
                'reservation_id' => null,
            ],
            [
                'request_id' => 206,
                'request_source' => 'legacy',
                'staff_id' => 1,
                'request_status' => 'Pending',
                'reservation_id' => null,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            ['request_id' => 205, 'stall_id' => 506],
            ['request_id' => 205, 'stall_id' => 507],
            ['request_id' => 206, 'stall_id' => 508],
        ]);

        $this->runMigration();

        foreach ([[205, 506], [205, 507], [206, 508]] as [$requestId, $stallId]) {
            $this->assertDatabaseHas('reservation_request_stall', [
                'request_id' => $requestId,
                'stall_id' => $stallId,
                'responsible_staff_id' => null,
            ]);
        }
    }

    public function test_pending_routing_supports_migration_order_before_activation_column_exists(): void
    {
        Schema::table('market_staff', function (Blueprint $table): void {
            $table->dropColumn('activation_required');
        });

        $this->runMigration();

        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 203,
            'stall_id' => 503,
            'responsible_staff_id' => 1,
        ]);
    }

    public function test_parent_chunking_keeps_all_stalls_at_the_batch_boundary(): void
    {
        $requests = [];
        $stalls = [];
        $requestStalls = [];

        for ($offset = 0; $offset < 100; $offset++) {
            $requestId = 3000 + $offset;
            $stallId = 6000 + $offset;
            $requests[] = [
                'request_id' => $requestId,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Pending',
                'reservation_id' => null,
            ];
            $stalls[] = [
                'stall_id' => $stallId,
                'staff_id' => $offset % 2 === 0 ? 1 : 2,
            ];
            $requestStalls[] = [
                'request_id' => $requestId,
                'stall_id' => $stallId,
            ];
        }

        $stalls[] = ['stall_id' => 6100, 'staff_id' => 2];
        $requestStalls[] = ['request_id' => 3099, 'stall_id' => 6100];

        DB::table('reservation_requests')->insert($requests);
        DB::table('stall')->insert($stalls);
        DB::table('reservation_request_stall')->insert($requestStalls);

        $this->runMigration();

        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 3099,
            'stall_id' => 6099,
            'responsible_staff_id' => 2,
        ]);
        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 3099,
            'stall_id' => 6100,
            'responsible_staff_id' => 2,
        ]);
    }

    public function test_invalid_approved_relationship_stops_before_backfill_schema_changes(): void
    {
        DB::table('reservation_requests')->insert([
            [
                'request_id' => 205,
                'request_source' => 'vendor',
                'staff_id' => 1,
                'request_status' => 'Approved',
                'reservation_id' => 105,
            ],
        ]);
        DB::table('reservation_request_stall')->insert([
            ['request_id' => 205, 'stall_id' => 501],
        ]);

        try {
            $this->runMigration();
            $this->fail('The migration accepted an approved request without a reservation-stall pair.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('approved request-stall pair', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('reservation_request_stall', 'responsible_staff_id'));
        $this->assertFalse(Schema::hasColumn('reservation_stall', 'responsible_staff_id'));
    }

    public function test_partial_schema_can_be_completed_and_migration_retried(): void
    {
        $this->addPartialResponsibilityColumns();
        DB::table('reservation_request_stall')
            ->where('request_id', 203)
            ->update(['responsible_staff_id' => 1]);
        DB::table('reservation_stall')
            ->where('reservation_id', 101)
            ->update(['responsible_staff_id' => 2]);

        $this->runMigration();
        $this->runMigration();

        $this->assertDatabaseHas('reservation_request_stall', [
            'request_id' => 203,
            'stall_id' => 503,
            'responsible_staff_id' => 1,
        ]);
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 101,
            'stall_id' => 501,
            'responsible_staff_id' => 2,
        ]);
        $this->assertIndexExists(
            'reservation_stall',
            'reservation_stall_staff_verified_by_index'
        );
        $this->assertForeignKeyExists('reservation_stall', 'staff_verified_by_id');
    }

    public function test_staff_foreign_keys_reject_unknown_staff_ids(): void
    {
        $this->runMigration();

        $this->assertForeignKeyRejects(
            fn () => DB::table('reservation_stall')->insert([
                'reservation_id' => 110,
                'stall_id' => 510,
                'responsible_staff_id' => 999,
            ]),
            'The reservation-stall staff foreign key was not enforced.'
        );
        $this->assertForeignKeyRejects(
            fn () => DB::table('reservation_request_stall')->insert([
                'request_id' => 210,
                'stall_id' => 511,
                'responsible_staff_id' => 999,
            ]),
            'The request-stall staff foreign key was not enforced.'
        );
        $this->assertForeignKeyRejects(
            fn () => DB::table('reservation_stall')->insert([
                'reservation_id' => 111,
                'stall_id' => 512,
                'staff_verified_by_id' => 999,
            ]),
            'The verifier foreign key was not enforced.'
        );
    }

    public function test_down_removes_added_schema_objects_on_sqlite(): void
    {
        $this->runMigration();
        $migration = $this->migration();

        $migration->down();

        $this->assertFalse(Schema::hasColumn('reservation_request_stall', 'responsible_staff_id'));
        foreach ([
            'responsible_staff_id',
            'staff_verification_status',
            'staff_verified_by_id',
            'staff_verified_by_name',
            'staff_verified_at',
            'staff_verification_remarks',
        ] as $column) {
            $this->assertFalse(Schema::hasColumn('reservation_stall', $column));
        }

        foreach ([
            ['reservation_request_stall', 'reservation_request_stall_responsible_staff_index'],
            ['reservation_stall', 'reservation_stall_responsible_staff_index'],
            ['reservation_stall', 'reservation_stall_staff_verified_by_index'],
        ] as [$table, $indexName]) {
            $this->assertIndexAbsent($table, $indexName);
        }

        $this->assertForeignKeyAbsent('reservation_request_stall', 'responsible_staff_id');
        $this->assertForeignKeyAbsent('reservation_stall', 'responsible_staff_id');
        $this->assertForeignKeyAbsent('reservation_stall', 'staff_verified_by_id');
    }

    private function createLegacySchema(): void
    {
        Schema::create('market_staff', function (Blueprint $table): void {
            $table->integer('staff_id')->autoIncrement();
            $table->string('first_name');
            $table->string('status', 30)->default('Active');
            $table->boolean('activation_required')->default(false);
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->integer('stall_id')->primary();
            $table->integer('staff_id')->nullable();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->integer('reservation_id')->primary();
            $table->integer('staff_id');
            $table->string('contract_finalization_status', 60)->nullable();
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
            $table->integer('reservation_id')->nullable()->unique();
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

    private function addPartialResponsibilityColumns(): void
    {
        Schema::table('reservation_request_stall', function (Blueprint $table): void {
            $table->integer('responsible_staff_id')->nullable();
        });
        Schema::table('reservation_stall', function (Blueprint $table): void {
            $table->integer('responsible_staff_id')->nullable();
        });
    }

    private function runMigration(): void
    {
        $this->migration()->up();
    }

    private function assertResponsibilitySchemaWasNotAdded(): void
    {
        foreach ([
            ['reservation_request_stall', 'responsible_staff_id'],
            ['reservation_stall', 'responsible_staff_id'],
            ['reservation_stall', 'staff_verification_status'],
            ['reservation_stall', 'staff_verified_by_id'],
            ['reservation_stall', 'staff_verified_by_name'],
            ['reservation_stall', 'staff_verified_at'],
            ['reservation_stall', 'staff_verification_remarks'],
        ] as [$table, $column]) {
            $this->assertFalse(Schema::hasColumn($table, $column));
        }

        foreach ([
            ['reservation_request_stall', 'reservation_request_stall_responsible_staff_index'],
            ['reservation_stall', 'reservation_stall_responsible_staff_index'],
            ['reservation_stall', 'reservation_stall_staff_verified_by_index'],
        ] as [$table, $indexName]) {
            $this->assertIndexAbsent($table, $indexName);
        }

        $this->assertForeignKeyAbsent('reservation_request_stall', 'responsible_staff_id');
        $this->assertForeignKeyAbsent('reservation_stall', 'responsible_staff_id');
        $this->assertForeignKeyAbsent('reservation_stall', 'staff_verified_by_id');
    }

    private function migration()
    {
        return require database_path(
            'migrations/2026_12_12_000000_add_staff_responsibility_to_reservation_stall_tables.php'
        );
    }

    private function column(string $table, string $column): object
    {
        return collect(DB::select("PRAGMA table_info('{$table}')"))
            ->firstWhere('name', $column);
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

    private function assertForeignKeyRejects(callable $insert, string $message): void
    {
        try {
            $insert();
            $this->fail($message);
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function assertIndexAbsent(string $table, string $indexName): void
    {
        $indexes = DB::select("PRAGMA index_list('{$table}')");

        $this->assertFalse(
            collect($indexes)->contains(
                fn ($index): bool => $index->name === $indexName
            ),
            "Index {$indexName} on {$table} should be removed."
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
                    && strtoupper($foreignKey->on_delete) === 'RESTRICT'
                    && strtoupper($foreignKey->on_update) === 'CASCADE'
            ),
            "Expected {$column} on {$table} to reference market_staff.staff_id."
        );
    }

    private function assertForeignKeyAbsent(string $table, string $column): void
    {
        $foreignKeys = DB::select("PRAGMA foreign_key_list('{$table}')");

        $this->assertFalse(
            collect($foreignKeys)->contains(
                fn ($foreignKey): bool => $foreignKey->from === $column
            ),
            "Foreign key for {$column} on {$table} should be removed."
        );
    }
}
