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

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->bigIncrements('audit_id');
            $table->string('actor_type', 20);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name', 150)->nullable();
            $table->string('action', 100);
            $table->string('module', 100);
            $table->text('description');
            $table->string('affected_record_id', 100)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable();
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
            $table->string('reservation_status', 30)->default('Confirmed');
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

        Schema::create('vendor_approval_requests', function (Blueprint $table): void {
            $table->increments('request_id');
            $table->string('request_type', 20);
            $table->integer('staff_id');
            $table->integer('vendor_id')->nullable();
            $table->string('status', 20)->default('Pending');
        });

        Schema::create('delinquency_cases', function (Blueprint $table): void {
            $table->increments('case_id');
            $table->integer('vendor_id')->nullable();
            $table->integer('reservation_id');
            $table->integer('assigned_admin_id')->nullable();
            $table->integer('operational_staff_id')->nullable();
            $table->string('case_status', 40)->default('Open');
        });

        Schema::create('rental_summary_review_cycles', function (Blueprint $table): void {
            $table->increments('cycle_id');
            $table->integer('reservation_id');
            $table->integer('cycle_number');
            $table->string('status', 50)->default('Awaiting Staff Endorsements');
        });

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Test',
            'last_name' => 'Admin',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('rental_summary_review_cycles');
        Schema::dropIfExists('delinquency_cases');
        Schema::dropIfExists('vendor_approval_requests');
        Schema::dropIfExists('market_staff_activation_tokens');
        Schema::dropIfExists('market_staff_blocks');
        Schema::dropIfExists('reservation_request_stall');
        Schema::dropIfExists('reservation_requests');
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('audit_logs');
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
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'action' => 'staff_deactivated',
            'module' => 'Market Staff Management',
            'affected_record_id' => '1',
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
            ->assertSessionHas('error');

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
            ->assertSessionHas('error');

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
            ->assertSessionHas('error');

        $this->assertDatabaseHas('market_staff', [
            'staff_id' => 1,
            'status' => 'Active',
        ]);
    }

    public function test_pending_vendor_approval_requests_block_deactivation_but_resolved_requests_do_not(): void
    {
        $this->addStaff(1);
        DB::table('vendor_approval_requests')->insert([
            'request_id' => 1,
            'request_type' => 'registration',
            'staff_id' => 1,
            'status' => 'Pending',
        ]);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect(route('admin.market-staff.show', 1))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'pending vendor approval requests')
            );

        $this->assertSame('Active', DB::table('market_staff')->where('staff_id', 1)->value('status'));
        $this->assertSame(0, DB::table('audit_logs')->count());

        DB::table('vendor_approval_requests')
            ->where('request_id', 1)
            ->update(['status' => 'Approved']);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success');

        $this->assertSame('Inactive', DB::table('market_staff')->where('staff_id', 1)->value('status'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'staff_deactivated',
            'affected_record_id' => '1',
        ]);
    }

    public function test_edit_status_pathway_uses_the_same_pending_approval_preflight(): void
    {
        $this->addStaff(1);
        DB::table('vendor_approval_requests')->insert([
            'request_id' => 1,
            'request_type' => 'registration',
            'staff_id' => 1,
            'status' => 'Pending',
        ]);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.update', 1), [
                'first_name' => 'Test',
                'last_name' => 'Staff',
                'status' => 'Inactive',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'pending vendor approval requests')
            );

        $this->assertSame('Active', DB::table('market_staff')->where('staff_id', 1)->value('status'));
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_historical_finalized_responsibility_does_not_block_deactivation(): void
    {
        $this->addStaff(1);
        DB::table('reservation')->insert([
            'reservation_id' => 1,
            'contract_finalization_status' => 'Finalized',
            'reservation_status' => 'Completed',
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => 1,
            'stall_id' => 10,
            'responsible_staff_id' => 1,
        ]);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success');

        $this->assertSame('Inactive', DB::table('market_staff')->where('staff_id', 1)->value('status'));
        $this->assertDatabaseHas('reservation_stall', [
            'reservation_id' => 1,
            'responsible_staff_id' => 1,
        ]);
    }

    public function test_unresolved_delinquency_work_blocks_direct_deactivation(): void
    {
        $this->addStaff(1);
        DB::table('reservation')->insert([
            'reservation_id' => 1,
            'contract_finalization_status' => 'Finalized',
            'reservation_status' => 'Completed',
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => 1,
            'stall_id' => 10,
            'responsible_staff_id' => 1,
        ]);
        DB::table('delinquency_cases')->insert([
            'case_id' => 1,
            'reservation_id' => 1,
            'case_status' => 'Open',
        ]);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect(route('admin.market-staff.show', 1))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'unresolved delinquency cases')
            );

        $this->assertSame('Active', DB::table('market_staff')->where('staff_id', 1)->value('status'));
    }

    public function test_direct_activation_writes_an_audit_event(): void
    {
        $this->addStaff(1);
        DB::table('market_staff')->where('staff_id', 1)->update(['status' => 'Inactive']);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.status', 1))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'action' => 'staff_activated',
            'module' => 'Market Staff Management',
            'affected_record_id' => '1',
        ]);
    }

    public function test_edit_status_pathway_audits_activation(): void
    {
        $this->addStaff(1);
        DB::table('market_staff')->where('staff_id', 1)->update(['status' => 'Inactive']);

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.market-staff.update', 1), [
                'first_name' => 'Test',
                'last_name' => 'Staff',
                'status' => 'Active',
            ])
            ->assertRedirect(route('admin.market-staff.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'action' => 'staff_activated',
            'module' => 'Market Staff Management',
            'affected_record_id' => '1',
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
