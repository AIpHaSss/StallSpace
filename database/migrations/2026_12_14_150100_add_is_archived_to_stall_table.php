<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stall', 'is_archived')) {
            Schema::table('stall', function (Blueprint $table): void {
                $table->boolean('is_archived')->default(false);
            });
        }
    }

    public function down(): void
    {
        // Keep archive state; this column may have existed before this migration.
    }
};
