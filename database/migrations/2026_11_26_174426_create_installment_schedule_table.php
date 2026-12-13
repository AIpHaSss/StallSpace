<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_schedule', function (Blueprint $table) {
            $table->increments('schedule_id');

            $table->integer('reservation_id');

            $table->decimal('total_amount', 12, 2);
            $table->unsignedSmallInteger('number_of_months');
            $table->decimal('monthly_amount', 12, 2);

            $table->date('first_due_date');
            $table->string('schedule_status', 20)->default('Active');

            $table->timestamps();

            $table->foreign('reservation_id')
                ->references('reservation_id')
                ->on('reservation')
                ->onDelete('restrict');

            $table->unique('reservation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installment_schedule');
    }
};
