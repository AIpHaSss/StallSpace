<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation', function (Blueprint $table) {
            // Remove the old stall relationship.
            // The migration has already been applied to your current database.
            if (Schema::hasColumn('reservation', 'stall_id')) {
                $table->dropForeign(['stall_id']);
                $table->dropColumn('stall_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('reservation', function (Blueprint $table) {
            if (! Schema::hasColumn('reservation', 'stall_id')) {
                $table->integer('stall_id')->nullable();

                $table->foreign('stall_id')
                    ->references('stall_id')
                    ->on('stall')
                    ->onUpdate('cascade')
                    ->onDelete('restrict');
            }
        });
    }
};
