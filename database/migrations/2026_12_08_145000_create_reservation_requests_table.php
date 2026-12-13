<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->integer('staff_id');
            $table->integer('vendor_id');
            $table->date('reservation_date');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->text('requested_remarks')->nullable();
            $table->string('request_status', 20)->default('Pending');
            $table->integer('reviewer_admin_id')->nullable();
            $table->text('review_remarks')->nullable();
            $table->timestamp('submitted_at')->useCurrent();
            $table->timestamp('reviewed_at')->nullable();
            $table->integer('reservation_id')->nullable();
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

            $table->foreign('reservation_id')
                ->references('reservation_id')
                ->on('reservation')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->index(
                ['request_status', 'submitted_at'],
                'reservation_requests_review_queue_index'
            );
            $table->index(
                ['staff_id', 'request_status', 'submitted_at'],
                'reservation_requests_staff_history_index'
            );
            $table->index(
                ['vendor_id', 'request_status'],
                'reservation_requests_vendor_status_index'
            );
            $table->unique('reservation_id', 'reservation_requests_reservation_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_requests');
    }
};
