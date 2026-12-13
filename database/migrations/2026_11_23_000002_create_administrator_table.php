<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('administrator', function (Blueprint $t) {
            $t->integer('admin_id')->autoIncrement();

            // SQLite already creates a primary key through autoIncrement().
            // MySQL requires the explicit primary key declaration.
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $t->primary('admin_id');
            }

            $t->string('first_name', 50);
            $t->string('last_name', 50);
            $t->string('username', 50)->unique();
            $t->string('password_hash', 255);
            $t->timestamp('created_at')->nullable()->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('administrator');
    }
};
