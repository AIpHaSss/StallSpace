<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('vendor', function (Blueprint $t) {
            $t->integer('vendor_id')->autoIncrement();

            // Avoid duplicate primary-key declaration on SQLite.
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $t->primary('vendor_id');
            }

            $t->string('first_name', 50);
            $t->string('last_name', 50);
            $t->string('contact_number', 20)->nullable();
            $t->string('email', 100)->nullable();
            $t->string('business_type', 100)->nullable();

            $t->timestamp('created_at')->nullable()->useCurrent();

            $t->string('access_code', 255)->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor');
    }
};
