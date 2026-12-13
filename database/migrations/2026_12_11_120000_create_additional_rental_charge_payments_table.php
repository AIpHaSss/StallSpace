<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('additional_rental_charge_payments', function (Blueprint $table): void {
            $table->bigIncrements('additional_charge_payment_id');
            $table->integer('additional_charge_id');
            $table->integer('admin_id');
            $table->decimal('amount', 10, 2);
            $table->date('payment_date');
            $table->string('reference', 100)->nullable();
            $table->text('remarks')->nullable();
            $table->uuid('submission_token')->unique();
            $table->timestamps();

            $table->foreign('additional_charge_id')
                ->references('additional_charge_id')
                ->on('additional_rental_charges')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->foreign('admin_id')
                ->references('admin_id')
                ->on('administrator')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->index(
                ['additional_charge_id', 'payment_date'],
                'additional_charge_payment_history_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('additional_rental_charge_payments');
    }
};
