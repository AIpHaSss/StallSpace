<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation_requests', function (Blueprint $table): void {
            $table->string('request_source', 20)->default('staff');
            $table->integer('staff_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('reservation_requests')
            ->where('request_source', 'vendor')
            ->exists()) {
            throw new RuntimeException(
                'Vendor-origin reservation requests must be retained before this migration can be reversed.'
            );
        }

        Schema::table('reservation_requests', function (Blueprint $table): void {
            $table->integer('staff_id')->nullable(false)->change();
            $table->dropColumn('request_source');
        });
    }
};
