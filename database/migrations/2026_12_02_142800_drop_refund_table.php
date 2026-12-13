<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('refund');
    }

    public function down(): void
    {
        Schema::create('refund', function (Blueprint $table) {
            $table->integer('refund_id')->autoIncrement();
            $table->primary('refund_id');

            $table->integer('payment_id');
            $table->integer('reservation_id');
            $table->decimal('requested_amount', 10, 2);
            $table->text('request_reason');

            $table->integer('reviewed_by')->nullable();
            $table->string('refund_status', 30)->default('Pending');
            $table->text('decision_reason')->nullable();
            $table->date('reviewed_date')->nullable();

            $table->integer('processed_by')->nullable();
            $table->decimal('refunded_amount', 10, 2)->nullable();
            $table->date('refund_date')->nullable();
            $table->string('refund_receipt_no', 100)->nullable();

            $table->foreign('payment_id')
                ->references('payment_id')->on('payment')
                ->restrictOnDelete()->cascadeOnUpdate();

            $table->foreign('reservation_id')
                ->references('reservation_id')->on('reservation')
                ->restrictOnDelete()->cascadeOnUpdate();

            $table->foreign('reviewed_by')
                ->references('admin_id')->on('administrator')
                ->restrictOnDelete()->cascadeOnUpdate();

            $table->foreign('processed_by')
                ->references('staff_id')->on('market_staff')
                ->restrictOnDelete()->cascadeOnUpdate();
        });
    }
};
