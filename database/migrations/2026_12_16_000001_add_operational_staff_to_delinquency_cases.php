<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delinquency_cases', function (Blueprint $table): void {
            $table->integer('operational_staff_id')->nullable();
            $table->index(
                'operational_staff_id',
                'delinquency_cases_operational_staff_index'
            );
            $table->foreign(
                'operational_staff_id',
                'delinquency_cases_operational_staff_foreign'
            )->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::table('delinquency_cases', function (Blueprint $table): void {
            $table->dropForeign('delinquency_cases_operational_staff_foreign');
            $table->dropIndex('delinquency_cases_operational_staff_index');
            $table->dropColumn('operational_staff_id');
        });
    }
};
