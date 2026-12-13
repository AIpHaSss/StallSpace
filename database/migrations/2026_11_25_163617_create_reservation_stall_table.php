<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_stall', function (Blueprint $table) {
            $table->integer('reservation_id');
            $table->integer('stall_id');

            $table->primary(['reservation_id', 'stall_id']);

            $table->foreign('reservation_id')
                ->references('reservation_id')
                ->on('reservation')
                ->onUpdate('cascade')
                ->onDelete('restrict');

            $table->foreign('stall_id')
                ->references('stall_id')
                ->on('stall')
                ->onUpdate('cascade')
                ->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_stall');
    }
};
