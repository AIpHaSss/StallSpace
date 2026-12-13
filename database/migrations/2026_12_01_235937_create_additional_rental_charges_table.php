<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('additional_rental_charges', function (Blueprint $table) {
            $table->integer('additional_charge_id')->autoIncrement();

            // Avoid duplicate primary-key declaration on SQLite.
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $table->primary('additional_charge_id');
            }

            $table->integer('reservation_id');
            $table->integer('stall_id');

            $table->date('start_date');
            $table->date('end_date');

            $table->unsignedInteger('rental_months');

            $table->decimal('rental_amount', 10, 2);
            $table->decimal('amount_paid', 10, 2)->default(0);

            $table->string('payment_status', 30)->default('Unpaid');

            $table->timestamps();

            $table->foreign('reservation_id')
                ->references('reservation_id')
                ->on('reservation')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->foreign('stall_id')
                ->references('stall_id')
                ->on('stall')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('additional_rental_charges');
    }
};
