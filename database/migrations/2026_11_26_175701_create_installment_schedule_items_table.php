<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_schedule_items', function (Blueprint $table) {
            $table->increments('installment_id');

            $table->unsignedInteger('schedule_id');

            $table->unsignedSmallInteger('installment_number');

            $table->date('due_date');

            $table->decimal('amount_due', 12, 2);
            $table->decimal('amount_paid', 12, 2)->default(0);

            $table->string('installment_status', 20)->default('Pending');

            $table->timestamps();

            $table->foreign('schedule_id')
                ->references('schedule_id')
                ->on('installment_schedule')
                ->onDelete('restrict');

            $table->unique(['schedule_id', 'installment_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installment_schedule_items');
    }
};
