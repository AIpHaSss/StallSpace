<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketStaffDeactivationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
        });

        Schema::create('market_staff', function (Blueprint $table) {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status');
            $table->boolean('activation_required')->default(false);
        });

        Schema::create('market_staff_activation_tokens', function (Blueprint $table): void {
            $table->bigIncrements('activation_id');
            $table->integer('staff_id')->unique();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->string('delivery_status', 20)->default('queued');
            $table->unsignedSmallInteger('delivery_attempts')->default(0);
            $table->timestamp('last_attempted_at')->nullable();
            $table->string('last_delivery_error', 255)->nullable();
            $table->char('delivery_lease_owner', 36)->nullable();
            $table->char('delivery_lease_token_hash', 64)->nullable();
            $table->string('delivery_lease_recipient', 100)->nullable();
            $table->timestamp('delivery_lease_expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor', function (Blueprint $table) {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
        });

        Schema::create('stall', function (Blueprint $table) {
            $table->increments('stall_id');
            $table->integer('staff_id')->nullable();
        });

        Schema::create('reservation', function (Blueprint $table) {
            $table->increments('reservation_id');
            $table->string('contract_finalization_status', 60)->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table) {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
        });

        Schema::create('reservation_requests', function (Blueprint $table) {
            $table->bigIncrements('request_id');
            $table->string('request_status', 20)->default('Pending');
        });

        Schema::create('reservation_request_stall', function (Blueprint $table) {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
        });

        Schema::create('market_staff_blocks', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('staff_id');
            $table->unsignedTinyInteger('block_number')->unique();
        });

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Test',
            'last_name' => 'Admin',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('market_staff_activation_tokens');
        Schema::dropIfExists('market_staff_blocks');
        Schema::dropIfExists('reservation_request_stall');
        Schema::dropIfExists('reservation_requests');
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('market_staff');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_staff_without_assignments_can_be_deactivated_from_the_directory(): void
    {
        $this->addStaff(1);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success', 'Test Staff is now Inactive.');

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => 1,
            'status' => 'Inactive',
        ]);
    }

    public function test_staff_with_responsibilities_is_sent_to_the_transfer_workflow(): void
    {
        $this->addStaff(1);
        DB::table('vendor')->insert([
            'vendor_id' => 1,
            'staff_id' => 1,
        ]);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect(route('admin.market-staff.show', 1))
            ->assertSessionHas(
                'error',
                'Transfer this staff member’s vendors, stalls, blocks, pending reservation-request responsibilities, and unfinalized reservation responsibilities to an active replacement before deactivation.'
            );

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => 1,
            'status' => 'Active',
        ]);
    }

    public function test_staff_with_unfinished_reservation_responsibilities_cannot_be_deactivated_directly(): void
    {
        $this->addStaff(1);
        DB::table('reservation')->insert([
            'reservation_id' => 1,
            'contract_finalization_status' => 'Awaiting Office Finalization',
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => 1,
            'stall_id' => 10,
            'responsible_staff_id' => 1,
        ]);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect(route('admin.market-staff.show', 1))
            ->assertSessionHas(
                'error',
                'Transfer this staff member’s vendors, stalls, blocks, pending reservation-request responsibilities, and unfinalized reservation responsibilities to an active replacement before deactivation.'
            );

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => 1,
            'status' => 'Active',
        ]);
    }

    public function test_staff_with_pending_request_responsibilities_cannot_be_deactivated_directly(): void
    {
        $this->addStaff(1);
        DB::table('reservation_requests')->insert([
            'request_id' => 1,
            'request_status' => 'Pending',
        ]);
        DB::table('reservation_request_stall')->insert([
            'request_id' => 1,
            'stall_id' => 10,
            'responsible_staff_id' => 1,
        ]);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect(route('admin.market-staff.show', 1))
            ->assertSessionHas(
                'error',
                'Transfer this staff member’s vendors, stalls, blocks, pending reservation-request responsibilities, and unfinalized reservation responsibilities to an active replacement before deactivation.'
            );

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => 1,
            'status' => 'Active',
        ]);
    }

    private function addStaff(int $staffId): void
    {
        DB::table('market_staff')->insert([
            'staff_id' => $staffId,
            'first_name' => 'Test',
            'last_name' => 'Staff',
            'status' => 'Active',
        ]);
    }
}
