<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('process_heartbeats', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('role', 20);
            $table->string('instance_identifier', 191)->nullable();
            $table->string('hostname', 255)->nullable();
            $table->unsignedInteger('process_id')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('heartbeat_at');
            $table->timestamp('stopped_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(
                ['role', 'heartbeat_at'],
                'process_heartbeats_role_heartbeat_idx'
            );
            $table->index(
                ['role', 'stopped_at', 'heartbeat_at'],
                'process_heartbeats_role_stopped_heartbeat_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('process_heartbeats');
    }
};
