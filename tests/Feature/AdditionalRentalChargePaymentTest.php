<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdditionalRentalChargePaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
            $table->boolean('is_active')->default(true);
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('reservation_status', 30)->default('Confirmed');
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->string('stall_number', 20);
        });

        Schema::create('additional_rental_charges', function (Blueprint $table): void {
            $table->increments('additional_charge_id');
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('rental_months');
            $table->decimal('rental_amount', 10, 2);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('payment_status', 30)->default('Unpaid');
            $table->timestamps();
        });

        $migration = require database_path(
            'migrations/2026_12_11_120000_create_additional_rental_charge_payments_table.php'
        );
        $migration->up();

        Schema::create('installment_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->integer('reservation_id');
            $table->decimal('total_amount', 10, 2);
            $table->unsignedInteger('number_of_months');
            $table->decimal('monthly_amount', 10, 2);
            $table->date('first_due_date');
            $table->string('schedule_status', 30);
            $table->timestamps();
        });

        Schema::create('installment_schedule_items', function (Blueprint $table): void {
            $table->increments('installment_id');
            $table->integer('schedule_id');
            $table->unsignedInteger('installment_number');
            $table->date('due_date');
            $table->decimal('amount_due', 10, 2);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('installment_status', 30);
            $table->timestamps();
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

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Ari',
            'last_name' => 'Admin',
            'username' => 'ari',
            'password_hash' => 'not-used',
            'is_active' => true,
        ]);
        DB::table('reservation')->insert([
            'reservation_id' => 1,
            'vendor_id' => 1,
            'staff_id' => 1,
            'reservation_status' => 'Confirmed',
        ]);
        DB::table('stall')->insert([
            'stall_id' => 1,
            'stall_number' => 'A-01',
        ]);
        DB::table('additional_rental_charges')->insert([
            'additional_charge_id' => 1,
            'reservation_id' => 1,
            'stall_id' => 1,
            'start_date' => '2027-01-01',
            'end_date' => '2027-02-01',
            'rental_months' => 1,
            'rental_amount' => 1000,
            'amount_paid' => 0,
            'payment_status' => 'Unpaid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('installment_schedule')->insert([
            'schedule_id' => 1,
            'reservation_id' => 1,
            'total_amount' => 900,
            'number_of_months' => 1,
            'monthly_amount' => 900,
            'first_due_date' => '2027-01-01',
            'schedule_status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('installment_schedule_items')->insert([
            'installment_id' => 1,
            'schedule_id' => 1,
            'installment_number' => 1,
            'due_date' => '2027-02-01',
            'amount_due' => 900,
            'amount_paid' => 125,
            'installment_status' => 'Partially Paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('installment_schedule_items');
        Schema::dropIfExists('installment_schedule');
        Schema::dropIfExists('additional_rental_charge_payments');
        Schema::dropIfExists('additional_rental_charges');
        Schema::dropIfExists('stall');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_admin_can_record_partial_and_full_additional_charge_payments_without_changing_installments(): void
    {
        $this->asAdmin()
            ->post($this->paymentRoute(), $this->paymentData('250.25'))
            ->assertRedirect(route('admin.reservations.show', 1))
            ->assertSessionHas('success');

        $charge = DB::table('additional_rental_charges')
            ->where('additional_charge_id', 1)
            ->first();
        $this->assertSame(250.25, (float) $charge->amount_paid);
        $this->assertSame('Partial', $charge->payment_status);
        $this->assertSame(749.75, round(
            (float) $charge->rental_amount - (float) $charge->amount_paid,
            2
        ));

        $partialPayment = DB::table('additional_rental_charge_payments')->sole();
        $this->assertSame(1, (int) $partialPayment->admin_id);
        $this->assertSame(250.25, (float) $partialPayment->amount);
        $this->assertSame('2026-12-10', substr($partialPayment->payment_date, 0, 10));
        $this->assertSame('ADDITIONAL-REF-01', $partialPayment->reference);
        $this->assertSame('First payment', $partialPayment->remarks);

        $this->asAdmin()
            ->post($this->paymentRoute(), $this->paymentData('749.75'))
            ->assertRedirect(route('admin.reservations.show', 1))
            ->assertSessionHas('success');

        $charge = DB::table('additional_rental_charges')
            ->where('additional_charge_id', 1)
            ->first();
        $this->assertSame(1000.0, (float) $charge->amount_paid);
        $this->assertSame('Paid', $charge->payment_status);
        $this->assertSame(2, DB::table('additional_rental_charge_payments')->count());
        $this->assertSame(0.0, (float) (1000 - $charge->amount_paid));

        $this->assertSame(125.0, (float) DB::table('installment_schedule_items')
            ->where('installment_id', 1)
            ->value('amount_paid'));
        $this->assertSame(900.0, (float) DB::table('installment_schedule')
            ->where('schedule_id', 1)
            ->value('total_amount'));
        $this->assertSame(2, DB::table('audit_logs')
            ->where('action', 'additional_rental_charge_payment_recorded')
            ->count());
    }

    public function test_zero_negative_and_over_balance_charge_payments_are_rejected(): void
    {
        foreach (['0', '-1'] as $amount) {
            $this->asAdmin()
                ->post($this->paymentRoute(), $this->paymentData($amount))
                ->assertSessionHasErrors('additional_charge_payment.amount');
        }

        $this->asAdmin()
            ->post($this->paymentRoute(), $this->paymentData('1000.01'))
            ->assertSessionHasErrors('additional_charge_payment.amount');

        $this->assertSame(0.0, (float) DB::table('additional_rental_charges')
            ->where('additional_charge_id', 1)
            ->value('amount_paid'));
        $this->assertSame(0, DB::table('additional_rental_charge_payments')->count());
    }

    public function test_repeated_submission_token_does_not_duplicate_a_charge_payment(): void
    {
        $data = $this->paymentData('250');

        $this->asAdmin()
            ->post($this->paymentRoute(), $data)
            ->assertSessionHas('success');
        $this->asAdmin()
            ->post($this->paymentRoute(), $data)
            ->assertSessionHas('success');

        $this->assertSame(1, DB::table('additional_rental_charge_payments')->count());
        $this->assertSame(250.0, (float) DB::table('additional_rental_charges')
            ->where('additional_charge_id', 1)
            ->value('amount_paid'));
    }

    public function test_market_staff_cannot_record_additional_charge_payments(): void
    {
        $this->withSession(['market_staff_id' => 1])
            ->post($this->paymentRoute(), $this->paymentData('100'))
            ->assertRedirect(route('admin.login'));

        $this->assertSame(0, DB::table('additional_rental_charge_payments')->count());
        $this->assertSame(0.0, (float) DB::table('additional_rental_charges')
            ->where('additional_charge_id', 1)
            ->value('amount_paid'));
    }

    private function asAdmin()
    {
        return $this->withSession(['admin_id' => 1]);
    }

    private function paymentRoute(int $reservationId = 1, int $chargeId = 1): string
    {
        return route('admin.reservations.additional-rental-charges.payments.store', [
            'reservation' => $reservationId,
            'charge' => $chargeId,
        ]);
    }

    private function paymentData(string $amount): array
    {
        return [
            'additional_charge_payment' => [
                'amount' => $amount,
                'payment_date' => '2026-12-10',
                'reference' => 'ADDITIONAL-REF-01',
                'remarks' => 'First payment',
                'submission_token' => (string) Str::uuid(),
            ],
        ];
    }
}
