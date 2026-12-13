
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('vendor_document', function (Blueprint $t) {
            $t->integer('document_id')->autoIncrement();

            // Avoid duplicate primary-key declaration on SQLite.
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $t->primary('document_id');
            }

            $t->integer('vendor_id');

            $t->string('document_type', 100);

            $t->integer('quantity_required')
                ->nullable()
                ->default(null);

            $t->integer('quantity_submitted')
                ->nullable()
                ->default(0);

            $t->string('document_status', 30)
                ->nullable()
                ->default('Pending');

            $t->date('submission_date')->nullable();

            $t->foreign('vendor_id')
                ->references('vendor_id')->on('vendor')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_document');
    }
};
