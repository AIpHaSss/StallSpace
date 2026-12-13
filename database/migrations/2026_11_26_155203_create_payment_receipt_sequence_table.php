<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_receipt_sequence', function (Blueprint $table) {
            $table->char('section_hash', 64);
            $table->text('section_combination');
            $table->unsignedSmallInteger('receipt_year');
            $table->unsignedTinyInteger('receipt_month');
            $table->unsignedInteger('last_number')->default(0);

            $table->primary([
                'section_hash',
                'receipt_year',
                'receipt_month'
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_receipt_sequence');
    }
};
