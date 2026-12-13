<?php

namespace Tests\Feature;

use App\Models\Stall;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StallStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
        });

        Schema::create('stall', function (Blueprint $table) {
            $table->increments('stall_id');
            $table->integer('staff_id');
            $table->string('stall_number');
            $table->string('stall_status');
            $table->boolean('is_archived')->default(false);
        });

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Test',
            'last_name' => 'Admin',
        ]);

        Schema::create('reservation', function (Blueprint $table) {
            $table->increments('reservation_id');
            $table->string('reservation_status');
            $table->date('start_date');
            $table->date('end_date')->nullable();
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->integer('vendor_id');
            $table->string('request_status');
            $table->date('start_date');
            $table->date('end_date')->nullable();
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table) {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
        });

        DB::table('stall')->insert([
            'stall_id' => 1,
            'staff_id' => 1,
            'stall_number' => 'TEST-01',
            'stall_status' => 'Occupied',
        ]);

        $reservationId = DB::table('reservation')->insertGetId([
            'reservation_status' => 'Confirmed',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]);

        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => 1,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('reservation_request_stall');
        Schema::dropIfExists('reservation_requests');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_reserved_status_persists_on_directory_refresh(): void
    {
        DB::table('stall')
            ->where('stall_id', 1)
            ->update(['stall_status' => 'Reserved']);

        $stall = Stall::findOrFail(1);
        $stall->refreshStatus();

        $this->assertSame('Reserved', $stall->stall_status);
    }

    public function test_confirming_a_current_reservation_can_force_occupied_status(): void
    {
        DB::table('stall')
            ->where('stall_id', 1)
            ->update(['stall_status' => 'Reserved']);

        $stall = Stall::findOrFail(1);
        $stall->refreshStatus();
        $this->assertSame('Reserved', $stall->stall_status);

        $stall->refreshStatus(true);
        $this->assertSame('Occupied', $stall->stall_status);
    }

    public function test_open_ended_confirmed_rental_keeps_stall_occupied(): void
    {
        DB::table('reservation')->update(['end_date' => null]);
        DB::table('reservation_stall')->update(['end_date' => null]);

        $stall = Stall::findOrFail(1);
        $stall->refreshStatus(true);

        $this->assertSame('Occupied', $stall->stall_status);
    }

    public function test_pending_staff_request_marks_stall_reserved_but_never_occupied(): void
    {
        DB::table('reservation_stall')->delete();
        DB::table('reservation')->delete();
        DB::table('stall')
            ->where('stall_id', 1)
            ->update(['stall_status' => 'Available']);

        $requestId = DB::table('reservation_requests')->insertGetId([
            'vendor_id' => 1,
            'request_status' => 'Pending',
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(30)->toDateString(),
        ]);
        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => 1,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(30)->toDateString(),
        ]);

        $stall = Stall::findOrFail(1);
        $stall->refreshStatus();

        $this->assertSame('Reserved', $stall->stall_status);

        DB::table('reservation_requests')
            ->where('request_id', $requestId)
            ->update(['request_status' => 'Rejected']);
        $stall->refreshStatus();

        $this->assertSame('Available', $stall->stall_status);
    }

    public function test_maintenance_and_archived_stall_statuses_are_not_overwritten(): void
    {
        $stall = Stall::findOrFail(1);
        $stall->update(['stall_status' => 'Under Maintenance']);
        $stall->refreshStatus(true);
        $this->assertSame('Under Maintenance', $stall->stall_status);

        $stall->update([
            'stall_status' => 'Available',
            'is_archived' => true,
        ]);
        $stall->refreshStatus(true);
        $this->assertSame('Available', $stall->stall_status);
    }
}
