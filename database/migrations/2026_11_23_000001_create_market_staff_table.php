<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_staff', function (Blueprint $table) {
            // Auto-incrementing primary key
            $table->integer('staff_id')->autoIncrement();

            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $table->primary('staff_id');
            }

            // Market Staff information
            $table->string('first_name', 50);
            $table->string('last_name', 50);

            // Record creation timestamp
            $table->timestamp('created_at')
                ->nullable()
                ->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_staff');
    }
};
