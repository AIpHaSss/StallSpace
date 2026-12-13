<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stall', function (Blueprint $table) {
            $table->string('map_id', 100)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('stall', function (Blueprint $table) {
            $table->dropUnique(['map_id']);
            $table->dropColumn('map_id');
        });
    }
};
