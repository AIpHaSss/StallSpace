<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BATCH_SIZE = 100;

    private const REQUEST_SOURCES = ['staff', 'vendor'];

    public function up(): void
    {
        $this->assertBackfillPrerequisites();
        $this->assertRequestStallPairsAreValid();
        $this->assertApprovedRequestStallPairsAreValid();

        $this->ensureRequestStallSchema();
        $this->ensureReservationStallSchema();

        $this->backfillPendingRequestResponsibilities();
        $this->backfillApprovedReservationResponsibilities();
    }

    public function down(): void
    {
        $this->dropResponsibilitySchema(
            'reservation_request_stall',
            ['reservation_request_stall_responsible_staff_index' => ['responsible_staff_id']],
            ['reservation_request_stall_responsible_staff_foreign' => ['responsible_staff_id', 'restrict']],
            ['responsible_staff_id']
        );

        $this->dropResponsibilitySchema(
            'reservation_stall',
            [
                'reservation_stall_responsible_staff_index' => ['responsible_staff_id'],
                'reservation_stall_staff_verified_by_index' => ['staff_verified_by_id'],
            ],
            [
                'reservation_stall_responsible_staff_foreign' => ['responsible_staff_id', 'restrict'],
                'reservation_stall_staff_verified_by_foreign' => ['staff_verified_by_id', 'restrict'],
            ],
            [
                'staff_verification_status',
                'staff_verified_by_id',
                'staff_verified_by_name',
                'staff_verified_at',
                'staff_verification_remarks',
                'responsible_staff_id',
            ]
        );
    }

    private function assertBackfillPrerequisites(): void
    {
        foreach ([
            'reservation_requests' => [
                'request_id',
                'request_source',
                'request_status',
                'reservation_id',
            ],
            'reservation_request_stall' => ['request_id', 'stall_id'],
            'reservation' => [
                'reservation_id',
                'contract_finalization_status',
            ],
            'reservation_stall' => ['reservation_id', 'stall_id'],
            'stall' => ['stall_id', 'staff_id'],
            'market_staff' => [
                'staff_id',
                'status',
            ],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Required table [{$table}] does not exist.");
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("Required column [{$table}.{$column}] does not exist.");
                }
            }
        }
    }

    private function assertRequestStallPairsAreValid(): void
    {
        $hasInvalidPair = DB::table('reservation_request_stall as request_stalls')
            ->leftJoin(
                'reservation_requests as requests',
                'requests.request_id',
                '=',
                'request_stalls.request_id'
            )
            ->leftJoin('stall as stalls', 'stalls.stall_id', '=', 'request_stalls.stall_id')
            ->where(function ($query): void {
                $query->whereNull('requests.request_id')
                    ->orWhereNull('stalls.stall_id');
            })
            ->exists();

        if ($hasInvalidPair) {
            throw new RuntimeException(
                'Cannot backfill staff responsibility: a request-stall pair has no matching request or stall.'
            );
        }
    }

    private function assertApprovedRequestStallPairsAreValid(): void
    {
        $hasApprovedRequestWithoutStalls = DB::table('reservation_requests as requests')
            ->where('requests.request_status', 'Approved')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('reservation_request_stall as request_stalls')
                    ->whereColumn('request_stalls.request_id', 'requests.request_id');
            })
            ->exists();

        if ($hasApprovedRequestWithoutStalls) {
            throw new RuntimeException(
                'Cannot backfill staff responsibility: an approved request has no request-stall pair.'
            );
        }

        $hasInvalidPair = DB::table('reservation_requests as requests')
            ->join(
                'reservation_request_stall as request_stalls',
                'request_stalls.request_id',
                '=',
                'requests.request_id'
            )
            ->leftJoin(
                'reservation as reservations',
                'reservations.reservation_id',
                '=',
                'requests.reservation_id'
            )
            ->leftJoin('reservation_stall as reservation_stalls', function ($join): void {
                $join->on(
                    'reservation_stalls.reservation_id',
                    '=',
                    'requests.reservation_id'
                )->on(
                    'reservation_stalls.stall_id',
                    '=',
                    'request_stalls.stall_id'
                );
            })
            ->where('requests.request_status', 'Approved')
            ->where(function ($query): void {
                $query->whereNull('reservations.reservation_id')
                    ->orWhereNull('reservation_stalls.reservation_id');
            })
            ->exists();

        if ($hasInvalidPair) {
            throw new RuntimeException(
                'Cannot backfill staff responsibility: an approved request-stall pair has no matching reservation-stall pair.'
            );
        }
    }

    private function ensureRequestStallSchema(): void
    {
        $columnExists = $this->hasExpectedColumn(
            'reservation_request_stall',
            'responsible_staff_id',
            'signed_integer',
            true
        );
        $indexExists = $this->hasExpectedIndex(
            'reservation_request_stall',
            'reservation_request_stall_responsible_staff_index',
            ['responsible_staff_id']
        );
        $foreignKeyExists = $this->hasExpectedForeignKey(
            'reservation_request_stall',
            'reservation_request_stall_responsible_staff_foreign',
            'responsible_staff_id'
        );

        if (! $columnExists || ! $indexExists || ! $foreignKeyExists) {
            Schema::table('reservation_request_stall', function (Blueprint $table) use (
                $columnExists,
                $indexExists,
                $foreignKeyExists
            ): void {
                if (! $columnExists) {
                    $table->integer('responsible_staff_id')
                        ->nullable()
                        ->after('stall_id');
                }

                if (! $indexExists) {
                    $table->index(
                        'responsible_staff_id',
                        'reservation_request_stall_responsible_staff_index'
                    );
                }

                if (! $foreignKeyExists) {
                    $table->foreign(
                        'responsible_staff_id',
                        'reservation_request_stall_responsible_staff_foreign'
                    )->references('staff_id')->on('market_staff')
                        ->cascadeOnUpdate()
                        ->restrictOnDelete();
                }
            });
        }

        $this->assertExpectedColumn(
            'reservation_request_stall',
            'responsible_staff_id',
            'signed_integer',
            true
        );
        $this->assertExpectedIndex(
            'reservation_request_stall',
            'reservation_request_stall_responsible_staff_index',
            ['responsible_staff_id']
        );
        $this->assertExpectedForeignKey(
            'reservation_request_stall',
            'reservation_request_stall_responsible_staff_foreign',
            'responsible_staff_id'
        );
    }

    private function ensureReservationStallSchema(): void
    {
        $definitions = [
            'responsible_staff_id' => ['signed_integer', true, null],
            'staff_verification_status' => ['varchar_30', false, 'Pending'],
            'staff_verified_by_id' => ['signed_integer', true, null],
            'staff_verified_by_name' => ['varchar_150', true, null],
            'staff_verified_at' => ['timestamp', true, null],
            'staff_verification_remarks' => ['text', true, null],
        ];

        $columnsExist = true;
        foreach ($definitions as $column => [$type, $nullable, $default]) {
            if (! $this->hasExpectedColumn(
                'reservation_stall',
                $column,
                $type,
                $nullable,
                $default
            )) {
                $columnsExist = false;
            }
        }

        $indexExists = $this->hasExpectedIndex(
            'reservation_stall',
            'reservation_stall_responsible_staff_index',
            ['responsible_staff_id']
        );
        $verifiedByIndexExists = $this->hasExpectedIndex(
            'reservation_stall',
            'reservation_stall_staff_verified_by_index',
            ['staff_verified_by_id']
        );
        $responsibleForeignKeyExists = $this->hasExpectedForeignKey(
            'reservation_stall',
            'reservation_stall_responsible_staff_foreign',
            'responsible_staff_id'
        );
        $verifiedByForeignKeyExists = $this->hasExpectedForeignKey(
            'reservation_stall',
            'reservation_stall_staff_verified_by_foreign',
            'staff_verified_by_id'
        );

        if (
            ! $columnsExist
            || ! $indexExists
            || ! $verifiedByIndexExists
            || ! $responsibleForeignKeyExists
            || ! $verifiedByForeignKeyExists
        ) {
            Schema::table('reservation_stall', function (Blueprint $table) use (
                $definitions,
                $indexExists,
                $verifiedByIndexExists,
                $responsibleForeignKeyExists,
                $verifiedByForeignKeyExists
            ): void {
                if (! Schema::hasColumn('reservation_stall', 'responsible_staff_id')) {
                    $table->integer('responsible_staff_id')
                        ->nullable()
                        ->after('stall_id');
                }

                if (! Schema::hasColumn('reservation_stall', 'staff_verification_status')) {
                    $table->string('staff_verification_status', 30)
                        ->default('Pending')
                        ->after('responsible_staff_id');
                }

                if (! Schema::hasColumn('reservation_stall', 'staff_verified_by_id')) {
                    $table->integer('staff_verified_by_id')
                        ->nullable()
                        ->after('staff_verification_status');
                }

                if (! Schema::hasColumn('reservation_stall', 'staff_verified_by_name')) {
                    $table->string('staff_verified_by_name', 150)
                        ->nullable()
                        ->after('staff_verified_by_id');
                }

                if (! Schema::hasColumn('reservation_stall', 'staff_verified_at')) {
                    $table->timestamp('staff_verified_at')
                        ->nullable()
                        ->after('staff_verified_by_name');
                }

                if (! Schema::hasColumn('reservation_stall', 'staff_verification_remarks')) {
                    $table->text('staff_verification_remarks')
                        ->nullable()
                        ->after('staff_verified_at');
                }

                if (! $indexExists) {
                    $table->index(
                        'responsible_staff_id',
                        'reservation_stall_responsible_staff_index'
                    );
                }

                if (! $verifiedByIndexExists) {
                    $table->index(
                        'staff_verified_by_id',
                        'reservation_stall_staff_verified_by_index'
                    );
                }

                if (! $responsibleForeignKeyExists) {
                    $table->foreign(
                        'responsible_staff_id',
                        'reservation_stall_responsible_staff_foreign'
                    )->references('staff_id')->on('market_staff')
                        ->cascadeOnUpdate()
                        ->restrictOnDelete();
                }

                if (! $verifiedByForeignKeyExists) {
                    $table->foreign(
                        'staff_verified_by_id',
                        'reservation_stall_staff_verified_by_foreign'
                    )->references('staff_id')->on('market_staff')
                        ->cascadeOnUpdate()
                        ->restrictOnDelete();
                }
            });
        }

        foreach ($definitions as $column => [$type, $nullable, $default]) {
            $this->assertExpectedColumn(
                'reservation_stall',
                $column,
                $type,
                $nullable,
                $default
            );
        }

        $this->assertExpectedIndex(
            'reservation_stall',
            'reservation_stall_responsible_staff_index',
            ['responsible_staff_id']
        );
        $this->assertExpectedIndex(
            'reservation_stall',
            'reservation_stall_staff_verified_by_index',
            ['staff_verified_by_id']
        );
        $this->assertExpectedForeignKey(
            'reservation_stall',
            'reservation_stall_responsible_staff_foreign',
            'responsible_staff_id'
        );
        $this->assertExpectedForeignKey(
            'reservation_stall',
            'reservation_stall_staff_verified_by_foreign',
            'staff_verified_by_id'
        );
    }

    private function hasExpectedColumn(
        string $table,
        string $name,
        string $type,
        bool $nullable,
        mixed $default = null
    ): bool {
        foreach (Schema::getColumns($table) as $column) {
            if ($column['name'] !== $name) {
                continue;
            }

            $this->validateColumnDefinition($table, $name, $column, $type, $nullable, $default);

            return true;
        }

        return false;
    }

    private function assertExpectedColumn(
        string $table,
        string $name,
        string $type,
        bool $nullable,
        mixed $default = null
    ): void {
        if (! $this->hasExpectedColumn($table, $name, $type, $nullable, $default)) {
            throw new RuntimeException("Expected column [{$table}.{$name}] was not created.");
        }
    }

    private function validateColumnDefinition(
        string $table,
        string $name,
        array $column,
        string $expectedType,
        bool $expectedNullable,
        mixed $expectedDefault
    ): void {
        $actualType = strtolower((string) $column['type']);
        $typeMatches = match ($expectedType) {
            'signed_integer' => in_array($actualType, ['int', 'integer'], true),
            'varchar_30' => preg_match('/^varchar(?:\(30\))?$/', $actualType) === 1,
            'varchar_150' => preg_match('/^varchar(?:\(150\))?$/', $actualType) === 1,
            'text' => $actualType === 'text',
            'timestamp' => in_array($actualType, ['timestamp', 'datetime'], true),
            default => false,
        };

        $actualDefault = $column['default'] ?? null;
        $normalizedActualDefault = $actualDefault === null
            ? null
            : trim((string) $actualDefault, " '\"");
        $normalizedExpectedDefault = $expectedDefault === null
            ? null
            : (string) $expectedDefault;

        if (
            ! $typeMatches
            || (bool) $column['nullable'] !== $expectedNullable
            || $normalizedActualDefault !== $normalizedExpectedDefault
        ) {
            throw new RuntimeException(
                "Existing column [{$table}.{$name}] does not match the expected migration definition."
            );
        }
    }

    private function hasExpectedIndex(string $table, string $name, array $columns): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (strtolower($index['name']) !== strtolower($name)) {
                continue;
            }

            if (
                $index['columns'] !== $columns
                || (bool) $index['unique']
                || (bool) $index['primary']
            ) {
                throw new RuntimeException(
                    "Existing index [{$name}] on [{$table}] does not match the expected definition."
                );
            }

            return true;
        }

        return false;
    }

    private function assertExpectedIndex(string $table, string $name, array $columns): void
    {
        if (! $this->hasExpectedIndex($table, $name, $columns)) {
            throw new RuntimeException("Expected index [{$name}] on [{$table}] was not created.");
        }
    }

    private function hasExpectedForeignKey(
        string $table,
        string $name,
        string $column,
        string $onDelete = 'restrict'
    ): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            $nameMatches = isset($foreignKey['name'])
                && strtolower($foreignKey['name']) === strtolower($name);
            $columnMatches = $foreignKey['columns'] === [$column];

            if (! $nameMatches && ! $columnMatches) {
                continue;
            }

            $valid = $foreignKey['columns'] === [$column]
                && $foreignKey['foreign_table'] === 'market_staff'
                && $foreignKey['foreign_columns'] === ['staff_id']
                && strtolower((string) $foreignKey['on_delete']) === strtolower($onDelete)
                && strtolower((string) $foreignKey['on_update']) === 'cascade';

            if (! $valid) {
                throw new RuntimeException(
                    "Existing foreign key for [{$table}.{$column}] does not match the expected definition."
                );
            }

            if (
                isset($foreignKey['name'])
                && strtolower($foreignKey['name']) !== strtolower($name)
            ) {
                throw new RuntimeException(
                    "Existing foreign key for [{$table}.{$column}] has unexpected name [{$foreignKey['name']}]."
                );
            }

            return true;
        }

        return false;
    }

    private function assertExpectedForeignKey(
        string $table,
        string $name,
        string $column,
        string $onDelete = 'restrict'
    ): void
    {
        if (! $this->hasExpectedForeignKey($table, $name, $column, $onDelete)) {
            throw new RuntimeException("Expected foreign key [{$name}] on [{$table}] was not created.");
        }
    }

    private function findExpectedForeignKey(
        string $table,
        string $name,
        string $column,
        string $onDelete
    ): ?array
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            $nameMatches = isset($foreignKey['name'])
                && strtolower($foreignKey['name']) === strtolower($name);
            $columnMatches = $foreignKey['columns'] === [$column];

            if (! $nameMatches && ! $columnMatches) {
                continue;
            }

            $this->hasExpectedForeignKey($table, $name, $column, $onDelete);

            return $foreignKey;
        }

        return null;
    }

    private function dropResponsibilitySchema(
        string $tableName,
        array $indexes,
        array $foreignKeys,
        array $columns
    ): void {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        $existingForeignKeys = [];
        foreach ($foreignKeys as $name => [$column, $onDelete]) {
            $foreignKey = $this->findExpectedForeignKey($tableName, $name, $column, $onDelete);
            if ($foreignKey !== null) {
                $existingForeignKeys[$column] = $foreignKey;
            }
        }

        $existingIndexes = [];
        foreach ($indexes as $name => $indexedColumns) {
            if ($this->hasExpectedIndex($tableName, $name, $indexedColumns)) {
                $existingIndexes[] = $name;
            }
        }

        $existingColumns = array_values(array_filter(
            $columns,
            fn (string $column): bool => Schema::hasColumn($tableName, $column)
        ));

        if ($existingForeignKeys === [] && $existingIndexes === [] && $existingColumns === []) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use (
            $existingForeignKeys,
            $existingIndexes,
            $existingColumns
        ): void {
            foreach ($existingForeignKeys as $column => $foreignKey) {
                if (Schema::getConnection()->getDriverName() === 'sqlite') {
                    $table->dropForeign([$column]);
                } else {
                    $table->dropForeign($foreignKey['name']);
                }
            }

            foreach ($existingIndexes as $indexName) {
                $table->dropIndex($indexName);
            }

            if ($existingColumns !== []) {
                $table->dropColumn($existingColumns);
            }
        });
    }

    private function backfillPendingRequestResponsibilities(): void
    {
        DB::table('reservation_requests')
            ->whereNull('reservation_id')
            ->where('request_status', 'Pending')
            ->whereIn('request_source', self::REQUEST_SOURCES)
            ->select('request_id')
            ->chunkById(self::BATCH_SIZE, function ($requests): void {
                $requestIds = $requests->pluck('request_id')->all();

                DB::table('reservation_request_stall')
                    ->whereIn('request_id', $requestIds)
                    ->whereNotNull('responsible_staff_id')
                    ->whereExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('reservation_requests as requests')
                            ->whereColumn(
                                'requests.request_id',
                                'reservation_request_stall.request_id'
                            )
                            ->whereNull('requests.reservation_id')
                            ->where('requests.request_status', 'Pending')
                            ->whereIn('requests.request_source', self::REQUEST_SOURCES);
                    })
                    ->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('stall as stalls')
                            ->join(
                                'market_staff as eligible_staff',
                                'eligible_staff.staff_id',
                                '=',
                                'stalls.staff_id'
                            )
                            ->whereColumn(
                                'stalls.stall_id',
                                'reservation_request_stall.stall_id'
                            )
                            ->whereColumn(
                                'stalls.staff_id',
                                'reservation_request_stall.responsible_staff_id'
                            )
                            ->where('eligible_staff.status', 'Active');

                        if (Schema::hasColumn('market_staff', 'activation_required')) {
                            $query->where('eligible_staff.activation_required', false);
                        }
                    })
                    ->update(['responsible_staff_id' => null]);

                DB::table('reservation_request_stall')
                    ->whereIn('request_id', $requestIds)
                    ->whereNull('responsible_staff_id')
                    ->whereExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('reservation_requests as requests')
                            ->whereColumn(
                                'requests.request_id',
                                'reservation_request_stall.request_id'
                            )
                            ->whereNull('requests.reservation_id')
                            ->where('requests.request_status', 'Pending')
                            ->whereIn('requests.request_source', self::REQUEST_SOURCES);
                    })
                    ->whereExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('stall as stalls')
                            ->join(
                                'market_staff as eligible_staff',
                                'eligible_staff.staff_id',
                                '=',
                                'stalls.staff_id'
                            )
                            ->whereColumn(
                                'stalls.stall_id',
                                'reservation_request_stall.stall_id'
                            )
                            ->where('eligible_staff.status', 'Active');

                        if (Schema::hasColumn('market_staff', 'activation_required')) {
                            $query->where('eligible_staff.activation_required', false);
                        }
                    })
                    ->update([
                        'responsible_staff_id' => DB::raw(
                            '(select stalls.staff_id from stall as stalls '
                            .'inner join market_staff as eligible_staff '
                            .'on eligible_staff.staff_id = stalls.staff_id '
                            .'where stalls.stall_id = reservation_request_stall.stall_id '
                            ."and eligible_staff.status = 'Active' "
                            .(Schema::hasColumn('market_staff', 'activation_required')
                                ? 'and eligible_staff.activation_required = 0 '
                                : '')
                            .'limit 1)'
                        ),
                    ]);
            }, 'request_id');

        $misroutedPendingRequests = DB::table('reservation_request_stall as request_stalls')
            ->join(
                'reservation_requests as requests',
                'requests.request_id',
                '=',
                'request_stalls.request_id'
            )
            ->join('stall as stalls', 'stalls.stall_id', '=', 'request_stalls.stall_id')
            ->join('market_staff as eligible_staff', 'eligible_staff.staff_id', '=', 'stalls.staff_id')
            ->whereNull('requests.reservation_id')
            ->where('requests.request_status', 'Pending')
            ->whereIn('requests.request_source', self::REQUEST_SOURCES)
            ->where('eligible_staff.status', 'Active');
        if (Schema::hasColumn('market_staff', 'activation_required')) {
            $misroutedPendingRequests->where('eligible_staff.activation_required', false);
        }
        $hasMisroutedPendingRequest = $misroutedPendingRequests
            ->where(function ($query): void {
                $query->whereNull('request_stalls.responsible_staff_id')
                    ->orWhereColumn(
                        'request_stalls.responsible_staff_id',
                        '<>',
                        'stalls.staff_id'
                    );
            })
            ->exists();

        if ($hasMisroutedPendingRequest) {
            throw new RuntimeException(
                'Pending request responsibility backfill did not assign every eligible current stall owner.'
            );
        }
    }

    private function backfillApprovedReservationResponsibilities(): void
    {
        DB::table('reservation_requests')
            ->where('request_status', 'Approved')
            ->whereIn('request_source', self::REQUEST_SOURCES)
            ->whereNotNull('reservation_id')
            ->select('request_id')
            ->chunkById(self::BATCH_SIZE, function ($requests): void {
                $this->clearUnverifiableApprovedReservationAssignments(
                    $requests->pluck('request_id')->all()
                );
            }, 'request_id');
    }

    private function clearUnverifiableApprovedReservationAssignments(array $requestIds): void
    {
        DB::table('reservation_stall')
            ->whereNotNull('responsible_staff_id')
            ->whereExists(function ($query) use ($requestIds): void {
                $query->selectRaw('1')
                    ->from('reservation_requests as requests')
                    ->join(
                        'reservation_request_stall as request_stalls',
                        'request_stalls.request_id',
                        '=',
                        'requests.request_id'
                    )
                    ->join(
                        'reservation as reservations',
                        'reservations.reservation_id',
                        '=',
                        'requests.reservation_id'
                    )
                    ->whereIn('requests.request_id', $requestIds)
                    ->whereColumn('requests.reservation_id', 'reservation_stall.reservation_id')
                    ->whereColumn('request_stalls.stall_id', 'reservation_stall.stall_id')
                    ->where('requests.request_status', 'Approved')
                    ->whereIn('requests.request_source', self::REQUEST_SOURCES)
                    ->whereColumn(
                        'request_stalls.responsible_staff_id',
                        'reservation_stall.responsible_staff_id'
                    )
                    ->where(function ($query): void {
                        $query->whereNull('reservations.contract_finalization_status')
                            ->orWhere(
                                'reservations.contract_finalization_status',
                                '<>',
                                'Finalized'
                            );
                    });
            })
            ->update([
                'responsible_staff_id' => null,
                'staff_verification_status' => 'Pending',
                'staff_verified_by_id' => null,
                'staff_verified_by_name' => null,
                'staff_verified_at' => null,
                'staff_verification_remarks' => null,
            ]);
    }
};
