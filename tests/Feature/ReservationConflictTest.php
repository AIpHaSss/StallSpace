<?php

namespace Tests\Feature;

use App\Services\ReservationAvailability;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReservationConflictTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('reservation', function (Blueprint $table) {
            $table->increments('reservation_id');
            $table->integer('vendor_id')->default(1);
            $table->string('reservation_status');
            $table->date('start_date');
            $table->date('end_date')->nullable();
        });

        Schema::create('stall', function (Blueprint $table) {
            $table->increments('stall_id');
        });

        Schema::create('reservation_stall', function (Blueprint $table) {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        Schema::create('reservation_requests', function (Blueprint $table) {
            $table->bigIncrements('request_id');
            $table->integer('vendor_id')->default(1);
            $table->string('request_status');
            $table->date('start_date');
            $table->date('end_date')->nullable();
        });

        Schema::create('reservation_request_stall', function (Blueprint $table) {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        DB::table('stall')->insert([
            ['stall_id' => 1],
            ['stall_id' => 2],
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('reservation_request_stall');
        Schema::dropIfExists('reservation_requests');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('stall');

        parent::tearDown();
    }

    public function test_pending_and_confirmed_reservations_block_only_overlapping_periods(): void
    {
        $startDate = now()->addDays(10)->toDateString();
        $endDate = now()->addDays(20)->toDateString();

        $this->addReservation('Pending', $startDate, $endDate, [1]);
        $this->addReservation('Confirmed', $startDate, $endDate, [2]);

        $overlappingStart = now()->addDays(15)->toDateString();
        $overlappingEnd = now()->addDays(25)->toDateString();
        $nonOverlappingStart = now()->addDays(21)->toDateString();

        $this->assertTrue($this->stallsTaken([1], $overlappingStart, $overlappingEnd));
        $this->assertTrue($this->stallsTaken([2], $overlappingStart, $overlappingEnd));
        $this->assertTrue($this->stallsTaken(
            [1],
            now()->addDays(5)->toDateString(),
            $startDate
        ));
        $this->assertTrue($this->stallsTaken(
            [2],
            $endDate,
            now()->addDays(25)->toDateString()
        ));
        $this->assertFalse($this->stallsTaken([1], $nonOverlappingStart, $overlappingEnd));
        $this->assertFalse($this->stallsTaken([2], $nonOverlappingStart, $overlappingEnd));
    }

    public function test_cancelled_completed_and_expired_reservations_do_not_block(): void
    {
        $requestedStart = now()->addDays(10)->toDateString();
        $requestedEnd = now()->addDays(20)->toDateString();

        foreach (['Cancelled', 'Completed'] as $status) {
            $this->addReservation(
                $status,
                $requestedStart,
                $requestedEnd,
                [$status === 'Cancelled' ? 1 : 2]
            );
        }

        $this->addReservation(
            'Confirmed',
            now()->subDays(10)->toDateString(),
            now()->subDay()->toDateString(),
            [1]
        );

        $this->assertFalse($this->stallsTaken([1], $requestedStart, $requestedEnd));
        $this->assertFalse($this->stallsTaken([2], $requestedStart, $requestedEnd));
    }

    public function test_multiple_stalls_and_excluding_the_reservation_being_confirmed(): void
    {
        $reservationId = $this->addReservation(
            'Pending',
            now()->addDays(10)->toDateString(),
            now()->addDays(20)->toDateString(),
            [2]
        );

        $requestedStart = now()->addDays(15)->toDateString();
        $requestedEnd = now()->addDays(25)->toDateString();

        $this->assertTrue($this->stallsTaken([1, 2], $requestedStart, $requestedEnd));
        $this->assertFalse($this->stallsTaken(
            [2],
            now()->addDays(10)->toDateString(),
            now()->addDays(20)->toDateString(),
            $reservationId
        ));
    }

    public function test_open_ended_reservations_block_overlapping_dates(): void
    {
        $reservationId = DB::table('reservation')->insertGetId([
            'reservation_status' => 'Confirmed',
            'start_date' => now()->subDays(10)->toDateString(),
            'end_date' => null,
        ]);

        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => 1,
        ]);

        $this->assertTrue($this->stallsTaken(
            [1],
            now()->addDays(10)->toDateString(),
            now()->addDays(20)->toDateString()
        ));
    }

    public function test_historical_pending_requests_block_inclusive_overlaps_but_rejected_requests_do_not(): void
    {
        $requestId = $this->addRequest(
            'Pending',
            '2020-01-01',
            '2020-02-01',
            [1]
        );

        $this->assertTrue($this->stallsTaken([1], '2020-02-01', '2020-03-01'));
        $this->assertFalse($this->stallsTaken([1], '2020-02-02', '2020-03-01'));

        DB::table('reservation_requests')
            ->where('request_id', $requestId)
            ->update(['request_status' => 'Rejected']);

        $this->assertFalse($this->stallsTaken([1], '2020-01-15', '2020-01-20'));
    }

    public function test_open_ended_pending_requests_block_future_dates(): void
    {
        $this->addRequest('Pending', '2019-01-01', null, [2]);

        $this->assertTrue($this->stallsTaken([2], '2035-01-01', '2035-02-01'));
        $this->assertTrue($this->stallsTaken([2], '2020-01-01', null));
    }

    public function test_approved_request_is_counted_once_through_its_confirmed_reservation(): void
    {
        $this->addReservation(
            'Confirmed',
            '2030-01-01',
            '2030-02-01',
            [1]
        );
        $this->addRequest(
            'Approved',
            '2030-01-01',
            '2030-02-01',
            [1]
        );

        $availability = app(ReservationAvailability::class);

        $this->assertTrue($availability->hasConflicts([1], '2030-01-01', '2030-02-01'));
        $this->assertSame(
            1,
            $availability->countOverlappingVendorStalls(1, '2030-01-01', '2030-02-01')
        );
    }

    private function addReservation(
        string $status,
        string $startDate,
        ?string $endDate,
        array $stallIds
    ): int {
        $reservationId = DB::table('reservation')->insertGetId([
            'vendor_id' => 1,
            'reservation_status' => $status,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);

        foreach ($stallIds as $stallId) {
            DB::table('reservation_stall')->insert([
                'reservation_id' => $reservationId,
                'stall_id' => $stallId,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ]);
        }

        return (int) $reservationId;
    }

    private function addRequest(
        string $status,
        string $startDate,
        ?string $endDate,
        array $stallIds
    ): int {
        $requestId = DB::table('reservation_requests')->insertGetId([
            'vendor_id' => 1,
            'request_status' => $status,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);

        foreach ($stallIds as $stallId) {
            DB::table('reservation_request_stall')->insert([
                'request_id' => $requestId,
                'stall_id' => $stallId,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ]);
        }

        return (int) $requestId;
    }

    private function stallsTaken(
        array $stallIds,
        string $startDate,
        ?string $endDate,
        $exceptReservationId = null
    ): bool {
        return app(ReservationAvailability::class)->hasConflicts(
            $stallIds,
            $startDate,
            $endDate,
            $exceptReservationId === null ? null : (int) $exceptReservationId
        );
    }
}
