<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_notification_deliveries', function (Blueprint $table): void {
            $table->char('email_lease_owner', 36)->nullable();
            $table->timestamp('email_lease_expires_at')->nullable();
            $table->timestamp('email_smtp_started_at')->nullable();

            $table->index(
                ['email_status', 'email_lease_expires_at'],
                'rnd_email_status_lease_expiry_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('rental_notification_deliveries', function (Blueprint $table): void {
            $table->dropIndex('rnd_email_status_lease_expiry_idx');
            $table->dropColumn([
                'email_lease_owner',
                'email_lease_expires_at',
                'email_smtp_started_at',
            ]);
        });
    }
};
