<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_admin_email_deliveries', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('event_key', 191)->unique('raed_event_key_unique');
            $table->integer('payment_id');
            $table->string('recipient_email', 255);
            $table->json('payload');
            $table->string('email_status', 20)->default('pending');
            $table->unsignedInteger('email_attempts')->default(0);
            $table->timestamp('email_last_attempt_at')->nullable();
            $table->char('email_lease_owner', 36)->nullable();
            $table->timestamp('email_lease_expires_at')->nullable();
            $table->timestamp('email_smtp_started_at')->nullable();
            $table->timestamp('email_sent_at')->nullable();
            $table->text('email_last_error')->nullable();
            $table->timestamps();

            $table->index('payment_id', 'raed_payment_id_idx');
            $table->foreign('payment_id', 'raed_payment_id_foreign')
                ->references('payment_id')
                ->on('payment')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->index(
                ['email_status', 'email_last_attempt_at'],
                'raed_status_attempt_idx'
            );
            $table->index(
                ['email_status', 'email_lease_expires_at'],
                'raed_status_lease_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_admin_email_deliveries');
    }
};
