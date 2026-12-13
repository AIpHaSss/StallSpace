<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_activation_challenges', function (Blueprint $table): void {
            $table->string('purpose', 20)->default('activation');
        });

        Schema::table('vendor_activation_challenges', function (Blueprint $table): void {
            $table->index(
                ['vendor_id', 'purpose', 'consumed_at', 'expires_at'],
                'vendor_challenges_purpose_lookup_index'
            );
        });
    }

    public function down(): void
    {
        if (DB::table('vendor_activation_challenges')->where('purpose', 'login')->exists()) {
            throw new RuntimeException(
                'Cannot remove challenge purpose while login challenges exist.'
            );
        }

        Schema::table('vendor_activation_challenges', function (Blueprint $table): void {
            $table->dropIndex('vendor_challenges_purpose_lookup_index');
            $table->dropColumn('purpose');
        });
    }
};
