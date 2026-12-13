<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stall', function (Blueprint $table) {
            $table->decimal('rental_price', 10, 2)
                  ->default(0)
                  ->after('stall_type');
        });
    }

    public function down(): void
    {
        Schema::table('stall', function (Blueprint $table) {
            $table->dropColumn('rental_price');
        });
    }
};