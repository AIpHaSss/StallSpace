<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_accounts', function (Blueprint $table): void {
            $table->string('password_hash', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('vendor_accounts')->whereNull('password_hash')->exists()) {
            throw new RuntimeException(
                'Cannot require Vendor password hashes while passwordless accounts exist.'
            );
        }

        Schema::table('vendor_accounts', function (Blueprint $table): void {
            $table->string('password_hash', 255)->nullable(false)->change();
        });
    }
};
