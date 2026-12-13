<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment', function (Blueprint $table): void {
            $table->integer('admin_id')->nullable()->change();
        });

        Schema::table('payment', function (Blueprint $table): void {
            $table->integer('processed_by_staff_id')->nullable();
            $table->index(
                'processed_by_staff_id',
                'payment_processed_by_staff_id_index'
            );
            $table->foreign(
                'processed_by_staff_id',
                'payment_processed_by_staff_id_foreign'
            )->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        $hasStaffAttribution = DB::table('payment')
            ->whereNotNull('processed_by_staff_id')
            ->orWhereNull('admin_id')
            ->exists();

        if ($hasStaffAttribution) {
            throw new RuntimeException(
                'Cannot roll back payment processor attribution while Staff-attributed payments exist. Preserve and reconcile those records before retrying.'
            );
        }

        Schema::table('payment', function (Blueprint $table): void {
            $table->dropForeign('payment_processed_by_staff_id_foreign');
            $table->dropIndex('payment_processed_by_staff_id_index');
            $table->dropColumn('processed_by_staff_id');
        });

        Schema::table('payment', function (Blueprint $table): void {
            $table->integer('admin_id')->nullable(false)->change();
        });
    }
};
