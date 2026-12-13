<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->integer('vendor_id')->primary();
            $table->string('email', 100)->unique();
            $table->string('password_hash', 255);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();

            $table->foreign('vendor_id')
                ->references('vendor_id')
                ->on('vendor')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_accounts');
    }
};
