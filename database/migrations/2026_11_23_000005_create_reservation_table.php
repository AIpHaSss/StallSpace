<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('reservation', function (Blueprint $t) {
            $t->integer('reservation_id')->autoIncrement();

            // Avoid duplicate primary-key declaration on SQLite.
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $t->primary('reservation_id');
            }

            $t->integer('vendor_id');
            $t->integer('stall_id');

            // Must match market_staff.staff_id (signed INT).
            $t->integer('staff_id');

            $t->integer('admin_id');

            $t->date('reservation_date');
            $t->date('start_date');
            $t->date('end_date');

            $t->decimal('total_amount', 10, 2);
            $t->string('reservation_status', 30)->default('Pending');
            $t->text('remarks')->nullable();

            $t->foreign('vendor_id')
                ->references('vendor_id')->on('vendor')
                ->restrictOnDelete()->cascadeOnUpdate();

            $t->foreign('stall_id')
                ->references('stall_id')->on('stall')
                ->restrictOnDelete()->cascadeOnUpdate();

            $t->foreign('staff_id')
                ->references('staff_id')->on('market_staff')
                ->restrictOnDelete()->cascadeOnUpdate();

            $t->foreign('admin_id')
                ->references('admin_id')->on('administrator')
                ->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation');
    }
};
