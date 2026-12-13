<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);

            $table->primary(['request_id', 'stall_id']);
            $table->index('stall_id', 'reservation_request_stall_stall_index');

            $table->foreign('request_id')
                ->references('request_id')
                ->on('reservation_requests')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->foreign('stall_id')
                ->references('stall_id')
                ->on('stall')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_request_stall');
    }
};
