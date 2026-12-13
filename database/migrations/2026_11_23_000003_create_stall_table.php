<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('stall', function (Blueprint $t) {
            $t->integer('stall_id')->autoIncrement();

            // Avoid duplicate primary-key declaration on SQLite.
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $t->primary('stall_id');
            }

            // Must match market_staff.staff_id (signed INT).
            $t->integer('staff_id');

            $t->string('stall_number', 20)->unique();
            $t->string('stall_location', 100)->nullable();
            $t->string('stall_type', 50)->nullable();
            $t->string('stall_status', 30)->nullable()->default('Available');
            $t->text('description')->nullable();

            $t->foreign('staff_id')
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stall');
    }
};
