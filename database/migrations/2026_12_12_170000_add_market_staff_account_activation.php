<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_staff', function (Blueprint $table): void {
            $table->boolean('activation_required')->default(false);
            $table->timestamp('activated_at')->nullable();
        });

        Schema::create('market_staff_activation_tokens', function (Blueprint $table): void {
            $table->bigIncrements('activation_id');
            $table->integer('staff_id')->unique();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->string('delivery_status', 20)->default('queued');
            $table->unsignedSmallInteger('delivery_attempts')->default(0);
            $table->timestamp('last_attempted_at')->nullable();
            $table->string('last_delivery_error', 255)->nullable();
            $table->timestamps();

            $table->foreign('staff_id')
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->index(
                ['delivery_status', 'last_attempted_at'],
                'market_staff_activation_delivery_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_staff_activation_tokens');

        Schema::table('market_staff', function (Blueprint $table): void {
            $table->dropColumn(['activation_required', 'activated_at']);
        });
    }
};
