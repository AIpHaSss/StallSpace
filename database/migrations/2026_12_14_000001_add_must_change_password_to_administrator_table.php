<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('administrator', 'must_change_password')) {
            Schema::table('administrator', function (Blueprint $table): void {
                $table->boolean('must_change_password')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (
            ! Schema::hasTable('administrator')
            || ! Schema::hasColumn('administrator', 'must_change_password')
        ) {
            return;
        }

        if (DB::table('administrator')->where('must_change_password', true)->exists()) {
            throw new RuntimeException(
                'Cannot roll back must_change_password until all affected administrators have changed their temporary passwords or have been safely handled.'
            );
        }

        Schema::table('administrator', function (Blueprint $table): void {
            $table->dropColumn('must_change_password');
        });
    }
};
