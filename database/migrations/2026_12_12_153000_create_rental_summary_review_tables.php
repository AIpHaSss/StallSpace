<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_summary_review_cycles', function (Blueprint $table): void {
            $table->bigIncrements('cycle_id');
            $table->integer('reservation_id');
            $table->unsignedInteger('cycle_number');
            $table->enum('status', [
                'Awaiting Staff Endorsements',
                'Pending Admin Review',
                'Approved',
                'Returned for Correction',
            ])->default('Awaiting Staff Endorsements');
            $table->integer('admin_id')->nullable();
            $table->string('admin_name', 150)->nullable();
            $table->text('admin_remarks')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->enum('vendor_notification_status', [
                'Pending',
                'Sent',
                'Failed',
            ])->default('Pending');
            $table->timestamp('vendor_notification_attempted_at')->nullable();
            $table->timestamp('vendor_notification_sent_at')->nullable();
            $table->text('vendor_notification_error')->nullable();
            $table->timestamps();

            $table->unique(
                ['reservation_id', 'cycle_number'],
                'rsrc_reservation_cycle_unique'
            );
            $table->index(
                ['reservation_id', 'status'],
                'rsrc_reservation_status_idx'
            );
            $table->index('admin_id', 'rsrc_admin_idx');
            $table->foreign('reservation_id', 'rsrc_reservation_fk')
                ->references('reservation_id')
                ->on('reservation')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->foreign('admin_id', 'rsrc_admin_fk')
                ->references('admin_id')
                ->on('administrator')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });

        Schema::create('rental_summary_staff_endorsements', function (Blueprint $table): void {
            $table->bigIncrements('endorsement_id');
            $table->unsignedBigInteger('cycle_id');
            $table->integer('staff_id');
            $table->string('staff_name', 150);
            $table->unsignedInteger('version')->default(1);
            $table->text('remarks');
            $table->json('scope_snapshot');
            $table->timestamp('submitted_at');
            $table->timestamps();

            $table->unique(
                ['cycle_id', 'staff_id', 'version'],
                'rsse_cycle_staff_version_unique'
            );
            $table->index(
                ['cycle_id', 'staff_id'],
                'rsse_cycle_staff_idx'
            );
            $table->index('staff_id', 'rsse_staff_idx');
            $table->foreign('cycle_id', 'rsse_cycle_fk')
                ->references('cycle_id')
                ->on('rental_summary_review_cycles')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->foreign('staff_id', 'rsse_staff_fk')
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });

        Schema::create('rental_summary_endorsement_stalls', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('endorsement_id');
            $table->integer('stall_id');
            $table->string('stall_number', 20);
            $table->string('map_id', 100)->nullable();
            $table->timestamps();

            $table->unique(
                ['endorsement_id', 'stall_id'],
                'rses_endorsement_stall_unique'
            );
            $table->index('stall_id', 'rses_stall_idx');
            $table->foreign('endorsement_id', 'rses_endorsement_fk')
                ->references('endorsement_id')
                ->on('rental_summary_staff_endorsements')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->foreign('stall_id', 'rses_stall_fk')
                ->references('stall_id')
                ->on('stall')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_summary_endorsement_stalls');
        Schema::dropIfExists('rental_summary_staff_endorsements');
        Schema::dropIfExists('rental_summary_review_cycles');
    }
};
