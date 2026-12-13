<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_task_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('run_uuid')->unique('scheduled_task_runs_run_uuid_unique');
            $table->string('task_key', 100);
            $table->timestamp('scheduled_for');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->string('outcome', 20);
            $table->integer('exit_code')->nullable();
            $table->string('skip_reason', 100)->nullable();
            $table->string('error_class', 191)->nullable();
            $table->text('error_summary')->nullable();
            $table->uuid('scheduler_instance_id')->nullable();
            $table->string('release_id', 100)->nullable();
            $table->timestamps();

            $table->index(
                ['task_key', 'scheduled_for'],
                'scheduled_task_runs_task_slot_idx'
            );
            $table->index(
                ['outcome', 'completed_at'],
                'scheduled_task_runs_outcome_completed_idx'
            );
            $table->index('completed_at', 'scheduled_task_runs_completed_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_task_runs');
    }
};
