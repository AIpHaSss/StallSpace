<?php

namespace Tests\Feature;

use App\Mail\AdminEventNotificationMail;
use App\Models\Administrator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VendorReservationRequestTest extends TestCase
{
    private const REQUIRED_DOCUMENTS = [
        'Business Permit',
        'Barangay Clearance',
        'Valid Government ID',
        'Cedula',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['vendor_documents.required' => self::REQUIRED_DOCUMENTS]);
        Storage::fake('local');

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status')->default('Active');
            $table->string('username')->nullable();
            $table->string('password_hash')->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->boolean('activation_required')->default(false);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->integer('staff_id')->nullable();
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('business_name');
            $table->string('business_type')->nullable();
            $table->string('contact_number')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->string('status');
            $table->string('access_code')->unique();
            $table->timestamps();
        });

        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->integer('vendor_id')->primary();
            $table->string('email')->unique();
            $table->string('password_hash');
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_document', function (Blueprint $table): void {
            $table->increments('document_id');
            $table->integer('vendor_id');
            $table->string('document_type', 100);
            $table->integer('quantity_required')->default(1);
            $table->integer('quantity_submitted')->default(1);
            $table->string('document_status', 30)->default('Complete');
            $table->date('submission_date')->nullable();
            $table->string('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('verification_status', 30)->default('Verified');
            $table->text('verification_remarks')->nullable();
            $table->dateTime('verified_at')->nullable();
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->integer('staff_id');
            $table->string('stall_number', 20);
            $table->string('map_id', 100)->nullable()->unique();
            $table->string('stall_type', 50)->nullable();
            $table->string('stall_location', 100)->nullable();
            $table->string('stall_status', 30)->default('Available');
            $table->boolean('is_archived')->default(false);
            $table->decimal('rental_price', 10, 2)->default(0);
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->integer('staff_id');
            $table->integer('admin_id')->nullable();
            $table->date('reservation_date');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->default(1);
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->string('reservation_status', 30)->default('Pending');
            $table->string('contract_finalization_status')->nullable();
            $table->text('remarks')->nullable();
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->integer('reservation_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);
            $table->primary(['reservation_id', 'stall_id']);
        });

        Schema::create('reservation_requests', function (Blueprint $table): void {
            $table->bigIncrements('request_id');
            $table->integer('staff_id')->nullable();
            $table->string('request_source', 20)->default('staff');
            $table->integer('vendor_id');
            $table->date('reservation_date');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->text('requested_remarks')->nullable();
            $table->string('request_status', 20)->default('Pending');
            $table->integer('reviewer_admin_id')->nullable();
            $table->text('review_remarks')->nullable();
            $table->timestamp('submitted_at')->useCurrent();
            $table->timestamp('reviewed_at')->nullable();
            $table->integer('reservation_id')->nullable();
            $table->timestamps();
        });

        Schema::create('reservation_request_stall', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id');
            $table->integer('stall_id');
            $table->integer('responsible_staff_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 10, 2)->nullable();
            $table->decimal('rental_amount', 10, 2)->default(0);
            $table->primary(['request_id', 'stall_id']);
        });

        Schema::create('payment', function (Blueprint $table): void {
            $table->increments('payment_id');
            $table->integer('reservation_id');
            $table->decimal('amount', 10, 2);
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->bigIncrements('audit_id');
            $table->string('actor_type', 20);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('action');
            $table->string('module');
            $table->text('description');
            $table->string('affected_record_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $notificationMigration = require database_path(
            'migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationMigration->up();
    }

    protected function tearDown(): void
    {
        foreach ([
            'notifications',
            'audit_logs',
            'payment',
            'reservation_request_stall',
            'reservation_requests',
            'reservation_stall',
            'reservation',
            'stall',
            'vendor_document',
            'vendor_accounts',
            'vendor',
            'market_staff',
            'administrator',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_active_activated_vendor_can_submit_two_stalls_without_creating_a_reservation_or_payment(): void
    {
        Mail::fake();
        config(['notifications.admin_email_recipients' => ['admin@example.test']]);
        $activeAdminId = $this->createAdministrator('active-admin');
        $secondActiveAdminId = $this->createAdministrator('second-active-admin');
        $inactiveAdminId = $this->createAdministrator('inactive-admin', false);
        [$vendorId, $staffId] = $this->createVendor();
        $firstStallId = $this->createStall($staffId, 'A-01', 1250);
        $secondStallId = $this->createStall($staffId, 'A-02', 900);
        $minimumDate = now()->toDateString();

        $response = $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.create'));

        $response
            ->assertOk()
            ->assertSee('id="reservation_date" name="reservation_date" type="date" min="'.$minimumDate.'"', false)
            ->assertSee('id="start_date" name="start_date" type="date" min="'.$minimumDate.'"', false)
            ->assertSee('id="end_date" name="end_date" type="date" value="" required', false)
            ->assertSeeText('All stall rentals require a minimum contract period of twelve (12) months.')
            ->assertSeeText('Choose available stalls')
            ->assertSeeText('Market Section Legend')
            ->assertSee('images/market-section-legend.svg')
            ->assertSee('Grocery gray; Tailoring green; Footwear orange; Glassware light gray; Rice brown; Commercial cyan; RTW purple; Native blue; Novelty dark navy; School/Office Supplies pink.')
            ->assertSeeText('Available')
            ->assertSeeText('Selected')
            ->assertSeeText('Unavailable')
            ->assertSeeText('StallSpace Vendor Rental Terms and Conditions')
            ->assertSeeText('By checking the acceptance box, I confirm that I have read, understood, and agreed')
            ->assertSee('Submitting this form does not automatically create a Reservation or Payment.', false);
        $this->assertMatchesRegularExpression(
            '/<input\b(?=[^>]*\bid="terms_accepted")(?=[^>]*\bname="terms_accepted")(?=[^>]*\btype="checkbox")[^>]*>/',
            $response->getContent()
        );

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$firstStallId, $secondStallId],
                'terms_accepted' => null,
            ]))
            ->assertSessionHasErrors('terms_accepted');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$firstStallId, $secondStallId],
            ]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHas('success');

        $request = DB::table('reservation_requests')->first();
        $this->assertNotNull($request);
        $this->assertSame('vendor', $request->request_source);
        $this->assertSame($staffId, (int) $request->staff_id);
        $this->assertSame($vendorId, (int) $request->vendor_id);
        $this->assertSame('Pending', $request->request_status);

        $stalls = DB::table('reservation_request_stall')->orderBy('stall_id')->get();
        $this->assertCount(2, $stalls);
        $this->assertSame([12, 12], $stalls->pluck('rental_months')->map(fn ($months): int => (int) $months)->all());
        $this->assertEquals([1250.00, 900.00], $stalls->pluck('monthly_rental_rate')->map(fn ($rate): float => (float) $rate)->all());
        $this->assertEquals([15000.00, 10800.00], $stalls->pluck('rental_amount')->map(fn ($amount): float => (float) $amount)->all());
        $this->assertSame([$staffId, $staffId], $stalls->pluck('responsible_staff_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(0, DB::table('reservation')->count());
        $this->assertSame(0, DB::table('payment')->count());
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'vendor',
            'actor_id' => $vendorId,
            'action' => 'vendor_reservation_request_submitted',
        ]);

        foreach ([$activeAdminId, $secondActiveAdminId] as $adminId) {
            $notification = Administrator::query()
                ->findOrFail($adminId)
                ->notifications()
                ->sole();

            $this->assertSame('reservation_request.submitted', $notification->data['event_type']);
            $this->assertStringContainsString('Test Vendor 1', $notification->data['message']);
            $this->assertStringContainsString('Test Business 1', $notification->data['message']);
            $this->assertStringContainsString('A-01, A-02', $notification->data['message']);
            $this->assertSame([
                'route' => 'admin.reservation-requests.show',
                'parameters' => ['requestId' => (int) $request->request_id],
            ], $notification->data['destination']);
        }

        $this->assertSame(
            0,
            Administrator::query()->findOrFail($inactiveAdminId)->notifications()->count()
        );
        Mail::assertSent(
            AdminEventNotificationMail::class,
            function (AdminEventNotificationMail $mail): bool {
                $this->assertTrue($mail->hasTo('admin@example.test'));
                $mail->assertHasSubject('New vendor reservation request awaiting review');
                $this->assertStringContainsString('Test Vendor 1', $mail->notificationMessage);
                $this->assertStringContainsString('Test Business 1', $mail->notificationMessage);
                $this->assertStringContainsString('A-01, A-02', $mail->notificationMessage);
                $this->assertStringNotContainsString('request #', strtolower($mail->notificationMessage));

                return true;
            }
        );
    }

    public function test_vendor_reservation_map_is_the_only_stall_browser_and_preserves_multi_stall_submission(): void
    {
        Mail::fake();
        config(['notifications.admin_email_recipients' => ['admin@example.test']]);
        $this->createAdministrator('pagination-admin');
        [$vendorId, $staffId] = $this->createVendor();
        $stallIds = [];

        for ($number = 1; $number <= 11; $number++) {
            $stallIds[] = $this->createStall(
                $staffId,
                'P-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                status: $number === 1 ? 'Reserved' : 'Available'
            );
        }

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.create'))
            ->assertOk()
            ->assertSee('id="vendor-reservation-map"', false)
            ->assertDontSee('vendor-stall-pagination', false)
            ->assertDontSee('vendor-stall-page-summary', false)
            ->assertDontSee('vendor-available-stalls', false)
            ->assertDontSee('vendor-stall-option', false)
            ->assertSee('id="vendor-stall-information-modal"', false)
            ->assertSee('window.StallSpaceBindVendorStallMap(map, activateMapStall)', false)
            ->assertSee('selector.toggle(stallId)', false)
            ->assertSee('selectStallFromMap(stall, element)', false)
            ->assertSee('selector.remove(stall.stall_id)', false)
            ->assertSee("input.name = 'stall_ids[]';", false)
            ->assertSee('catalogById.get(pendingStallId)?.stall_status', false)
            ->assertSeeText('Your Selected Stalls')
            ->assertSeeText('Click an available stall to select it.')
            ->assertDontSeeText('Page 1 of 1')
            ->assertViewHas('initialStalls', fn ($stalls): bool => $stalls->count() === 11)
            ->assertViewHas('stallCatalog', function ($catalog) use ($stallIds): bool {
                $stall = $catalog->firstWhere('stall_id', $stallIds[0]);

                return $catalog->count() === 11
                    && $stall !== null
                    && $stall['stall_number'] === 'P-01'
                    && $stall['stall_type'] === 'Retail'
                    && $stall['stall_location'] === 'Ground Floor'
                    && $stall['stall_status'] === 'Reserved'
                    && $stall['rental_price'] === 1000.0;
            });

        $this->asEmailVendor($vendorId)
            ->getJson(route('vendor.reservations.availability', [
                'start_date' => '2050-01-10',
                'end_date' => '2051-01-10',
            ]))
            ->assertOk()
            ->assertJsonPath('stalls.0.stall_id', $stallIds[0])
            ->assertJsonPath('stalls.0.availability', 'Available');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallIds[0], $stallIds[10]],
            ]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHas('success');

        $submittedStallIds = DB::table('reservation_request_stall')
            ->orderBy('stall_id')
            ->pluck('stall_id')
            ->map(fn ($stallId): int => (int) $stallId)
            ->all();

        $this->assertEqualsCanonicalizing(
            [$stallIds[0], $stallIds[10]],
            $submittedStallIds
        );
    }

    public function test_vendor_cannot_reserve_stalls_assigned_to_active_but_unactivated_staff(): void
    {
        [$vendorId] = $this->createVendor(assignStaff: false);
        $staffId = $this->createStaff();
        $stallId = $this->createStall($staffId, 'ACTIVATION-PENDING');
        DB::table('market_staff')
            ->where('staff_id', $staffId)
            ->update(['activation_required' => true]);

        $this->asEmailVendor($vendorId)
            ->getJson(route('vendor.reservations.availability', [
                'start_date' => '2050-01-10',
                'end_date' => '2051-01-10',
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'stalls');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallId],
            ]))
            ->assertSessionHasErrors('stall_ids');

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_eligible_unassigned_vendor_can_access_and_submit_stalls_across_market_blocks(): void
    {
        [$vendorId] = $this->createVendor(assignStaff: false);
        $firstStaffId = $this->createStaff();
        $secondStaffId = $this->createStaff();
        $firstStallId = $this->createStall(
            $firstStaffId,
            'J-01',
            blockNumber: 1
        );
        $secondStallId = $this->createStall(
            $secondStaffId,
            'J-02',
            blockNumber: 2
        );

        $availability = $this->asEmailVendor($vendorId)
            ->getJson(route('vendor.reservations.availability', [
                'start_date' => '2050-01-10',
                'end_date' => '2051-01-10',
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'stalls');

        $this->assertEqualsCanonicalizing(
            [$firstStallId, $secondStallId],
            array_column($availability->json('stalls'), 'stall_id')
        );

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.create'))
            ->assertOk()
            ->assertSeeText('available across the market')
            ->assertViewHas('initialStalls', function ($stalls) use (
                $firstStallId,
                $secondStallId
            ): bool {
                return $stalls->pluck('stall_id')->all() === [
                    $firstStallId,
                    $secondStallId,
                ];
            });

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$secondStallId, $firstStallId],
            ]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHas('success');

        $reservationRequest = DB::table('reservation_requests')->sole();
        $this->assertSame($secondStaffId, (int) $reservationRequest->staff_id);
        $this->assertNull(
            DB::table('vendor')->where('vendor_id', $vendorId)->value('staff_id')
        );
        $this->assertEqualsCanonicalizing(
            [$firstStallId, $secondStallId],
            DB::table('reservation_request_stall')
                ->where('request_id', $reservationRequest->request_id)
                ->pluck('stall_id')
                ->map(fn ($stallId): int => (int) $stallId)
                ->all()
        );
        $this->assertSame(
            [$firstStaffId, $secondStaffId],
            DB::table('stall')
                ->whereIn('stall_id', [$firstStallId, $secondStallId])
                ->orderBy('stall_id')
                ->pluck('staff_id')
                ->map(fn ($staffId): int => (int) $staffId)
                ->all()
        );
        $responsibilities = DB::table('reservation_request_stall')
            ->where('request_id', $reservationRequest->request_id)
            ->orderBy('stall_id')
            ->pluck('responsible_staff_id')
            ->map(fn ($staffId): int => (int) $staffId)
            ->all();
        $this->assertSame([$firstStaffId, $secondStaffId], $responsibilities);
    }

    public function test_unassigned_vendor_cannot_access_or_submit_without_all_valid_required_documents(): void
    {
        $documentStates = ['missing', 'pending', 'rejected', 'invalid_file'];

        foreach ($documentStates as $index => $state) {
            [$vendorId] = $this->createVendor(assignStaff: false);
            $stallId = $this->createStall(
                $this->createStaff(),
                'DOC-'.($index + 1),
                blockNumber: $index + 1
            );

            if ($state === 'missing') {
                DB::table('vendor_document')
                    ->where('vendor_id', $vendorId)
                    ->where('document_type', 'Cedula')
                    ->delete();
            } elseif ($state === 'pending' || $state === 'rejected') {
                DB::table('vendor_document')
                    ->where('vendor_id', $vendorId)
                    ->where('document_type', 'Business Permit')
                    ->update([
                        'verification_status' => $state === 'pending'
                            ? 'Pending'
                            : 'Rejected',
                    ]);
            } else {
                $filePath = DB::table('vendor_document')
                    ->where('vendor_id', $vendorId)
                    ->where('document_type', 'Business Permit')
                    ->value('file_path');
                Storage::disk('local')->delete($filePath);
            }

            $this->asEmailVendor($vendorId)
                ->getJson(route('vendor.reservations.availability', [
                    'start_date' => '2050-01-10',
                    'end_date' => '2051-01-10',
                ]))
                ->assertUnprocessable()
                ->assertJsonPath('stalls', []);

            $this->asEmailVendor($vendorId)
                ->get(route('vendor.reservations.create'))
                ->assertOk()
                ->assertSeeText('Your current stall commitments: 0 of 2 distinct stalls.')
                ->assertSeeText('Admin must approve every required document')
                ->assertDontSee('id="vendor-reservation-map"', false)
                ->assertDontSee('name="stall_ids[]"', false);

            $this->asEmailVendor($vendorId)
                ->post(route('vendor.reservations.store'), $this->validPayload([
                    'stall_ids' => [$stallId],
                ]))
                ->assertSessionHasErrors('vendor');
        }

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_vendor_request_notifications_are_discarded_when_an_outer_transaction_rolls_back(): void
    {
        $adminId = $this->createAdministrator('rollback-admin');
        [$vendorId, $staffId] = $this->createVendor();
        $stallId = $this->createStall($staffId, 'ROLLBACK-01');

        DB::beginTransaction();

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallId],
            ]))
            ->assertRedirect(route('vendor.reservations.index'));

        $this->assertSame(1, DB::table('reservation_requests')->count());
        $this->assertSame(
            0,
            Administrator::query()->findOrFail($adminId)->notifications()->count()
        );

        DB::rollBack();

        $this->assertSame(0, DB::table('reservation_requests')->count());
        $this->assertSame(
            0,
            Administrator::query()->findOrFail($adminId)->notifications()->count()
        );
    }

    public function test_missing_and_null_end_dates_are_rejected(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $stallId = $this->createStall($staffId, 'B-01', 1250);

        $missingEndDatePayload = $this->validPayload(['stall_ids' => [$stallId]]);
        unset($missingEndDatePayload['end_date']);

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $missingEndDatePayload)
            ->assertSessionHasErrors('end_date');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallId],
                'end_date' => '',
            ]))
            ->assertSessionHasErrors('end_date');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallId],
                'end_date' => null,
            ]))
            ->assertSessionHasErrors('end_date');

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_vendor_submission_rejects_invalid_reservation_and_rental_date_order(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $reservationDateStallId = $this->createStall($staffId, 'B-02');
        $endDateStallId = $this->createStall($staffId, 'B-03');
        $startDate = now()->addDay()->toDateString();
        $reservationDate = now()->addDays(2)->toDateString();

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$reservationDateStallId],
                'reservation_date' => $reservationDate,
                'start_date' => $startDate,
            ]))
            ->assertSessionHasErrors(['reservation_date', 'start_date']);

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$endDateStallId],
                'end_date' => $startDate,
            ]))
            ->assertSessionHasErrors('end_date');

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_vendor_submission_rejects_past_reservation_and_rental_start_dates(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $stallId = $this->createStall($staffId, 'DATE-PAST');
        $yesterday = now()->subDay()->toDateString();
        $today = now()->toDateString();

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallId],
                'reservation_date' => $yesterday,
                'start_date' => $today,
            ]))
            ->assertSessionHasErrors('reservation_date');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallId],
                'reservation_date' => $yesterday,
                'start_date' => $yesterday,
            ]))
            ->assertSessionHasErrors(['reservation_date', 'start_date']);

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_vendor_submission_requires_twelve_calendar_months(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $stallId = $this->createStall($staffId, 'DATE-SHORT');
        $startDate = CarbonImmutable::createFromFormat('!Y-m-d', now()->addYears(2)->toDateString(), config('app.timezone'));

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallId],
                'reservation_date' => now()->toDateString(),
                'start_date' => $startDate->toDateString(),
                'end_date' => $startDate->addMonthsNoOverflow(11)->toDateString(),
            ]))
            ->assertSessionHasErrors('end_date');

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_vendor_submission_accepts_exact_and_longer_twelve_month_terms(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $stallIds = [
            $this->createStall($staffId, 'DATE-VALID-12'),
            $this->createStall($staffId, 'DATE-VALID-14'),
        ];
        $startDate = CarbonImmutable::createFromFormat('!Y-m-d', now()->addYears(2)->toDateString(), config('app.timezone'));
        $reservationDate = now()->toDateString();

        foreach ([
            [$stallIds[0], $startDate->addMonthsNoOverflow(12)->toDateString()],
            [$stallIds[1], $startDate->addMonthsNoOverflow(14)->toDateString()],
        ] as [$stallId, $endDate]) {
            $this->asEmailVendor($vendorId)
                ->post(route('vendor.reservations.store'), $this->validPayload([
                    'stall_ids' => [$stallId],
                    'reservation_date' => $reservationDate,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate,
                ]))
                ->assertRedirect(route('vendor.reservations.index'))
                ->assertSessionHas('success');
        }

        $this->assertSame(2, DB::table('reservation_requests')->count());
    }

    public function test_twelve_month_minimum_uses_calendar_months_for_leap_day_starts(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $shortStallId = $this->createStall($staffId, 'DATE-LEAP-SHORT');
        $exactStallId = $this->createStall($staffId, 'DATE-LEAP-EXACT');
        $leapYear = now()->year + 1;

        while (! CarbonImmutable::create($leapYear, 1, 1, 0, 0, 0, config('app.timezone'))->isLeapYear()) {
            $leapYear++;
        }

        $startDate = CarbonImmutable::create(
            $leapYear,
            2,
            29,
            0,
            0,
            0,
            config('app.timezone')
        );
        $minimumEndDate = $startDate->addMonthsNoOverflow(12);

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$shortStallId],
                'reservation_date' => now()->toDateString(),
                'start_date' => $startDate->toDateString(),
                'end_date' => $minimumEndDate->subDay()->toDateString(),
            ]))
            ->assertSessionHasErrors('end_date');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$exactStallId],
                'reservation_date' => now()->toDateString(),
                'start_date' => $startDate->toDateString(),
                'end_date' => $minimumEndDate->toDateString(),
            ]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHas('success');
    }

    public function test_pending_inactive_unactivated_and_legacy_vendor_sessions_cannot_submit(): void
    {
        [$pendingId, $staffId] = $this->createVendor('Pending');
        $stallId = $this->createStall($staffId, 'C-01');
        $this->asEmailVendor($pendingId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$stallId]]))
            ->assertRedirect(route('vendor.reservations.activation-required'));

        [$inactiveId, $inactiveStaffId] = $this->createVendor('Inactive');
        $inactiveStallId = $this->createStall($inactiveStaffId, 'C-02');
        $this->asEmailVendor($inactiveId)
            ->get(route('vendor.reservations.index'))
            ->assertRedirect(route('vendor.login'));
        $this->asEmailVendor($inactiveId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$inactiveStallId]]))
            ->assertRedirect(route('vendor.login'));

        [$unactivatedId, $unactivatedStaffId] = $this->createVendor('Active', activated: false);
        $unactivatedStallId = $this->createStall($unactivatedStaffId, 'C-03');
        $this->asEmailVendor($unactivatedId)
            ->get(route('vendor.reservations.index'))
            ->assertRedirect(route('vendor.login'));
        $this->asEmailVendor($unactivatedId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$unactivatedStallId]]))
            ->assertRedirect(route('vendor.login'));

        [$legacyId, $legacyStaffId] = $this->createVendor('Active', withAccount: false);
        $legacyStallId = $this->createStall($legacyStaffId, 'C-04');
        $this->withSession([
            'vendor_id' => $legacyId,
            'vendor_auth_method' => 'access_code',
        ])->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$legacyStallId]]))
            ->assertRedirect(route('vendor.login'));

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_pending_vendor_is_redirected_to_activation_guidance_and_can_open_documents(): void
    {
        [$vendorId] = $this->createVendor('Pending');

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.index'))
            ->assertRedirect(route('vendor.reservations.activation-required'));

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.activation-required'))
            ->assertOk()
            ->assertSeeText('Your account needs to become Active before you can access reservation requests.')
            ->assertSeeText('Submit all required documents from your Documents page.')
            ->assertSeeText('Wait for the Market Administrator to verify your submissions.')
            ->assertSeeText('Once your account is Active, Reservation Requests will become available in your portal.')
            ->assertSee('href="'.route('vendor.documents.index').'"', false)
            ->assertSeeText('Go to Documents');

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.documents.index'))
            ->assertOk()
            ->assertSeeText('Submit each required document here.');

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_pending_vendor_cannot_access_any_reservation_request_endpoint(): void
    {
        [$vendorId, $staffId] = $this->createVendor('Pending');
        $stallId = $this->createStall($staffId, 'C-05');

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.create'))
            ->assertRedirect(route('vendor.reservations.activation-required'));

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.availability', [
                'start_date' => '2050-01-10',
                'end_date' => '2051-01-10',
            ]))
            ->assertRedirect(route('vendor.reservations.activation-required'));

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.show', 999))
            ->assertRedirect(route('vendor.reservations.activation-required'));

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$stallId],
            ]))
            ->assertRedirect(route('vendor.reservations.activation-required'));

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_missing_or_unverified_documents_block_submission(): void
    {
        [$missingDocumentVendorId, $missingDocumentStaffId] = $this->createVendor();
        DB::table('vendor_document')
            ->where('vendor_id', $missingDocumentVendorId)
            ->where('document_type', 'Cedula')
            ->delete();
        $missingDocumentStallId = $this->createStall($missingDocumentStaffId, 'D-01');

        $this->asEmailVendor($missingDocumentVendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$missingDocumentStallId]]))
            ->assertSessionHasErrors('vendor');

        [$unverifiedVendorId, $unverifiedStaffId] = $this->createVendor();
        DB::table('vendor_document')
            ->where('vendor_id', $unverifiedVendorId)
            ->where('document_type', 'Business Permit')
            ->update(['verification_status' => 'Pending']);
        $unverifiedStallId = $this->createStall($unverifiedStaffId, 'D-02');

        $this->asEmailVendor($unverifiedVendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$unverifiedStallId]]))
            ->assertSessionHasErrors('vendor');

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_more_than_two_and_duplicate_stalls_are_rejected(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $stallIds = [
            $this->createStall($staffId, 'E-01'),
            $this->createStall($staffId, 'E-02'),
            $this->createStall($staffId, 'E-03'),
        ];

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => $stallIds]))
            ->assertSessionHasErrors('stall_ids');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$stallIds[0], $stallIds[0]]]))
            ->assertSessionHasErrors('stall_ids.1');

        $this->assertSame(0, DB::table('reservation_requests')->count());
    }

    public function test_overlapping_reservations_and_pending_requests_make_stalls_unavailable(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $reservedStallId = $this->createStall($staffId, 'F-01');
        $requestedStallId = $this->createStall($staffId, 'F-02');
        $dates = $this->defaultRentalDates();

        $this->createReservation($vendorId, $staffId, $reservedStallId, 'Confirmed');
        $this->createVendorRequest($vendorId, $requestedStallId, 'Pending');

        $availability = $this->asEmailVendor($vendorId)
            ->getJson(route('vendor.reservations.availability', [
                'start_date' => $dates['start_date'],
                'end_date' => $dates['end_date'],
            ]))
            ->assertOk();

        $availableIds = array_column($availability->json('stalls'), 'stall_id');
        $this->assertNotContains($reservedStallId, $availableIds);
        $this->assertNotContains($requestedStallId, $availableIds);

        foreach ([$reservedStallId, $requestedStallId] as $stallId) {
            $this->asEmailVendor($vendorId)
                ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$stallId]]))
                ->assertSessionHasErrors('stall_ids');
        }

        $this->assertSame(1, DB::table('reservation_requests')->count());
    }

    public function test_archived_maintenance_and_unpriced_stalls_are_not_returned_or_accepted(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $availableId = $this->createStall($staffId, 'G-01');
        $archivedId = $this->createStall($staffId, 'G-02', archived: true);
        $maintenanceId = $this->createStall($staffId, 'G-03', status: 'Under Maintenance');
        $unpricedId = $this->createStall($staffId, 'G-04', price: 0);

        $this->asEmailVendor($vendorId)
            ->getJson(route('vendor.reservations.availability', [
                'start_date' => '2050-01-10',
                'end_date' => '2051-01-10',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'stalls')
            ->assertJsonPath('stalls.0.stall_id', $availableId)
            ->assertJsonMissingPath('stalls.0.staff_id');

        foreach ([$archivedId, $maintenanceId, $unpricedId] as $stallId) {
            $this->asEmailVendor($vendorId)
                ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$stallId]]))
                ->assertSessionHasErrors();
        }
    }

    public function test_vendor_history_is_scoped_and_details_are_read_only(): void
    {
        [$vendorId, $originalCoordinatorId] = $this->createVendor();
        [$otherVendorId] = $this->createVendor();
        $replacementStaffId = $this->createStaff();
        $stallId = $this->createStall($originalCoordinatorId, 'H-01');
        $requestId = $this->createVendorRequest($vendorId, $stallId, 'Pending');
        DB::table('reservation_requests')
            ->where('request_id', $requestId)
            ->update(['staff_id' => $originalCoordinatorId]);
        DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->where('stall_id', $stallId)
            ->update(['responsible_staff_id' => $replacementStaffId]);
        DB::table('stall')
            ->where('stall_id', $stallId)
            ->update(['staff_id' => $replacementStaffId]);
        DB::table('market_staff')
            ->where('staff_id', $originalCoordinatorId)
            ->update(['status' => 'Inactive']);

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.index'))
            ->assertOk()
            ->assertSeeText("#{$requestId}")
            ->assertDontSeeText('#'.($requestId + 1));

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.show', $requestId))
            ->assertOk()
            ->assertSeeText('Pending')
            ->assertSeeText('Original request coordinator')
            ->assertSeeText('Market Staff 1')
            ->assertSeeText('Current responsible Market Staff')
            ->assertSeeText('Market Staff 3')
            ->assertDontSee('name="request_status"', false);

        $this->asEmailVendor($otherVendorId)
            ->get(route('vendor.reservations.show', $requestId))
            ->assertNotFound();

        $this->asEmailVendor($vendorId)
            ->put('/my-reservation-requests/'.$requestId, ['request_status' => 'Approved'])
            ->assertMethodNotAllowed();
        $this->asEmailVendor($vendorId)
            ->post('/my-reservation-requests/'.$requestId.'/approve')
            ->assertNotFound();

        $this->assertSame('Pending', DB::table('reservation_requests')->where('request_id', $requestId)->value('request_status'));
    }

    public function test_vendor_cannot_exceed_two_distinct_stalls_after_one_pending_two_stall_request(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $firstStall = $this->createStall($staffId, 'I-01');
        $secondStall = $this->createStall($staffId, 'I-02');
        $thirdStall = $this->createStall($staffId, 'I-03');
        $requestId = $this->createVendorRequest($vendorId, $firstStall, 'Pending');
        $this->addStallToVendorRequest($requestId, $secondStall);

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$thirdStall]]))
            ->assertSessionHasErrors('stall_ids');
    }

    public function test_request_page_displays_the_vendors_current_global_stall_commitment_count(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $firstStall = $this->createStall($staffId, 'J-01');
        $secondStall = $this->createStall($staffId, 'J-02');
        $this->createVendorRequest($vendorId, $firstStall, 'Pending');

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.create'))
            ->assertOk()
            ->assertSeeText('Your current stall commitments: 1 of 2 distinct stalls.')
            ->assertSee('data-current-commitments="1"', false)
            ->assertSee('data-commitment-limit="2"', false);

        $this->createVendorRequest($vendorId, $secondStall, 'Pending');

        $this->asEmailVendor($vendorId)
            ->get(route('vendor.reservations.create'))
            ->assertOk()
            ->assertSeeText('Your current stall commitments: 2 of 2 distinct stalls.')
            ->assertSeeText('cannot add another distinct stall');
    }

    public function test_approved_requests_without_converted_reservations_consume_the_global_stall_limit(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $firstStall = $this->createStall($staffId, 'K-01');
        $secondStall = $this->createStall($staffId, 'K-02');
        $thirdStall = $this->createStall($staffId, 'K-03');
        $requestId = $this->createVendorRequest($vendorId, $firstStall, 'Approved');
        $this->addStallToVendorRequest($requestId, $secondStall);

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$thirdStall]]))
            ->assertSessionHasErrors('stall_ids');
    }

    public function test_current_confirmed_and_finalized_rentals_consume_the_global_stall_limit(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $firstStall = $this->createStall($staffId, 'L-01');
        $secondStall = $this->createStall($staffId, 'L-02');
        $thirdStall = $this->createStall($staffId, 'L-03');
        $this->createReservation($vendorId, $staffId, $firstStall, 'Confirmed');
        $this->createReservation(
            $vendorId,
            $staffId,
            $secondStall,
            'Completed',
            'Finalized'
        );

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$thirdStall]]))
            ->assertSessionHasErrors('stall_ids');
    }

    public function test_one_existing_qualifying_stall_allows_one_additional_stall(): void
    {
        Mail::fake();
        [$vendorId, $staffId] = $this->createVendor();
        $existingStall = $this->createStall($staffId, 'M-01');
        $additionalStall = $this->createStall($staffId, 'M-02');
        $this->createVendorRequest($vendorId, $existingStall, 'Pending');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$additionalStall]]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHasNoErrors();

        $this->assertCount(
            2,
            app(\App\Services\ReservationAvailability::class)
                ->vendorCommittedStallIds($vendorId)
        );
    }

    public function test_one_existing_qualifying_stall_cannot_add_two_more_stalls(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $existingStall = $this->createStall($staffId, 'N-01');
        $firstAdditionalStall = $this->createStall($staffId, 'N-02');
        $secondAdditionalStall = $this->createStall($staffId, 'N-03');
        $this->createVendorRequest($vendorId, $existingStall, 'Pending');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$firstAdditionalStall, $secondAdditionalStall],
            ]))
            ->assertSessionHasErrors('stall_ids');
    }

    public function test_rejected_requests_do_not_consume_the_global_stall_allowance(): void
    {
        Mail::fake();
        [$vendorId, $staffId] = $this->createVendor();
        $this->createVendorRequest($vendorId, $this->createStall($staffId, 'O-01'), 'Rejected');
        $this->createVendorRequest($vendorId, $this->createStall($staffId, 'O-02'), 'Rejected');
        $firstStall = $this->createStall($staffId, 'O-03');
        $secondStall = $this->createStall($staffId, 'O-04');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$firstStall, $secondStall],
            ]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHasNoErrors();
    }

    public function test_cancelled_reservation_for_an_approved_request_does_not_consume_the_global_allowance(): void
    {
        Mail::fake();
        [$vendorId, $staffId] = $this->createVendor();
        $cancelledStall = $this->createStall($staffId, 'P-01');
        $requestId = $this->createVendorRequest($vendorId, $cancelledStall, 'Approved');
        $reservationId = $this->createReservation(
            $vendorId,
            $staffId,
            $cancelledStall,
            'Cancelled'
        );
        DB::table('reservation_requests')
            ->where('request_id', $requestId)
            ->update(['reservation_id' => $reservationId]);
        $firstStall = $this->createStall($staffId, 'P-02');
        $secondStall = $this->createStall($staffId, 'P-03');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$firstStall, $secondStall],
            ]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHasNoErrors();
    }

    public function test_approved_request_and_its_reservation_count_the_same_stall_once(): void
    {
        Mail::fake();
        [$vendorId, $staffId] = $this->createVendor();
        $existingStall = $this->createStall($staffId, 'Q-01');
        $requestId = $this->createVendorRequest($vendorId, $existingStall, 'Approved');
        $reservationId = $this->createReservation(
            $vendorId,
            $staffId,
            $existingStall,
            'Confirmed'
        );
        DB::table('reservation_requests')
            ->where('request_id', $requestId)
            ->update(['reservation_id' => $reservationId]);
        $additionalStall = $this->createStall($staffId, 'Q-02');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$additionalStall],
            ]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHasNoErrors();

        $this->assertCount(
            2,
            app(\App\Services\ReservationAvailability::class)
                ->vendorCommittedStallIds($vendorId)
        );
    }

    public function test_direct_http_submission_cannot_bypass_the_global_stall_limit(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $this->createVendorRequest($vendorId, $this->createStall($staffId, 'R-01'), 'Pending');
        $this->createVendorRequest($vendorId, $this->createStall($staffId, 'R-02'), 'Pending');
        $thirdStall = $this->createStall($staffId, 'R-03');

        $this->asEmailVendor($vendorId)
            ->post('/my-reservation-requests', $this->validPayload(['stall_ids' => [$thirdStall]]))
            ->assertSessionHasErrors('stall_ids');

        $this->assertSame(2, DB::table('reservation_requests')
            ->where('vendor_id', $vendorId)
            ->count());
    }

    public function test_one_vendors_stall_limit_does_not_affect_another_vendor(): void
    {
        Mail::fake();
        [$limitedVendorId, $staffId] = $this->createVendor();
        [$otherVendorId] = $this->createVendor();
        $this->createVendorRequest($limitedVendorId, $this->createStall($staffId, 'S-01'), 'Pending');
        $this->createVendorRequest($limitedVendorId, $this->createStall($staffId, 'S-02'), 'Pending');
        $otherVendorStallOne = $this->createStall($staffId, 'S-03');
        $otherVendorStallTwo = $this->createStall($staffId, 'S-04');

        $this->asEmailVendor($otherVendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload([
                'stall_ids' => [$otherVendorStallOne, $otherVendorStallTwo],
            ]))
            ->assertRedirect(route('vendor.reservations.index'))
            ->assertSessionHasNoErrors();
    }

    public function test_failed_limit_validation_does_not_change_rental_payment_history(): void
    {
        [$vendorId, $staffId] = $this->createVendor();
        $firstStall = $this->createStall($staffId, 'T-01');
        $secondStall = $this->createStall($staffId, 'T-02');
        $reservationId = $this->createReservation($vendorId, $staffId, $firstStall, 'Confirmed');
        $this->createReservation($vendorId, $staffId, $secondStall, 'Confirmed');
        DB::table('payment')->insert([
            'reservation_id' => $reservationId,
            'amount' => 425.50,
        ]);
        $thirdStall = $this->createStall($staffId, 'T-03');

        $this->asEmailVendor($vendorId)
            ->post(route('vendor.reservations.store'), $this->validPayload(['stall_ids' => [$thirdStall]]))
            ->assertSessionHasErrors('stall_ids');

        $this->assertSame(1, DB::table('payment')->count());
        $this->assertEquals(
            425.50,
            (float) DB::table('payment')->where('reservation_id', $reservationId)->value('amount')
        );
    }

    private function createVendor(
        string $status = 'Active',
        bool $activated = true,
        bool $withAccount = true,
        bool $assignStaff = true,
        ?int $staffId = null
    ): array {
        $staffId = $assignStaff
            ? ($staffId ?? $this->createStaff())
            : null;
        $number = DB::table('vendor')->count() + 1;
        $vendorId = (int) DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => 'Test',
            'last_name' => 'Vendor '.$number,
            'business_name' => 'Test Business '.$number,
            'contact_number' => '0917'.str_pad((string) $number, 7, '0', STR_PAD_LEFT),
            'email' => "vendor-{$number}@example.test",
            'address' => 'Calapan City',
            'status' => $status,
            'access_code' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($withAccount) {
            DB::table('vendor_accounts')->insert([
                'vendor_id' => $vendorId,
                'email' => "account-{$number}@example.test",
                'password_hash' => 'not-used-in-this-feature-test',
                'email_verified_at' => $activated ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (self::REQUIRED_DOCUMENTS as $documentType) {
            $this->createDocument($vendorId, $documentType);
        }

        return [$vendorId, $staffId];
    }

    private function createAdministrator(string $username, bool $active = true): int
    {
        return (int) DB::table('administrator')->insertGetId([
            'first_name' => 'Test',
            'last_name' => 'Administrator',
            'username' => $username,
            'password_hash' => 'not-used-in-this-feature-test',
            'is_active' => $active,
        ]);
    }

    private function createStaff(string $status = 'Active'): int
    {
        return (int) DB::table('market_staff')->insertGetId([
            'first_name' => 'Market',
            'last_name' => 'Staff '.(DB::table('market_staff')->count() + 1),
            'status' => $status,
            'username' => 'staff-'.(DB::table('market_staff')->count() + 1),
            'must_change_password' => false,
            'created_at' => now(),
        ]);
    }

    private function createDocument(int $vendorId, string $documentType): void
    {
        $filePath = 'vendor-documents/'.$vendorId.'/'.sha1($documentType).'.pdf';
        Storage::disk('local')->put($filePath, '%PDF-test');

        DB::table('vendor_document')->insert([
            'vendor_id' => $vendorId,
            'document_type' => $documentType,
            'quantity_required' => 1,
            'quantity_submitted' => 1,
            'document_status' => 'Complete',
            'submission_date' => now()->toDateString(),
            'file_path' => $filePath,
            'original_filename' => $documentType.'.pdf',
            'verification_status' => 'Verified',
            'verified_at' => now(),
        ]);
    }

    private function createStall(
        int $staffId,
        string $number,
        float $price = 1000,
        string $status = 'Available',
        bool $archived = false,
        int $blockNumber = 1
    ): int {
        $sequence = DB::table('stall')->count() + 1;

        return (int) DB::table('stall')->insertGetId([
            'staff_id' => $staffId,
            'stall_number' => $number,
            'map_id' => sprintf('GF-BLOCK-%02d-STALL-%02d', $blockNumber, $sequence),
            'stall_type' => 'Retail',
            'stall_location' => 'Ground Floor',
            'stall_status' => $status,
            'is_archived' => $archived,
            'rental_price' => $price,
        ]);
    }

    private function createReservation(
        int $vendorId,
        int $staffId,
        int $stallId,
        string $status,
        ?string $contractFinalizationStatus = null
    ): int {
        $dates = $this->defaultRentalDates();
        $reservationId = (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendorId,
            'staff_id' => $staffId,
            'admin_id' => null,
            'reservation_date' => $dates['reservation_date'],
            'start_date' => $dates['start_date'],
            'end_date' => $dates['end_date'],
            'rental_months' => 2,
            'total_amount' => 1000,
            'reservation_status' => $status,
            'contract_finalization_status' => $contractFinalizationStatus,
        ]);

        DB::table('reservation_stall')->insert([
            'reservation_id' => $reservationId,
            'stall_id' => $stallId,
            'start_date' => $dates['start_date'],
            'end_date' => $dates['end_date'],
            'rental_months' => 2,
            'rental_amount' => 1000,
        ]);

        return $reservationId;
    }

    private function createVendorRequest(
        int $vendorId,
        int $stallId,
        string $status
    ): int {
        $dates = $this->defaultRentalDates();
        $requestId = (int) DB::table('reservation_requests')->insertGetId([
            'staff_id' => null,
            'request_source' => 'vendor',
            'vendor_id' => $vendorId,
            'reservation_date' => $dates['reservation_date'],
            'start_date' => $dates['start_date'],
            'end_date' => $dates['end_date'],
            'request_status' => $status,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'start_date' => $dates['start_date'],
            'end_date' => $dates['end_date'],
            'rental_months' => 2,
            'rental_amount' => 2000,
        ]);

        return $requestId;
    }

    private function addStallToVendorRequest(int $requestId, int $stallId): void
    {
        $dates = $this->defaultRentalDates();

        DB::table('reservation_request_stall')->insert([
            'request_id' => $requestId,
            'stall_id' => $stallId,
            'responsible_staff_id' => DB::table('stall')
                ->where('stall_id', $stallId)
                ->value('staff_id'),
            'start_date' => $dates['start_date'],
            'end_date' => $dates['end_date'],
            'rental_months' => 2,
            'monthly_rental_rate' => 1000,
            'rental_amount' => 2000,
        ]);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_replace($this->defaultRentalDates(), [
            'stall_ids' => [],
            'requested_remarks' => 'Test request',
            'terms_accepted' => '1',
        ], $overrides);
    }

    private function defaultRentalDates(): array
    {
        $reservationDate = now()->toDateString();
        $startDate = now()->addDay()->toDateString();

        return [
            'reservation_date' => $reservationDate,
            'start_date' => $startDate,
            'end_date' => CarbonImmutable::createFromFormat(
                '!Y-m-d',
                $startDate,
                config('app.timezone')
            )->addMonthsNoOverflow(12)->toDateString(),
        ];
    }

    private function asEmailVendor(int $vendorId): static
    {
        return $this->withSession([
            'vendor_id' => $vendorId,
            'vendor_auth_method' => 'email',
        ]);
    }
}
