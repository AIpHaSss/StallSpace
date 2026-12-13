<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rental_notification_deliveries')) {
            Schema::create('rental_notification_deliveries', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->string('event_key', 191)->unique();
                $table->unsignedInteger('vendor_id')->index();
                $table->unsignedInteger('installment_id')->nullable()->index();
                $table->unsignedInteger('payment_id')->nullable()->index();
                $table->string('event_type', 60);
                $table->json('payload');
                $table->timestamp('in_system_sent_at')->nullable();
                $table->string('email_status', 20)->default('pending');
                $table->string('email_recipient', 255)->nullable();
                $table->unsignedInteger('email_attempts')->default(0);
                $table->timestamp('email_last_attempt_at')->nullable();
                $table->timestamp('email_sent_at')->nullable();
                $table->text('email_last_error')->nullable();
                $table->timestamps();

                $table->index(
                    ['email_status', 'email_last_attempt_at'],
                    'rnd_email_status_last_attempt_idx'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rental_notification_deliveries')) {
            if (Schema::hasIndex(
                'rental_notification_deliveries',
                'rnd_email_status_last_attempt_idx'
            )) {
                Schema::table('rental_notification_deliveries', function (Blueprint $table): void {
                    $table->dropIndex('rnd_email_status_last_attempt_idx');
                });
            }

            Schema::dropIfExists('rental_notification_deliveries');
        }
    }
};
