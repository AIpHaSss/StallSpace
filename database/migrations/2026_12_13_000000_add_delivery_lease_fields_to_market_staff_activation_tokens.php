<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_staff_activation_tokens', function (Blueprint $table): void {
            $table->char('delivery_lease_owner', 36)->nullable();
            $table->char('delivery_lease_token_hash', 64)->nullable();
            $table->string('delivery_lease_recipient', 100)->nullable();
            $table->timestamp('delivery_lease_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('market_staff_activation_tokens', function (Blueprint $table): void {
            $table->dropColumn([
                'delivery_lease_owner',
                'delivery_lease_token_hash',
                'delivery_lease_recipient',
                'delivery_lease_expires_at',
            ]);
        });
    }
};
