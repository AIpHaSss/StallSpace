<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_staff', function (Blueprint $table): void {
            $table->string('username', 50)->nullable()->unique();
            $table->string('password_hash', 255)->nullable();
            $table->boolean('must_change_password')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('market_staff', function (Blueprint $table): void {
            $table->dropUnique(['username']);
            $table->dropColumn([
                'username',
                'password_hash',
                'must_change_password',
            ]);
        });
    }
};
