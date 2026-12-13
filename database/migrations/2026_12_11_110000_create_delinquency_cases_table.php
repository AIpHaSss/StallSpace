<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delinquency_cases', function (Blueprint $table): void {
            $table->bigIncrements('case_id');
            $table->integer('vendor_id');
            $table->integer('reservation_id');
            $table->unsignedInteger('installment_id')->unique();
            $table->date('original_due_date');
            $table->date('grace_period_expires_on');
            $table->decimal('outstanding_balance_at_creation', 12, 2);
            $table->decimal('current_outstanding_balance', 12, 2);
            $table->string('case_status', 40)->default('Open');
            $table->integer('assigned_admin_id')->nullable();
            $table->text('investigation_remarks')->nullable();
            $table->timestamp('admin_notified_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['case_status', 'created_at']);
            $table->index('assigned_admin_id');

            $table->foreign('vendor_id')
                ->references('vendor_id')
                ->on('vendor')
                ->restrictOnDelete();
            $table->foreign('reservation_id')
                ->references('reservation_id')
                ->on('reservation')
                ->restrictOnDelete();
            $table->foreign('installment_id')
                ->references('installment_id')
                ->on('installment_schedule_items')
                ->restrictOnDelete();
            $table->foreign('assigned_admin_id')
                ->references('admin_id')
                ->on('administrator')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delinquency_cases');
    }
};
