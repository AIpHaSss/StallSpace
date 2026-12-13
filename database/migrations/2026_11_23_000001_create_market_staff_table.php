<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('market_staff', function (Blueprint $t) {
            $t->integer('staff_id')->autoIncrement();
            $t->primary('staff_id');

            $t->string('first_name', 50);
            $t->string('last_name', 50);
            $t->timestamp('created_at')->nullable()->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_staff');
    }
};
