<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_document', function (Blueprint $table) {
            $table->string('file_path')->nullable()->after('submission_date');
            $table->string('original_filename')->nullable()->after('file_path');

            $table->string('verification_status', 30)
                ->default('Pending')
                ->after('original_filename');

            $table->text('verification_remarks')
                ->nullable()
                ->after('verification_status');

            $table->dateTime('verified_at')
                ->nullable()
                ->after('verification_remarks');
        });
    }

    public function down(): void
    {
        Schema::table('vendor_document', function (Blueprint $table) {
            $table->dropColumn([
                'file_path',
                'original_filename',
                'verification_status',
                'verification_remarks',
                'verified_at',
            ]);
        });
    }
};
