<?php

namespace Tests\Feature;

use App\Models\Reservation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class VendorRentalPaymentHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status');
            $table->timestamps();
        });

        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->integer('vendor_id')->primary();
            $table->string('email');
            $table->string('password_hash');
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->integer('admin_id')->nullable();
            $table->date('reservation_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->string('reservation_status');
            $table->string('contract_finalization_status', 60)->nullable();
            $table->timestamp('requirements_submitted_at')->nullable();
            $table->string('contract_finalized_by_type', 30)->nullable();
            $table->unsignedInteger('contract_finalized_by_id')->nullable();
            $table->string('contract_finalized_by_name', 150)->nullable();
            $table->timestamp('contract_finalized_at')->nullable();
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->string('stall_number');
            $table->string('stall_type')->nullable();
            $table->string('stall_location')->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->nullable();
        });

        Schema::create('vendor_document', function (Blueprint $table): void {
            $table->increments('document_id');
            $table->integer('vendor_id');
            $table->string('document_type', 100);
            $table->string('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('verification_status', 30)->default('Pending');
            $table->text('verification_remarks')->nullable();
            $table->timestamp('verified_at')->nullable();
        });

        Schema::create('rental_contract_requirements', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->integer('reservation_id');
            $table->integer('vendor_document_id')->nullable();
            $table->string('requirement_type', 100);
            $table->string('status', 30)->default('Pending');
            $table->text('remarks')->nullable();
            $table->string('verified_by_type', 30)->nullable();
            $table->unsignedInteger('verified_by_id')->nullable();
            $table->string('verified_by_name', 150)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->string('payment_type')->nullable();
            $table->decimal('amount', 10, 2);
            $table->date('payment_date')->nullable();
            $table->string('payment_status')->nullable();
            $table->string('official_receipt_no')->nullable();
        });

        Schema::create('installment_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->integer('reservation_id');
            $table->string('schedule_status');
            $table->unsignedInteger('number_of_months');
            $table->decimal('monthly_amount', 10, 2);
            $table->timestamps();
        });

        Schema::create('installment_schedule_items', function (Blueprint $table): void {
            $table->increments('installment_id');
            $table->integer('schedule_id');
            $table->unsignedInteger('installment_number');
            $table->date('due_date')->nullable();
            $table->decimal('amount_due', 10, 2);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('installment_status')->nullable();
            $table->timestamps();
        });

        Schema::create('additional_rental_charges', function (Blueprint $table): void {
            $table->increments('additional_charge_id');
            $table->integer('reservation_id');
            $table->integer('stall_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('rental_amount', 10, 2);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('payment_status')->nullable();
        });

        $migration = require database_path(
            'migrations/2026_12_11_120000_create_additional_rental_charge_payments_table.php'
        );
        $migration->up();

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Ari',
            'last_name' => 'Admin',
            'username' => 'ari',
            'password_hash' => 'not-used',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('additional_rental_charge_payments');
        Schema::dropIfExists('additional_rental_charges');
        Schema::dropIfExists('installment_schedule_items');
        Schema::dropIfExists('installment_schedule');
        Schema::dropIfExists('payment');
        Schema::dropIfExists('rental_contract_requirements');
        Schema::dropIfExists('vendor_document');
        Schema::dropIfExists('reservation_stall');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('vendor_accounts');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_vendor_can_view_only_their_own_read_only_rental_and_payment_history(): void
    {
        $this->addVendor(1, 'Olivia', 'Reyes');
        $this->addVendor(2, 'Marco', 'Santos');
        DB::table('vendor_accounts')->insert([
            'vendor_id' => 1,
            'email' => 'olivia@example.test',
            'password_hash' => 'not-used',
            'email_verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->addReservation(1, 1);
        $this->addReservation(2, 2);
        DB::table('stall')->insert([
            ['stall_id' => 1, 'stall_number' => 'A-01', 'stall_type' => 'Retail', 'stall_location' => 'Ground Floor'],
            ['stall_id' => 2, 'stall_number' => 'B-99', 'stall_type' => 'Food', 'stall_location' => 'Upper Floor'],
        ]);
        DB::table('reservation_stall')->insert([
            ['reservation_id' => 1, 'stall_id' => 1, 'rental_months' => 1, 'rental_amount' => 1000],
            ['reservation_id' => 2, 'stall_id' => 2, 'rental_months' => 1, 'rental_amount' => 9000],
        ]);
        DB::table('additional_rental_charges')->insert([
            [
                'additional_charge_id' => 1,
                'reservation_id' => 1,
                'stall_id' => 1,
                'start_date' => '2026-03-01',
                'end_date' => '2026-04-01',
                'rental_months' => 1,
                'rental_amount' => 800,
                'amount_paid' => 100,
                'payment_status' => 'Partial',
            ],
            [
                'additional_charge_id' => 2,
                'reservation_id' => 2,
                'stall_id' => 2,
                'start_date' => '2026-03-01',
                'end_date' => '2026-04-01',
                'rental_months' => 1,
                'rental_amount' => 900,
                'amount_paid' => 300,
                'payment_status' => 'Partial',
            ],
        ]);
        DB::table('additional_rental_charge_payments')->insert([
            [
                'additional_charge_payment_id' => 1,
                'additional_charge_id' => 1,
                'admin_id' => 1,
                'amount' => 100,
                'payment_date' => '2026-03-01',
                'reference' => 'OWN-ADDITIONAL-REF',
                'remarks' => 'Own charge payment',
                'submission_token' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'additional_charge_payment_id' => 2,
                'additional_charge_id' => 2,
                'admin_id' => 1,
                'amount' => 300,
                'payment_date' => '2026-03-01',
                'reference' => 'OTHER-ADDITIONAL-REF',
                'remarks' => 'Other vendor payment',
                'submission_token' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('rental_contract_requirements')->insert([
            [
                'reservation_id' => 1,
                'requirement_type' => 'Business Permit',
                'status' => 'Incomplete',
                'remarks' => 'Bring an updated physical copy.',
            ],
            [
                'reservation_id' => 1,
                'requirement_type' => 'Signed Rental Contract',
                'status' => 'Pending',
                'remarks' => null,
            ],
        ]);
        DB::table('payment')->insert([
            [
                'payment_id' => 1,
                'reservation_id' => 1,
                'payment_type' => 'Cash',
                'amount' => 200,
                'payment_date' => '2026-01-15',
                'payment_status' => 'Recorded',
                'official_receipt_no' => 'OWN-RECEIPT-001',
            ],
            [
                'payment_id' => 2,
                'reservation_id' => 2,
                'payment_type' => 'Cash',
                'amount' => 300,
                'payment_date' => '2026-01-16',
                'payment_status' => 'Recorded',
                'official_receipt_no' => 'OTHER-RECEIPT-002',
            ],
        ]);
        DB::table('installment_schedule')->insert([
            'reservation_id' => 1,
            'schedule_status' => 'Active',
            'number_of_months' => 3,
            'monthly_amount' => 500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('installment_schedule_items')->insert([
            [
                'schedule_id' => 1,
                'installment_number' => 1,
                'due_date' => '2026-01-01',
                'amount_due' => 500,
                'amount_paid' => 200,
                'installment_status' => 'Partially Paid',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'schedule_id' => 1,
                'installment_number' => 2,
                'due_date' => '2027-01-01',
                'amount_due' => 500,
                'amount_paid' => 0,
                'installment_status' => 'Upcoming',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'schedule_id' => 1,
                'installment_number' => 3,
                'due_date' => today()->toDateString(),
                'amount_due' => 500,
                'amount_paid' => 0,
                'installment_status' => 'Due',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->withSession([
            'vendor_id' => 1,
            'vendor_auth_method' => 'email',
        ])->get(route('vendor.payments.index'))
            ->assertOk()
            ->assertSee('class="portal-nav-link is-active"', false)
            ->assertSee('href="'.route('vendor.payments.index').'"', false)
            ->assertSee('data-portal-sidebar-width-toggle', false)
            ->assertSee('data-preference-key="stallspace.vendor-sidebar.1.width"', false)
            ->assertSee('title="Rentals &amp; Payments"', false)
            ->assertSeeText('Sign out')
            ->assertSeeText('Olivia Reyes')
            ->assertSeeText('Active vendor account')
            ->assertDontSeeText('Vendor Portal')
            ->assertSeeText('RES-1001')
            ->assertSeeText('A-01')
            ->assertSeeText('Awaiting Office Finalization')
            ->assertSeeText('Market Admin office')
            ->assertSeeText('Business Permit')
            ->assertSeeText('Bring an updated physical copy.')
            ->assertSeeText('Signed Rental Contract')
            ->assertSeeText('OWN-RECEIPT-001')
            ->assertSeeText('Installment schedule')
            ->assertSeeText('Remaining balance')
            ->assertSee('₱300.00', false)
            ->assertSeeText('Overdue')
            ->assertSeeText('Upcoming')
            ->assertSeeText('Due')
            ->assertSeeText('Rental installments are monthly.')
            ->assertSeeText('Jan 01, 2026')
            ->assertSeeText('Additional rental charges')
            ->assertSee('₱800.00', false)
            ->assertSee('₱100.00', false)
            ->assertSeeText('OWN-ADDITIONAL-REF')
            ->assertSeeText('Own charge payment')
            ->assertSeeText('Ari Admin')
            ->assertDontSeeText('RES-1002')
            ->assertDontSeeText('B-99')
            ->assertDontSeeText('OTHER-RECEIPT-002')
            ->assertDontSeeText('OTHER-ADDITIONAL-REF')
            ->assertSeeText('read-only')
            ->assertSeeText('face-to-face');

        $this->withSession([
            'vendor_id' => 1,
            'vendor_auth_method' => 'email',
        ])->post(route('vendor.payments.index'))
            ->assertStatus(405);
    }

    public function test_vendor_sees_monthly_payment_terms_before_schedule_generation(): void
    {
        $this->addVendor(1, 'Olivia', 'Reyes');
        DB::table('vendor_accounts')->insert([
            'vendor_id' => 1,
            'email' => 'olivia@example.test',
            'password_hash' => 'not-used',
            'email_verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->addReservation(1, 1);
        DB::table('stall')->insert([
            'stall_id' => 1,
            'stall_number' => 'A-01',
            'stall_type' => 'Retail',
            'stall_location' => 'Ground Floor',
        ]);
        DB::table('reservation_stall')->insert([
            'reservation_id' => 1,
            'stall_id' => 1,
            'rental_months' => 1,
            'monthly_rental_rate' => 1000,
            'rental_amount' => 1000,
        ]);

        $this->withSession([
            'vendor_id' => 1,
            'vendor_auth_method' => 'email',
        ])->get(route('vendor.payments.index'))
            ->assertOk()
            ->assertSeeText('Rental payment terms')
            ->assertSeeText('Rental installments are monthly.')
            ->assertSeeText('first installment is due one month after the rental start date')
            ->assertSeeText('exact due dates are generated when the Administrator finalizes the contract')
            ->assertDontSeeText('Installment schedule');
    }

    private function addVendor(int $id, string $firstName, string $lastName): void
    {
        DB::table('vendor')->insert([
            'vendor_id' => $id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addReservation(int $id, int $vendorId): void
    {
        DB::table('reservation')->insert([
            'reservation_id' => $id,
            'vendor_id' => $vendorId,
            'reservation_date' => '2026-01-01',
            'start_date' => '2026-02-01',
            'end_date' => null,
            'total_amount' => $id === 1 ? 1000 : 9000,
            'reservation_status' => 'Confirmed',
            'contract_finalization_status' => $id === 1
                ? Reservation::CONTRACT_AWAITING_FINALIZATION
                : null,
        ]);
    }
}
