<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('reservation_stall', function (Blueprint $table) {
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);
        });

        // Retrieve existing stall reservations and their original details.
        $records = DB::table('reservation_stall')
            ->join(
                'reservation',
                'reservation_stall.reservation_id',
                '=',
                'reservation.reservation_id'
            )
            ->join(
                'stall',
                'reservation_stall.stall_id',
                '=',
                'stall.stall_id'
            )
            ->select(
                'reservation_stall.reservation_id',
                'reservation_stall.stall_id',
                'reservation.start_date',
                'reservation.end_date',
                'stall.rental_price'
            )
            ->get();

        // Populate the new fields for existing records.
        foreach ($records as $record) {

            $startDate = Carbon::parse($record->start_date);
            $endDate = Carbon::parse($record->end_date);

            // Use the existing rental duration calculation.
            $rentalMonths = (($endDate->year - $startDate->year) * 12)
                + ($endDate->month - $startDate->month);

            if ($endDate->day > $startDate->day) {
                $rentalMonths++;
            }

            $rentalMonths = max(1, $rentalMonths);

            // Calculate the rental amount for this individual stall.
            $rentalAmount = round(
                (float) $record->rental_price * $rentalMonths,
                2
            );

            DB::table('reservation_stall')
                ->where('reservation_id', $record->reservation_id)
                ->where('stall_id', $record->stall_id)
                ->update([
                    'start_date' => $record->start_date,
                    'end_date' => $record->end_date,
                    'rental_months' => $rentalMonths,
                    'rental_amount' => $rentalAmount,
                ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reservation_stall', function (Blueprint $table) {
            $table->dropColumn([
                'start_date',
                'end_date',
                'rental_months',
                'rental_amount',
            ]);
        });
    }
};
