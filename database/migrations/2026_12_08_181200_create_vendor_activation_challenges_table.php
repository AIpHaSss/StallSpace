<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_activation_challenges', function (Blueprint $table): void {
            $table->bigIncrements('challenge_id');
            $table->integer('vendor_id');
            $table->string('code_hash', 255);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->foreign('vendor_id')
                ->references('vendor_id')
                ->on('vendor_accounts')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->index(
                ['vendor_id', 'consumed_at', 'expires_at'],
                'vendor_activation_challenges_lookup_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_activation_challenges');
    }
};
