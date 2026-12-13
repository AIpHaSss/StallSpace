<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor', function (Blueprint $table) {
            $table->string('status', 20)->default('Pending')->after('access_code');
        });

        // Set all existing vendors to Active.
        DB::table('vendor')->update([
            'status' => 'Active'
        ]);
    }

    public function down(): void
    {
        Schema::table('vendor', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
