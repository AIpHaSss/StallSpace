<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_staff_blocks', function (Blueprint $table) {
            $table->id();

            $table->unsignedTinyInteger('block_number')->unique();

            $table->integer('staff_id');

            $table->foreign('staff_id')
                ->references('staff_id')
                ->on('market_staff')
                ->cascadeOnUpdate()
                ->restrictOnDelete();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_staff_blocks');
    }
};
