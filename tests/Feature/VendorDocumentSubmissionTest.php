<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class VendorDocumentSubmissionTest extends TestCase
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
            $table->boolean('activation_required')->default(false);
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
            $table->integer('quantity_required')->nullable()->default(1);
            $table->integer('quantity_submitted')->nullable()->default(1);
            $table->string('document_status', 30)->nullable();
            $table->date('submission_date')->nullable();
            $table->string('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('verification_status', 30)->default('Pending');
            $table->text('verification_remarks')->nullable();
            $table->dateTime('verified_at')->nullable();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->string('reservation_status');
            $table->string('contract_finalization_status')->nullable();
            $table->timestamp('requirements_submitted_at')->nullable();
            $table->timestamp('contract_finalized_at')->nullable();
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

        $auditMigration = require database_path(
            'migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditMigration->up();

        $notificationMigration = require database_path(
            'migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationMigration->up();

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Morgan',
            'last_name' => 'Administrator',
            'username' => 'market-admin',
            'password_hash' => Hash::make('test-admin-password'),
            'is_active' => true,
        ]);

        DB::table('market_staff')->insert([
            'staff_id' => 1,
            'first_name' => 'Sam',
            'last_name' => 'Staff',
            'status' => 'Active',
        ]);
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory('vendor-documents');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('rental_contract_requirements');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('vendor_document');
        Schema::dropIfExists('vendor_accounts');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('market_staff');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_activated_pending_vendor_can_upload_a_required_document(): void
    {
        $vendor = $this->createVendor();

        $this->asVendor($vendor)
            ->from(route('vendor.documents.index'))
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertRedirect(route('vendor.documents.index'))
            ->assertSessionHas('success');

        $document = VendorDocument::query()->firstOrFail();
        $this->assertSame($vendor->vendor_id, $document->vendor_id);
        $this->assertSame('Business Permit', $document->document_type);
        $this->assertSame('Complete', $document->document_status);
        $this->assertSame(1, $document->quantity_required);
        $this->assertSame(1, $document->quantity_submitted);
        $this->assertSame('Pending', $document->verification_status);
        $this->assertNull($document->verification_remarks);
        $this->assertNull($document->verified_at);
        $this->assertSame('business-permit.pdf', $document->original_filename);
        $this->assertStringStartsWith(
            'vendor-documents/'.$vendor->vendor_id.'/',
            $document->file_path
        );
        $this->assertNotSame('business-permit.pdf', basename($document->file_path));
        Storage::disk('local')->assertExists($document->file_path);
        $this->assertSame('Pending', $vendor->fresh()->status);

        $documentsPage = $this->asVendor($vendor)
            ->get(route('vendor.documents.index'))
            ->assertOk()
            ->assertSeeText('0 of 4 required documents verified')
            ->assertSeeText('Business Permit')
            ->assertSeeText('Submitted')
            ->assertSeeText('Pending Verification')
            ->assertSeeText('business-permit.pdf')
            ->assertSee(route('vendor.documents.file', $document), false);
        $this->assertSame(
            1,
            substr_count($documentsPage->getContent(), 'class="vendor-document-name"')
        );
        $documentsPage->assertDontSeeText('No documents submitted yet');
    }

    public function test_vendor_with_no_documents_sees_empty_state_and_all_required_upload_types(): void
    {
        $vendor = $this->createVendor();
        $otherVendor = $this->createVendor();
        $this->createDocument($otherVendor, 'Business Permit');

        $response = $this->asVendor($vendor)
            ->get(route('vendor.documents.index'))
            ->assertOk()
            ->assertSeeText('0 of 4 required documents verified')
            ->assertSeeText('No documents submitted yet')
            ->assertSeeText('Your uploaded documents will appear here. Start by submitting your first required document.')
            ->assertSeeText('Upload Document')
            ->assertSee('viewBox="0 0 24 24"', false)
            ->assertSee('value="Business Permit"', false)
            ->assertSee('value="Barangay Clearance"', false)
            ->assertSee('value="Valid Government ID"', false)
            ->assertSee('value="Cedula"', false)
            ->assertDontSee('class="vendor-documents-table"', false);

        $this->assertSame(0, substr_count($response->getContent(), 'class="vendor-document-name"'));
    }

    public function test_vendor_document_submission_notifies_all_active_administrators_only(): void
    {
        $secondActiveAdminId = $this->createAdministrator('active-document-admin');
        $inactiveAdminId = $this->createAdministrator('inactive-document-admin', false);
        $vendor = $this->createVendor();

        $this->asVendor($vendor)
            ->post(route('vendor.documents.store'), $this->uploadData([
                'document_type' => 'Business Permit',
            ]))
            ->assertRedirect();

        $document = VendorDocument::query()->firstOrFail();

        foreach ([1, $secondActiveAdminId] as $adminId) {
            $notification = Administrator::query()
                ->findOrFail($adminId)
                ->notifications()
                ->sole();

            $this->assertSame('vendor.document.submitted', $notification->data['event_type']);
            $this->assertSame('vendor_document', $notification->data['related_record_type']);
            $this->assertSame((int) $document->document_id, $notification->data['related_record_id']);
            $this->assertStringContainsString('Test Vendor', $notification->data['message']);
            $this->assertStringContainsString('Business Permit', $notification->data['message']);
            $this->assertSame([
                'route' => 'admin.vendors.edit',
                'parameters' => ['vendor' => (int) $vendor->vendor_id],
            ], $notification->data['destination']);
        }

        $this->assertSame(
            0,
            Administrator::query()->findOrFail($inactiveAdminId)->notifications()->count()
        );
        $this->assertSame(2, DB::table('notifications')->count());
    }

    public function test_active_activated_vendor_can_upload_when_the_document_is_available(): void
    {
        $vendor = $this->createVendor('Active');

        $this->asVendor($vendor)
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertRedirect();

        $this->assertDatabaseHas('vendor_document', [
            'vendor_id' => $vendor->vendor_id,
            'document_type' => 'Business Permit',
            'verification_status' => 'Pending',
        ]);
        $this->assertSame('Active', $vendor->fresh()->status);
    }

    public function test_upload_rejects_unlisted_types_mismatched_mime_extensions_and_oversized_files(): void
    {
        $vendor = $this->createVendor();

        $this->asVendor($vendor)
            ->from(route('vendor.documents.index'))
            ->post(route('vendor.documents.store'), $this->uploadData([
                'document_type' => 'Other',
            ]))
            ->assertSessionHasErrors('document_type');

        $this->asVendor($vendor)
            ->from(route('vendor.documents.index'))
            ->post(route('vendor.documents.store'), $this->uploadData([
                'document_file' => UploadedFile::fake()->create(
                    'permit.exe',
                    100,
                    'application/pdf'
                ),
            ]))
            ->assertSessionHasErrors('document_file');

        $this->asVendor($vendor)
            ->from(route('vendor.documents.index'))
            ->post(route('vendor.documents.store'), $this->uploadData([
                'document_file' => UploadedFile::fake()->create(
                    'permit.pdf',
                    100,
                    'image/jpeg'
                ),
            ]))
            ->assertSessionHasErrors('document_file');

        $this->asVendor($vendor)
            ->from(route('vendor.documents.index'))
            ->post(route('vendor.documents.store'), $this->uploadData([
                'document_file' => UploadedFile::fake()->create(
                    'large.pdf',
                    5121,
                    'application/pdf'
                ),
            ]))
            ->assertSessionHasErrors('document_file');

        $this->assertDatabaseCount('vendor_document', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('vendor-documents'));
    }

    public function test_upload_validation_returns_to_the_page_with_the_modal_open(): void
    {
        $vendor = $this->createVendor();

        $this->asVendor($vendor)
            ->from(route('vendor.documents.index'))
            ->followingRedirects()
            ->post(route('vendor.documents.store'), $this->uploadData([
                'document_file' => UploadedFile::fake()->create(
                    'invalid.exe',
                    100,
                    'application/octet-stream'
                ),
            ]))
            ->assertOk()
            ->assertSee('data-open-on-load="true"', false)
            ->assertSeeText('We could not submit that document.');
    }

    public function test_pending_and_verified_latest_documents_cannot_be_submitted_again(): void
    {
        $pendingVendor = $this->createVendor();

        $this->asVendor($pendingVendor)
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertRedirect();

        $this->asVendor($pendingVendor)
            ->from(route('vendor.documents.index'))
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertSessionHasErrors('document_type');

        $verifiedVendor = $this->createVendor();
        $verifiedDocument = $this->createDocument(
            $verifiedVendor,
            'Business Permit',
            verificationStatus: 'Verified'
        );

        $this->asVendor($verifiedVendor)
            ->from(route('vendor.documents.index'))
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertSessionHasErrors('document_type');

        $this->assertDatabaseCount('vendor_document', 2);
        $this->assertSame(
            1,
            count(Storage::disk('local')->files('vendor-documents/'.$pendingVendor->vendor_id))
        );
        $this->assertSame('Verified', $verifiedDocument->fresh()->verification_status);
    }

    public function test_rejected_document_resubmission_creates_a_new_row_and_preserves_history(): void
    {
        $vendor = $this->createVendor();
        $oldPath = 'vendor-documents/'.$vendor->vendor_id.'/rejected-old.pdf';
        Storage::disk('local')->put($oldPath, '%PDF-old');
        $rejectedDocument = $this->createDocument(
            $vendor,
            'Business Permit',
            verificationStatus: 'Rejected',
            remarks: 'The permit copy is incomplete.',
            filePath: $oldPath,
            quantityRequired: 2,
            quantitySubmitted: 1
        );

        $this->asVendor($vendor)
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertRedirect();

        $this->assertDatabaseCount('vendor_document', 2);
        $this->assertSame('Rejected', $rejectedDocument->fresh()->verification_status);
        $this->assertSame('The permit copy is incomplete.', $rejectedDocument->fresh()->verification_remarks);
        $this->assertSame(2, $rejectedDocument->fresh()->quantity_required);
        $this->assertSame(1, $rejectedDocument->fresh()->quantity_submitted);
        Storage::disk('local')->assertExists($oldPath);

        $latest = VendorDocument::query()
            ->where('vendor_id', $vendor->vendor_id)
            ->orderByDesc('document_id')
            ->firstOrFail();
        $this->assertSame('Pending', $latest->verification_status);
        $this->assertSame(1, $latest->quantity_required);
        $this->assertSame(1, $latest->quantity_submitted);
        $this->assertSame('Complete', $latest->document_status);
        $this->assertNotSame($oldPath, $latest->file_path);
        Storage::disk('local')->assertExists($latest->file_path);
    }

    public function test_resubmission_refreshes_only_matching_unfinalized_reservation_requirement_links(): void
    {
        $vendor = $this->createVendor();
        $otherVendor = $this->createVendor();
        $rejectedDocument = $this->createDocument(
            $vendor,
            'Business Permit',
            verificationStatus: 'Rejected'
        );
        $otherTypeDocument = $this->createDocument(
            $vendor,
            'Cedula',
            verificationStatus: 'Rejected'
        );
        $otherVendorDocument = $this->createDocument(
            $otherVendor,
            'Business Permit',
            verificationStatus: 'Rejected'
        );

        $activeReservationId = $this->createReservation(
            $vendor,
            'Confirmed',
            requirementsSubmittedAt: '2026-01-03 08:15:00'
        );
        $secondActiveReservationId = $this->createReservation($vendor, 'Confirmed');
        $unlinkedReservationId = $this->createReservation($vendor, 'Confirmed');
        $finalizedReservationId = $this->createReservation(
            $vendor,
            'Confirmed',
            \App\Models\Reservation::CONTRACT_FINALIZED,
            finalizedAt: '2026-02-01 12:00:00'
        );
        $finalizedTimestampReservationId = $this->createReservation(
            $vendor,
            'Confirmed',
            \App\Models\Reservation::CONTRACT_UNDER_VERIFICATION,
            finalizedAt: '2026-02-02 12:00:00'
        );
        $otherVendorReservationId = $this->createReservation($otherVendor, 'Confirmed');

        $activeRequirementId = $this->createRequirement(
            $activeReservationId,
            'Business Permit',
            $rejectedDocument->document_id,
            [
                'status' => 'Completed',
                'remarks' => 'Physical permit checked.',
                'verified_by_type' => 'admin',
                'verified_by_id' => 1,
                'verified_by_name' => 'Market Administrator',
                'verified_at' => '2026-01-10 09:30:00',
            ]
        );
        $secondActiveRequirementId = $this->createRequirement(
            $secondActiveReservationId,
            'Business Permit',
            $rejectedDocument->document_id,
            ['remarks' => 'Awaiting physical review.']
        );
        $unlinkedRequirementId = $this->createRequirement(
            $unlinkedReservationId,
            'Business Permit',
            null
        );
        $this->createRequirement(
            $activeReservationId,
            'Cedula',
            $otherTypeDocument->document_id
        );
        $finalizedRequirementId = $this->createRequirement(
            $finalizedReservationId,
            'Business Permit',
            $rejectedDocument->document_id
        );
        $finalizedTimestampRequirementId = $this->createRequirement(
            $finalizedTimestampReservationId,
            'Business Permit',
            $rejectedDocument->document_id
        );
        $otherVendorRequirementId = $this->createRequirement(
            $otherVendorReservationId,
            'Business Permit',
            $otherVendorDocument->document_id
        );
        $requirementCount = DB::table('rental_contract_requirements')->count();
        $documentCount = DB::table('vendor_document')->count();

        $this->asVendor($vendor)
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertRedirect();

        $latestDocumentId = (int) DB::table('vendor_document')
            ->where('vendor_id', $vendor->vendor_id)
            ->where('document_type', 'Business Permit')
            ->orderByDesc('document_id')
            ->value('document_id');

        $this->assertNotSame((int) $rejectedDocument->document_id, $latestDocumentId);
        $this->assertSame(
            (int) $latestDocumentId,
            (int) DB::table('rental_contract_requirements')
                ->where('id', $activeRequirementId)
                ->value('vendor_document_id')
        );
        $this->assertSame(
            (int) $latestDocumentId,
            (int) DB::table('rental_contract_requirements')
                ->where('id', $secondActiveRequirementId)
                ->value('vendor_document_id')
        );
        $this->assertSame(
            (int) $latestDocumentId,
            (int) DB::table('rental_contract_requirements')
                ->where('id', $unlinkedRequirementId)
                ->value('vendor_document_id')
        );
        $this->assertSame(
            (int) $rejectedDocument->document_id,
            (int) DB::table('rental_contract_requirements')
                ->where('id', $finalizedRequirementId)
                ->value('vendor_document_id')
        );
        $this->assertSame(
            (int) $rejectedDocument->document_id,
            (int) DB::table('rental_contract_requirements')
                ->where('id', $finalizedTimestampRequirementId)
                ->value('vendor_document_id')
        );
        $this->assertSame(
            (int) $otherVendorDocument->document_id,
            (int) DB::table('rental_contract_requirements')
                ->where('id', $otherVendorRequirementId)
                ->value('vendor_document_id')
        );
        $this->assertSame(
            (int) $otherTypeDocument->document_id,
            (int) DB::table('rental_contract_requirements')
                ->where('reservation_id', $activeReservationId)
                ->where('requirement_type', 'Cedula')
                ->value('vendor_document_id')
        );
        $this->assertSame(
            $requirementCount,
            DB::table('rental_contract_requirements')->count()
        );
        $this->assertSame($documentCount + 1, DB::table('vendor_document')->count());
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $activeRequirementId,
            'status' => 'Completed',
            'remarks' => 'Physical permit checked.',
            'verified_by_type' => 'admin',
            'verified_by_id' => 1,
            'verified_by_name' => 'Market Administrator',
            'verified_at' => '2026-01-10 09:30:00',
        ]);
        $this->assertDatabaseHas('rental_contract_requirements', [
            'id' => $secondActiveRequirementId,
            'status' => 'Pending',
            'remarks' => 'Awaiting physical review.',
            'verified_by_type' => null,
            'verified_by_id' => null,
            'verified_by_name' => null,
            'verified_at' => null,
        ]);
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $activeReservationId,
            'requirements_submitted_at' => '2026-01-03 08:15:00',
        ]);
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $finalizedReservationId,
            'contract_finalization_status' => \App\Models\Reservation::CONTRACT_FINALIZED,
            'contract_finalized_at' => '2026-02-01 12:00:00',
        ]);
        $this->assertDatabaseHas('reservation', [
            'reservation_id' => $finalizedTimestampReservationId,
            'contract_finalization_status' => \App\Models\Reservation::CONTRACT_UNDER_VERIFICATION,
            'contract_finalized_at' => '2026-02-02 12:00:00',
        ]);
        $this->assertSame('Rejected', $rejectedDocument->fresh()->verification_status);
        $this->assertDatabaseHas('vendor_document', [
            'document_id' => $latestDocumentId,
            'vendor_id' => $vendor->vendor_id,
            'document_type' => 'Business Permit',
            'verification_status' => 'Pending',
        ]);
    }

    public function test_vendor_reservation_eligibility_uses_required_document_types_not_reservation_count(): void
    {
        $vendor = $this->createVendor('Active');
        $reservationIds = [
            $this->createReservation($vendor, 'Confirmed'),
            $this->createReservation($vendor, 'Confirmed'),
        ];

        foreach ($reservationIds as $reservationId) {
            foreach (self::REQUIRED_DOCUMENTS as $documentType) {
                $this->createRequirement($reservationId, $documentType, null);
            }
        }

        $this->assertSame(8, DB::table('rental_contract_requirements')->count());
        $this->assertSame(
            self::REQUIRED_DOCUMENTS,
            $vendor->fresh()->missingRequiredDocuments()
        );
        $this->assertFalse($vendor->fresh()->hasVerifiedRequiredDocuments());

        foreach (self::REQUIRED_DOCUMENTS as $documentType) {
            $this->createDocument(
                $vendor,
                $documentType,
                verificationStatus: 'Verified'
            );
        }

        $this->assertSame([], $vendor->fresh()->missingRequiredDocuments());
        $this->assertTrue($vendor->fresh()->hasVerifiedRequiredDocuments());
        $this->assertSame(8, DB::table('rental_contract_requirements')->count());
    }

    public function test_documents_page_shows_verified_progress_and_distinct_document_states(): void
    {
        $vendor = $this->createVendor();
        $verified = $this->createDocument(
            $vendor,
            'Business Permit',
            verificationStatus: 'Verified',
            quantityRequired: 3,
            quantitySubmitted: 1
        );
        $this->createDocument($vendor, 'Barangay Clearance');
        $this->createDocument(
            $vendor,
            'Valid Government ID',
            verificationStatus: 'Rejected',
            remarks: 'The image is unreadable.'
        );
        $response = $this->asVendor($vendor)
            ->get(route('vendor.documents.index'))
            ->assertOk()
            ->assertSeeText('1 of 4 required documents verified')
            ->assertSeeText('Required vendor documents are shared across your reservations.')
            ->assertSeeText('Submitted Documents')
            ->assertSeeText('Upload Document')
            ->assertSeeText('Submit Document')
            ->assertSee('aria-valuenow="1"', false)
            ->assertSee('aria-valuemax="4"', false)
            ->assertSeeText('Pending Verification')
            ->assertSeeText('Verified')
            ->assertSeeText('Rejected')
            ->assertSeeText('The image is unreadable.')
            ->assertSeeText('Resubmit')
            ->assertSeeText('JPG, JPEG, PNG, or PDF · maximum 5 MB')
            ->assertSee('value="Valid Government ID"', false)
            ->assertSee('value="Business Permit"', false)
            ->assertSee('value="Barangay Clearance"', false)
            ->assertSee('value="Cedula"', false)
            ->assertDontSee('<span class="vendor-document-name">Cedula</span>', false)
            ->assertDontSeeText('Quantity submitted')
            ->assertDontSee('name="quantity_submitted"', false);

        $this->assertSame(
            3,
            substr_count($response->getContent(), 'class="vendor-document-name"')
        );
        $this->assertSame(3, $verified->quantity_required);
        $this->assertSame(1, $verified->quantity_submitted);
    }

    public function test_verified_document_with_missing_file_is_not_counted_as_complete_or_replaceable(): void
    {
        config(['vendor_documents.required' => ['Business Permit']]);
        $vendor = $this->createVendor();
        $document = $this->createDocument(
            $vendor,
            'Business Permit',
            verificationStatus: 'Verified'
        );
        Storage::disk('local')->delete($document->file_path);

        $this->asVendor($vendor)
            ->get(route('vendor.documents.index'))
            ->assertOk()
            ->assertSeeText('0 of 1 required documents verified')
            ->assertSeeText('Verified')
            ->assertSeeText('File unavailable')
            ->assertSeeText('The verified file is unavailable. Contact the Market Administrator.')
            ->assertSeeText('There are no documents available to upload or resubmit right now.');
    }

    public function test_one_verified_file_satisfies_a_required_document_regardless_of_legacy_quantity_values(): void
    {
        config(['vendor_documents.required' => ['Business Permit']]);
        $vendor = $this->createVendor();
        $document = $this->createDocument(
            $vendor,
            'Business Permit',
            quantityRequired: 2,
            quantitySubmitted: 1
        );

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.documents.verification', $document->document_id), [
                'verification_status' => 'Verified',
            ])
            ->assertRedirect();

        $this->assertSame('Active', $vendor->fresh()->status);
        $this->assertSame(2, $document->fresh()->quantity_required);
        $this->assertSame(1, $document->fresh()->quantity_submitted);
        Storage::disk('local')->assertExists($document->file_path);
    }

    public function test_upload_requires_an_activated_email_account_and_blocks_legacy_and_inactive_vendors(): void
    {
        $this->from(route('vendor.documents.index'))
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertRedirect(route('vendor.login'));

        $legacyVendor = $this->createVendor('Active', activated: false);
        $this->withSession([
            'vendor_id' => $legacyVendor->vendor_id,
            'vendor_auth_method' => 'access_code',
        ])
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertRedirect(route('vendor.login'));

        $inactiveVendor = $this->createVendor('Inactive');
        $this->withSession([
            'vendor_id' => $inactiveVendor->vendor_id,
            'vendor_auth_method' => 'email',
        ])
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertRedirect(route('vendor.login'));

        $this->assertDatabaseCount('vendor_document', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('vendor-documents'));
    }

    public function test_vendor_cannot_view_another_vendors_document_file(): void
    {
        $owner = $this->createVendor('Active');
        $otherVendor = $this->createVendor('Active');
        $path = 'vendor-documents/'.$otherVendor->vendor_id.'/private.pdf';
        Storage::disk('local')->put($path, '%PDF-private');
        $document = $this->createDocument(
            $otherVendor,
            'Business Permit',
            filePath: $path
        );

        $this->asVendor($owner)
            ->get(route('vendor.documents.file', $document))
            ->assertNotFound();
    }

    public function test_failed_document_persistence_removes_the_uploaded_file(): void
    {
        $vendor = $this->createVendor();
        Schema::table('vendor_document', function (Blueprint $table): void {
            $table->dropColumn('original_filename');
        });

        $this->asVendor($vendor)
            ->post(route('vendor.documents.store'), $this->uploadData())
            ->assertStatus(500);

        $this->assertDatabaseCount('vendor_document', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('vendor-documents'));
    }

    public function test_admin_can_review_vendor_submissions_and_pending_vendor_activates_after_all_four_are_verified(): void
    {
        $vendor = $this->createVendor();
        $documentIds = [];

        foreach (self::REQUIRED_DOCUMENTS as $documentType) {
            $this->asVendor($vendor)
                ->post(route('vendor.documents.store'), $this->uploadData([
                    'document_type' => $documentType,
                    'document_file' => UploadedFile::fake()->create(
                        str_replace(' ', '-', strtolower($documentType)).'.pdf',
                        100,
                        'application/pdf'
                    ),
                ]))
                ->assertRedirect();
            $documentIds[] = (int) DB::table('vendor_document')
                ->where('vendor_id', $vendor->vendor_id)
                ->where('document_type', $documentType)
                ->value('document_id');
        }

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendors.edit', $vendor))
            ->assertOk()
            ->assertSeeText('Business Permit');

        foreach ($documentIds as $documentId) {
            $this->withSession(['admin_id' => 1])
                ->patch(route('admin.documents.verification', $documentId), [
                    'verification_status' => 'Verified',
                ])
                ->assertRedirect();
        }

        $this->assertSame(
            4,
            DB::table('vendor_document')
                ->where('vendor_id', $vendor->vendor_id)
                ->where('quantity_required', 1)
                ->where('quantity_submitted', 1)
                ->count()
        );
        $this->assertSame('Active', $vendor->fresh()->status);
        $this->assertSame(
            4,
            DB::table('vendor_document')
                ->where('vendor_id', $vendor->vendor_id)
                ->where('verification_status', 'Verified')
                ->whereNotNull('verified_at')
                ->count()
        );
    }

    public function test_document_verification_notifies_only_the_owner_and_unchanged_status_is_not_duplicated(): void
    {
        $vendor = $this->createVendor();
        $unrelatedVendor = $this->createVendor();
        $document = $this->createDocument(
            $vendor,
            'Business Permit',
            filePath: 'vendor-documents/'.$vendor->vendor_id.'/business-permit.pdf'
        );

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.documents.verification', $document), [
                'verification_status' => 'Verified',
            ])
            ->assertRedirect();

        $notification = $vendor->notifications()->sole();
        $this->assertSame('vendor.document.verified', $notification->data['event_type']);
        $this->assertSame('vendor_document', $notification->data['related_record_type']);
        $this->assertSame((int) $document->document_id, $notification->data['related_record_id']);
        $this->assertStringContainsString('Business Permit', $notification->data['message']);
        $this->assertSame([
            'route' => 'vendor.documents.index',
            'parameters' => [],
        ], $notification->data['destination']);
        $this->assertSame(0, $unrelatedVendor->notifications()->count());

        $this->asVendor($unrelatedVendor)
            ->get(route('vendor.notifications.index'))
            ->assertOk()
            ->assertDontSeeText('Your Business Permit document was verified.');

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.documents.verification', $document), [
                'verification_status' => 'Verified',
            ])
            ->assertRedirect();

        $this->assertSame(1, $vendor->notifications()->count());
    }

    public function test_document_rejection_notifies_the_owner_with_escaped_remarks(): void
    {
        $vendor = $this->createVendor();
        $unrelatedVendor = $this->createVendor();
        $document = $this->createDocument(
            $vendor,
            'Business Permit',
            filePath: 'vendor-documents/'.$vendor->vendor_id.'/rejected-permit.pdf'
        );
        $remarks = 'Please upload a clearer scan. <script>alert("x")</script>';

        $this->withSession(['admin_id' => 1])
            ->patch(route('admin.documents.verification', $document), [
                'verification_status' => 'Rejected',
                'verification_remarks' => $remarks,
            ])
            ->assertRedirect();

        $notification = $vendor->notifications()->sole();
        $expectedMessage = "Your Business Permit document was rejected. Review remarks: {$remarks}";
        $this->assertSame('vendor.document.rejected', $notification->data['event_type']);
        $this->assertSame($expectedMessage, $notification->data['message']);
        $this->assertSame([
            'route' => 'vendor.documents.index',
            'parameters' => [],
        ], $notification->data['destination']);
        $this->assertSame(0, $unrelatedVendor->notifications()->count());

        $this->asVendor($vendor)
            ->get(route('vendor.notifications.index'))
            ->assertOk()
            ->assertSee(e($expectedMessage), false)
            ->assertDontSee('<script>alert("x")</script>', false);

        $this->asVendor($unrelatedVendor)
            ->get(route('vendor.notifications.index'))
            ->assertOk()
            ->assertDontSeeText('Your Business Permit document was rejected.');
    }

    public function test_document_verification_notification_is_discarded_when_outer_transaction_rolls_back(): void
    {
        $vendor = $this->createVendor();
        $document = $this->createDocument(
            $vendor,
            'Business Permit',
            filePath: 'vendor-documents/'.$vendor->vendor_id.'/rollback-permit.pdf'
        );

        DB::beginTransaction();
        try {
            $this->withSession(['admin_id' => 1])
                ->patch(route('admin.documents.verification', $document), [
                    'verification_status' => 'Verified',
                ])
                ->assertRedirect();

            $this->assertSame(0, $vendor->notifications()->count());
        } finally {
            DB::rollBack();
        }

        $this->assertSame('Pending', $document->fresh()->verification_status);
        $this->assertSame(0, $vendor->notifications()->count());
    }

    public function test_inactive_vendor_stays_inactive_during_review_and_profile_updates(): void
    {
        $vendor = $this->createVendor('Inactive', staffId: 1);
        $documentIds = [];

        foreach (self::REQUIRED_DOCUMENTS as $documentType) {
            $documentIds[] = $this->createDocument(
                $vendor,
                $documentType,
                filePath: 'vendor-documents/'.$vendor->vendor_id.'/'.sha1($documentType).'.pdf'
            )->document_id;
        }

        $this->withSession(['admin_id' => 1])
            ->get(route('admin.vendors.edit', $vendor))
            ->assertOk()
            ->assertSee('name="status"', false)
            ->assertSee('value="Inactive"', false);

        $this->withSession(['admin_id' => 1])
            ->put(route('admin.vendors.update', $vendor), [
                'first_name' => 'Test',
                'middle_name' => '',
                'last_name' => 'Vendor',
                'business_name' => 'Test Business',
                'business_type' => '',
                'contact_number' => '09171234567',
                'email' => '',
                'address' => 'Calapan City',
                'notes' => '',
                'staff_id' => 1,
                'status' => 'Pending',
            ])
            ->assertRedirect(route('admin.vendors.edit', $vendor));

        $this->assertSame('Inactive', $vendor->fresh()->status);

        foreach ($documentIds as $documentId) {
            $this->withSession(['admin_id' => 1])
                ->patch(route('admin.documents.verification', $documentId), [
                    'verification_status' => 'Verified',
                ])
                ->assertRedirect();
            $this->assertSame('Inactive', $vendor->fresh()->status);
        }
    }

    public function test_admin_can_still_upload_other_documents_and_cannot_delete_verified_documents(): void
    {
        $vendor = $this->createVendor();

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.vendors.documents.store', $vendor), [
                'document_type' => 'Other',
                'quantity_required' => 2,
                'quantity_submitted' => 1,
                'submission_date' => now()->toDateString(),
                'document_file' => UploadedFile::fake()->create(
                    'supporting.pdf',
                    100,
                    'application/pdf'
                ),
            ])
            ->assertRedirect();

        $document = VendorDocument::query()->firstOrFail();
        $this->assertSame('Incomplete', $document->document_status);
        $this->assertSame(2, $document->quantity_required);
        Storage::disk('local')->assertExists($document->file_path);

        $document->update([
            'verification_status' => 'Verified',
            'verified_at' => now(),
        ]);

        $this->withSession(['admin_id' => 1])
            ->delete(route('admin.documents.destroy', $document))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('vendor_document', [
            'document_id' => $document->document_id,
            'verification_status' => 'Verified',
        ]);
        Storage::disk('local')->assertExists($document->file_path);
    }

    public function test_failed_document_storage_deletion_retains_the_database_record_and_file(): void
    {
        $vendor = $this->createVendor();
        $document = $this->createDocument($vendor, 'Business Permit');
        $filePath = $document->file_path;
        $disk = Mockery::mock(Storage::disk('local'))->makePartial();
        $disk->shouldReceive('delete')
            ->once()
            ->with($filePath)
            ->andReturn(false);
        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn($disk);

        $this->withSession(['admin_id' => 1])
            ->from(route('admin.vendors.edit', $vendor))
            ->delete(route('admin.documents.destroy', $document))
            ->assertRedirect(route('admin.vendors.edit', $vendor))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('vendor_document', [
            'document_id' => $document->document_id,
            'file_path' => $filePath,
        ]);
        $this->assertTrue(is_file(Storage::disk('local')->path($filePath)));
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'document_deleted',
            'affected_record_id' => (string) $document->document_id,
        ]);
    }

    public function test_database_document_deletion_failure_restores_the_uploaded_file(): void
    {
        $vendor = $this->createVendor();
        $document = $this->createDocument($vendor, 'Business Permit');
        $filePath = $document->file_path;
        $eventName = 'eloquent.deleting: '.VendorDocument::class;
        Event::listen($eventName, static fn (): bool => false);

        try {
            $this->withSession(['admin_id' => 1])
                ->from(route('admin.vendors.edit', $vendor))
                ->delete(route('admin.documents.destroy', $document))
                ->assertRedirect(route('admin.vendors.edit', $vendor))
                ->assertSessionHas('error');
        } finally {
            Event::forget($eventName);
        }

        $this->assertDatabaseHas('vendor_document', [
            'document_id' => $document->document_id,
            'file_path' => $filePath,
        ]);
        $this->assertTrue(is_file(Storage::disk('local')->path($filePath)));
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'document_deleted',
            'affected_record_id' => (string) $document->document_id,
        ]);
        $this->assertSame(
            [],
            glob(dirname(Storage::disk('local')->path($filePath)).DIRECTORY_SEPARATOR.'.deletion-recovery-*')
        );
    }

    public function test_successful_document_deletion_removes_the_file_and_is_audited(): void
    {
        $vendor = $this->createVendor();
        $document = $this->createDocument($vendor, 'Business Permit');
        $filePath = $document->file_path;

        $this->withSession(['admin_id' => 1])
            ->delete(route('admin.documents.destroy', $document))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('vendor_document', [
            'document_id' => $document->document_id,
        ]);
        $this->assertFalse(is_file(Storage::disk('local')->path($filePath)));
        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => 1,
            'action' => 'document_deleted',
            'affected_record_id' => (string) $document->document_id,
        ]);
    }

    public function test_document_deletion_rejects_paths_outside_the_vendor_document_directory(): void
    {
        $vendor = $this->createVendor();
        $document = $this->createDocument($vendor, 'Business Permit');
        $outsidePath = 'outside-vendor-document.pdf';
        Storage::disk('local')->put($outsidePath, 'must remain untouched');
        $document->update([
            'file_path' => 'vendor-documents/'.$vendor->vendor_id.'/../'.$outsidePath,
        ]);

        $this->withSession(['admin_id' => 1])
            ->delete(route('admin.documents.destroy', $document))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('vendor_document', [
            'document_id' => $document->document_id,
            'file_path' => 'vendor-documents/'.$vendor->vendor_id.'/../'.$outsidePath,
        ]);
        $this->assertSame(
            'must remain untouched',
            file_get_contents(Storage::disk('local')->path($outsidePath))
        );
    }

    public function test_pending_vendor_with_all_four_document_types_submitted_by_deadline_waits_for_admin_review(): void
    {
        $createdAt = now()->subDays(15)->startOfDay();
        $vendor = $this->createVendor('Pending', createdAt: $createdAt);
        $submissionDate = $createdAt->copy()->addDays(14)->toDateString();

        foreach (self::REQUIRED_DOCUMENTS as $documentType) {
            $this->createDocument(
                $vendor,
                $documentType,
                verificationStatus: 'Pending',
                submissionDate: $submissionDate,
                filePath: 'vendor-documents/'.$vendor->vendor_id.'/'.sha1($documentType).'.pdf'
            );
        }

        $freshVendor = $vendor->fresh();
        $deadline = $createdAt->copy()->addDays(14);

        $this->assertTrue(
            $freshVendor->hasSubmittedRequiredDocumentsByDeadline($deadline)
        );

        Artisan::call('vendors:deactivate-expired');

        $this->assertSame('Pending', $vendor->fresh()->status);
    }

    public function test_pending_vendor_without_all_document_types_by_deadline_is_deactivated(): void
    {
        $createdAt = now()->subDays(15)->startOfDay();
        $vendor = $this->createVendor('Pending', createdAt: $createdAt);
        $submissionDate = $createdAt->copy()->addDays(14)->toDateString();

        foreach (array_slice(self::REQUIRED_DOCUMENTS, 0, 3) as $documentType) {
            $this->createDocument(
                $vendor,
                $documentType,
                submissionDate: $submissionDate,
                filePath: 'vendor-documents/'.$vendor->vendor_id.'/'.sha1($documentType).'.pdf'
            );
        }

        Artisan::call('vendors:deactivate-expired');

        $this->assertSame('Inactive', $vendor->fresh()->status);
    }

    public function test_late_document_submission_does_not_satisfy_the_original_deadline(): void
    {
        $createdAt = now()->subDays(16)->startOfDay();
        $vendor = $this->createVendor('Pending', createdAt: $createdAt);
        $lateSubmissionDate = $createdAt->copy()->addDays(15)->toDateString();

        foreach (self::REQUIRED_DOCUMENTS as $documentType) {
            $this->createDocument(
                $vendor,
                $documentType,
                submissionDate: $lateSubmissionDate,
                filePath: 'vendor-documents/'.$vendor->vendor_id.'/'.sha1($documentType).'.pdf'
            );
        }

        Artisan::call('vendors:deactivate-expired');

        $this->assertSame('Inactive', $vendor->fresh()->status);
    }

    public function test_latest_document_state_controls_pending_vendor_access(): void
    {
        $vendor = $this->createVendor('Pending', activated: false);
        $this->createDocument(
            $vendor,
            'Business Permit',
            verificationStatus: 'Verified',
            filePath: 'vendor-documents/'.$vendor->vendor_id.'/old-verified.pdf'
        );
        $this->createDocument(
            $vendor,
            'Business Permit',
            verificationStatus: 'Rejected',
            filePath: 'vendor-documents/'.$vendor->vendor_id.'/latest-rejected.pdf'
        );

        $this->withSession([
            'vendor_id' => $vendor->vendor_id,
            'vendor_auth_method' => 'access_code',
        ])
            ->get('/my-stalls')
            ->assertRedirect(route('vendor.login'));

        $this->assertFalse($vendor->fresh()->hasVerifiedRequiredDocuments());
        $this->assertFalse($vendor->fresh()->hasVerifiedRequiredDocument());
    }

    private function createAdministrator(string $username, bool $isActive = true): int
    {
        return (int) DB::table('administrator')->insertGetId([
            'first_name' => 'Additional',
            'last_name' => 'Administrator',
            'username' => $username,
            'password_hash' => Hash::make('test-admin-password'),
            'is_active' => $isActive,
        ]);
    }

    private function createVendor(
        string $status = 'Pending',
        bool $activated = true,
        ?int $staffId = null,
        ?Carbon $createdAt = null
    ): Vendor {
        $vendorId = DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => 'Test',
            'last_name' => 'Vendor',
            'business_name' => 'Test Business',
            'contact_number' => '0917'.str_pad((string) (DB::table('vendor')->count() + 1), 7, '0', STR_PAD_LEFT),
            'email' => 'vendor-'.(DB::table('vendor')->count() + 1).'@example.test',
            'address' => 'Calapan City',
            'status' => $status,
            'access_code' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'created_at' => $createdAt ?? now(),
            'updated_at' => now(),
        ]);

        if ($activated) {
            DB::table('vendor_accounts')->insert([
                'vendor_id' => $vendorId,
                'email' => 'vendor-'.$vendorId.'@example.test',
                'password_hash' => Hash::make('test-vendor-password'),
                'email_verified_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return Vendor::query()->findOrFail($vendorId);
    }

    private function createDocument(
        Vendor $vendor,
        string $documentType,
        string $verificationStatus = 'Pending',
        ?string $remarks = null,
        ?string $filePath = null,
        int $quantityRequired = 1,
        int $quantitySubmitted = 1,
        ?string $submissionDate = null
    ): VendorDocument {
        $filePath ??= 'vendor-documents/'.$vendor->vendor_id.'/'.sha1(uniqid('', true)).'.pdf';
        Storage::disk('local')->put($filePath, '%PDF-test');

        return VendorDocument::query()->create([
            'vendor_id' => $vendor->vendor_id,
            'document_type' => $documentType,
            'quantity_required' => $quantityRequired,
            'quantity_submitted' => $quantitySubmitted,
            'document_status' => $quantitySubmitted >= $quantityRequired
                ? 'Complete'
                : 'Incomplete',
            'submission_date' => $submissionDate ?? now()->toDateString(),
            'file_path' => $filePath,
            'original_filename' => 'submitted.pdf',
            'verification_status' => $verificationStatus,
            'verification_remarks' => $remarks,
            'verified_at' => $verificationStatus === 'Verified' ? now() : null,
        ]);
    }

    private function createReservation(
        Vendor $vendor,
        string $status,
        ?string $contractStatus = null,
        ?string $finalizedAt = null,
        ?string $requirementsSubmittedAt = null
    ): int {
        return (int) DB::table('reservation')->insertGetId([
            'vendor_id' => $vendor->vendor_id,
            'reservation_status' => $status,
            'contract_finalization_status' => $contractStatus,
            'requirements_submitted_at' => $requirementsSubmittedAt,
            'contract_finalized_at' => $finalizedAt,
        ]);
    }

    private function createRequirement(
        int $reservationId,
        string $type,
        ?int $documentId,
        array $overrides = []
    ): int {
        return (int) DB::table('rental_contract_requirements')->insertGetId(array_replace([
            'reservation_id' => $reservationId,
            'vendor_document_id' => $documentId,
            'requirement_type' => $type,
            'status' => 'Pending',
        ], $overrides));
    }

    private function asVendor(Vendor $vendor): static
    {
        return $this->withSession([
            'vendor_id' => $vendor->vendor_id,
            'vendor_auth_method' => 'email',
        ]);
    }

    private function uploadData(array $overrides = []): array
    {
        return array_replace([
            'document_type' => 'Business Permit',
            'document_file' => UploadedFile::fake()->create(
                'business-permit.pdf',
                100,
                'application/pdf'
            ),
        ], $overrides);
    }
}
