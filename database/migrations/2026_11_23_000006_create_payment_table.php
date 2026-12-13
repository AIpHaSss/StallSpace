<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payment', function (Blueprint $t) {
            $t->integer('payment_id')->autoIncrement();

            // Avoid duplicate primary-key declaration on SQLite.
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $t->primary('payment_id');
            }

            $t->integer('reservation_id');

            // Must match market_staff.staff_id (signed INT).
            $t->integer('staff_id');

            $t->integer('admin_id');

            $t->string('payment_type', 50)->nullable();
            $t->decimal('amount', 10, 2);
            $t->date('payment_date');

            $t->string('payment_status', 30)->default('Recorded');
            $t->string('official_receipt_no', 100)->nullable();

            $t->foreign('reservation_id')
                ->references('reservation_id')->on('reservation')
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
        Schema::dropIfExists('payment');
    }
};
