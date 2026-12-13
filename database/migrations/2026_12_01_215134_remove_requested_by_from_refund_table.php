<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('refund', function (Blueprint $table) {
            $table->dropForeign(['requested_by']);
            $table->dropColumn('requested_by');
        });
    }

    public function down(): void
    {
        Schema::table('refund', function (Blueprint $table) {
            $table->integer('requested_by')->nullable();

            $table->foreign('requested_by')
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }
};
