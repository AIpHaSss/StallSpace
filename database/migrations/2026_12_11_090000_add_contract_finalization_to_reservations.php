<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('reservation', 'contract_finalization_status')) {
            Schema::table('reservation', function (Blueprint $table): void {
                $table->string('contract_finalization_status', 60)
                    ->nullable()
                    ->after('reservation_status');
            });
        }

        if (! Schema::hasColumn('reservation', 'requirements_submitted_at')) {
            $afterColumn = Schema::hasColumn('reservation', 'contract_finalization_status')
                ? 'contract_finalization_status'
                : 'reservation_status';
            Schema::table('reservation', function (Blueprint $table) use ($afterColumn): void {
                $table->timestamp('requirements_submitted_at')
                    ->nullable()
                    ->after($afterColumn);
            });
        }

        if (! Schema::hasColumn('reservation', 'contract_finalized_by_type')) {
            $afterColumn = Schema::hasColumn('reservation', 'requirements_submitted_at')
                ? 'requirements_submitted_at'
                : 'contract_finalization_status';
            Schema::table('reservation', function (Blueprint $table) use ($afterColumn): void {
                $table->string('contract_finalized_by_type', 30)
                    ->nullable()
                    ->after($afterColumn);
            });
        }

        if (! Schema::hasColumn('reservation', 'contract_finalized_by_id')) {
            $afterColumn = Schema::hasColumn('reservation', 'contract_finalized_by_type')
                ? 'contract_finalized_by_type'
                : (Schema::hasColumn('reservation', 'requirements_submitted_at')
                    ? 'requirements_submitted_at'
                    : 'contract_finalization_status');
            Schema::table('reservation', function (Blueprint $table) use ($afterColumn): void {
                $table->unsignedInteger('contract_finalized_by_id')
                    ->nullable()
                    ->after($afterColumn);
            });
        }

        if (! Schema::hasColumn('reservation', 'contract_finalized_by_name')) {
            $afterColumn = Schema::hasColumn('reservation', 'contract_finalized_by_id')
                ? 'contract_finalized_by_id'
                : (Schema::hasColumn('reservation', 'contract_finalized_by_type')
                    ? 'contract_finalized_by_type'
                    : (Schema::hasColumn('reservation', 'requirements_submitted_at')
                        ? 'requirements_submitted_at'
                        : 'contract_finalization_status'));
            Schema::table('reservation', function (Blueprint $table) use ($afterColumn): void {
                $table->string('contract_finalized_by_name', 150)
                    ->nullable()
                    ->after($afterColumn);
            });
        }

        if (! Schema::hasColumn('reservation', 'contract_finalized_at')) {
            $afterColumn = Schema::hasColumn('reservation', 'contract_finalized_by_name')
                ? 'contract_finalized_by_name'
                : (Schema::hasColumn('reservation', 'contract_finalized_by_id')
                    ? 'contract_finalized_by_id'
                    : (Schema::hasColumn('reservation', 'contract_finalized_by_type')
                        ? 'contract_finalized_by_type'
                        : (Schema::hasColumn('reservation', 'requirements_submitted_at')
                            ? 'requirements_submitted_at'
                            : 'contract_finalization_status')));
            Schema::table('reservation', function (Blueprint $table) use ($afterColumn): void {
                $table->timestamp('contract_finalized_at')
                    ->nullable()
                    ->after($afterColumn);
            });
        }

        if (! Schema::hasTable('rental_contract_requirements')) {
            Schema::create('rental_contract_requirements', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->integer('reservation_id');
                $table->integer('vendor_document_id')->nullable();
                $table->string('requirement_type', 100);
                $table->string('status', 30)->default('Pending');
                $table->text('remarks')->nullable();
                $table->string('verified_by_type', 30)->nullable();
                $table->unsignedInteger('verified_by_id')->nullable();
                $table->string('verified_by_name', 150)->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['reservation_id', 'requirement_type'],
                    'rcr_reservation_id_requirement_type_unique'
                );
                $table->foreign('reservation_id')
                    ->references('reservation_id')
                    ->on('reservation')
                    ->cascadeOnDelete();
                $table->foreign('vendor_document_id')
                    ->references('document_id')
                    ->on('vendor_document')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rental_contract_requirements')) {
            if (Schema::hasIndex(
                'rental_contract_requirements',
                'rcr_reservation_id_requirement_type_unique',
                'unique'
            )) {
                Schema::table('rental_contract_requirements', function (Blueprint $table): void {
                    $table->dropUnique('rcr_reservation_id_requirement_type_unique');
                });
            }

            Schema::dropIfExists('rental_contract_requirements');
        }

        foreach ([
            'contract_finalization_status',
            'requirements_submitted_at',
            'contract_finalized_by_type',
            'contract_finalized_by_id',
            'contract_finalized_by_name',
            'contract_finalized_at',
        ] as $column) {
            if (Schema::hasColumn('reservation', $column)) {
                Schema::table('reservation', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
