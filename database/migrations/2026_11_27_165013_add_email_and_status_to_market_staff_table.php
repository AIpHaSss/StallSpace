<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_staff', function (Blueprint $table) {
            $table->string('email', 100)->nullable()->unique();
            $table->string('contact_number', 11)->nullable();
            $table->string('status', 20)->default('Active');
        });
    }

    public function down(): void
    {
        Schema::table('market_staff', function (Blueprint $table) {
            $table->dropUnique(['email']);
            $table->dropColumn([
                'email',
                'contact_number',
                'status'
            ]);
        });
    }
};
