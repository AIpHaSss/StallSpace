<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_approval_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->string('request_type', 20);
            $table->integer('staff_id');
            $table->integer('vendor_id')->nullable();
            $table->json('submitted_data');
            $table->string('status', 20)->default('Pending');
            $table->integer('reviewer_admin_id')->nullable();
            $table->text('review_remarks')->nullable();
            $table->timestamp('submitted_at')->useCurrent();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->foreign('staff_id')
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->foreign('vendor_id')
                ->references('vendor_id')
                ->on('vendor')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->foreign('reviewer_admin_id')
                ->references('admin_id')
                ->on('administrator')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->index(['status', 'request_type', 'submitted_at'], 'vendor_requests_review_queue_index');
            $table->index(['staff_id', 'status', 'submitted_at'], 'vendor_requests_staff_history_index');
            $table->index('vendor_id', 'vendor_requests_vendor_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_approval_requests');
    }
};
