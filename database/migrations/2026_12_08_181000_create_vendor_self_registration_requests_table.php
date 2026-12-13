<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_self_registration_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->json('submitted_data');
            $table->string('password_hash', 255)->nullable();
            $table->string('pending_email', 100)->nullable();
            $table->string('pending_contact_number', 20)->nullable();
            $table->string('status', 20)->default('Pending');
            $table->integer('vendor_id')->nullable();
            $table->integer('reviewer_admin_id')->nullable();
            $table->text('review_remarks')->nullable();
            $table->timestamp('submitted_at')->useCurrent();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique('pending_email', 'vendor_self_reg_pending_email_unique');
            $table->unique('pending_contact_number', 'vendor_self_reg_pending_contact_unique');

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

            $table->index(['status', 'submitted_at'], 'vendor_self_reg_review_queue_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_self_registration_requests');
    }
};
