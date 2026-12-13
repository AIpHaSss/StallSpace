<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('refund', function (Blueprint $t) {
            $t->integer('refund_id')->autoIncrement();
            $t->primary('refund_id');

            $t->integer('payment_id');
            $t->integer('reservation_id');

            // Refund request details
            $t->integer('requested_by');
            $t->decimal('requested_amount', 10, 2);
            $t->text('request_reason');

            // Administrator decision
            $t->integer('reviewed_by')->nullable();
            $t->string('refund_status', 30)->default('Pending');
            $t->text('decision_reason')->nullable();
            $t->date('reviewed_date')->nullable();

            // Actual refund processing
            $t->integer('processed_by')->nullable();
            $t->decimal('refunded_amount', 10, 2)->nullable();
            $t->date('refund_date')->nullable();
            $t->string('refund_receipt_no', 100)->nullable();

            $t->foreign('payment_id')
                ->references('payment_id')->on('payment')
                ->restrictOnDelete()->cascadeOnUpdate();

            $t->foreign('reservation_id')
                ->references('reservation_id')->on('reservation')
                ->restrictOnDelete()->cascadeOnUpdate();

            $t->foreign('requested_by')
                ->references('staff_id')->on('market_staff')
                ->restrictOnDelete()->cascadeOnUpdate();

            $t->foreign('reviewed_by')
                ->references('admin_id')->on('administrator')
                ->restrictOnDelete()->cascadeOnUpdate();

            $t->foreign('processed_by')
                ->references('staff_id')->on('market_staff')
                ->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund');
    }
};