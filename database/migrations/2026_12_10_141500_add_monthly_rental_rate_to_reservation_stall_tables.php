<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation_request_stall', function (Blueprint $table): void {
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
        });

        Schema::table('reservation_stall', function (Blueprint $table): void {
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reservation_request_stall', function (Blueprint $table): void {
            $table->dropColumn('monthly_rental_rate');
        });

        Schema::table('reservation_stall', function (Blueprint $table): void {
            $table->dropColumn('monthly_rental_rate');
        });
    }
};
