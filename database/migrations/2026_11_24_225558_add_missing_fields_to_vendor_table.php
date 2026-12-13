<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor', function (Blueprint $table) {
            $table->string('middle_name', 50)->nullable();
            $table->string('business_name', 150)->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendor', function (Blueprint $table) {
            $table->dropColumn([
                'middle_name',
                'business_name',
                'address',
                'notes',
                'updated_at'
            ]);
        });
    }
};