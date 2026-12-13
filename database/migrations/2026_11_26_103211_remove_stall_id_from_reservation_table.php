<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('reservation', 'stall_id')) {
            DB::table('reservation')
                ->select('reservation_id', 'stall_id')
                ->whereNotNull('stall_id')
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('reservation_stall')
                        ->whereColumn('reservation_stall.reservation_id', 'reservation.reservation_id')
                        ->whereColumn('reservation_stall.stall_id', 'reservation.stall_id');
                })
                ->orderBy('reservation_id')
                ->chunkById(500, function ($reservations): void {
                    $stallAssignments = [];

                    foreach ($reservations as $reservation) {
                        $stallAssignments[] = [
                            'reservation_id' => $reservation->reservation_id,
                            'stall_id' => $reservation->stall_id,
                        ];
                    }

                    if ($stallAssignments !== []) {
                        DB::table('reservation_stall')->insert($stallAssignments);
                    }
                }, 'reservation_id');

            $hasMissingStallAssignments = DB::table('reservation')
                ->whereNotNull('stall_id')
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('reservation_stall')
                        ->whereColumn('reservation_stall.reservation_id', 'reservation.reservation_id')
                        ->whereColumn('reservation_stall.stall_id', 'reservation.stall_id');
                })
                ->exists();

            if ($hasMissingStallAssignments) {
                throw new RuntimeException(
                    'Could not verify every reservation stall assignment in reservation_stall; reservation.stall_id was not dropped.'
                );
            }
        }

        Schema::table('reservation', function (Blueprint $table) {
            // Remove the old stall relationship.
            // The migration has already been applied to your current database.
            if (Schema::hasColumn('reservation', 'stall_id')) {
                $table->dropForeign(['stall_id']);
                $table->dropColumn('stall_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('reservation', function (Blueprint $table) {
            if (! Schema::hasColumn('reservation', 'stall_id')) {
                $table->integer('stall_id')->nullable();

                $table->foreign('stall_id')
                    ->references('stall_id')
                    ->on('stall')
                    ->onUpdate('cascade')
                    ->onDelete('restrict');
            }
        });
    }
};
