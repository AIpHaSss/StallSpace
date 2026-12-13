<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        if (
            Schema::hasColumn('audit_logs', 'username')
            || Schema::hasColumn('audit_logs', 'user_agent')
        ) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->string('username', 50)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->index(['username', 'created_at'], 'audit_logs_username_created_at_index');
            $table->index(['ip_address', 'created_at'], 'audit_logs_ip_created_at_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $columns = Schema::getColumnListing('audit_logs');
        $indexNames = array_column(Schema::getIndexes('audit_logs'), 'name');

        if (
            ! in_array('username', $columns, true)
            || ! in_array('user_agent', $columns, true)
            || ! in_array('audit_logs_username_created_at_index', $indexNames, true)
            || ! in_array('audit_logs_ip_created_at_index', $indexNames, true)
        ) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropIndex('audit_logs_username_created_at_index');
            $table->dropIndex('audit_logs_ip_created_at_index');
            $table->dropColumn(['username', 'user_agent']);
        });
    }
};
