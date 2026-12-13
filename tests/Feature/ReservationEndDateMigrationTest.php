<?php

namespace Tests\Feature;

use App\Models\Reservation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReservationEndDateMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('reservation');
        Schema::create('reservation', function (Blueprint $table) {
            $table->increments('reservation_id');
            $table->date('end_date');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('reservation');

        parent::tearDown();
    }

    public function test_migration_allows_open_ended_reservations(): void
    {
        $migration = require base_path(
            'database/migrations/2026_12_02_014800_make_reservation_end_date_nullable.php'
        );
        $migration->up();

        $endDateColumn = collect(DB::select('PRAGMA table_info(reservation)'))
            ->firstWhere('name', 'end_date');

        $this->assertSame(0, (int) $endDateColumn->notnull);

        DB::table('reservation')->insert(['end_date' => null]);
    }

    public function test_open_ended_reservation_has_no_calculable_contract_duration(): void
    {
        $reservation = new Reservation([
            'start_date' => '2001-01-01',
            'end_date' => null,
        ]);

        $this->assertSame(0, $reservation->rental_months);
    }
}
