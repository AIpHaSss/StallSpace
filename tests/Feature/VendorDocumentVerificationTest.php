<?php

namespace Tests\Feature;

use App\Models\Vendor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VendorDocumentVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['vendor_documents.required' => ['Business Permit']]);
        Storage::fake('local');

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('business_name');
            $table->string('status');
            $table->string('access_code')->unique();
            $table->timestamps();
        });

        Schema::create('vendor_document', function (Blueprint $table) {
            $table->increments('document_id');
            $table->integer('vendor_id');
            $table->string('document_type');
            $table->integer('quantity_required')->default(1);
            $table->integer('quantity_submitted')->default(1);
            $table->string('document_status')->default('Complete');
            $table->string('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('verification_status');
            $table->text('verification_remarks')->nullable();
            $table->date('submission_date')->nullable();
            $table->dateTime('verified_at')->nullable();
        });

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Test',
            'last_name' => 'Admin',
        ]);

        DB::table('vendor')->insert([
            'vendor_id' => 17,
            'first_name' => 'Test',
            'last_name' => 'Vendor',
            'business_name' => 'Test Business',
            'status' => 'Pending',
            'access_code' => '123456',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Storage::disk('local')->put('vendor-documents/17/business-permit.pdf', '%PDF-test');
        DB::table('vendor_document')->insert([
            'document_id' => 1,
            'vendor_id' => 17,
            'document_type' => 'Business Permit',
            'quantity_required' => 1,
            'quantity_submitted' => 1,
            'document_status' => 'Complete',
            'file_path' => 'vendor-documents/17/business-permit.pdf',
            'verification_status' => 'Pending',
            'submission_date' => now()->toDateString(),
        ]);

        $auditMigration = require database_path(
            'migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $auditMigration->up();

        $notificationMigration = require database_path(
            'migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $notificationMigration->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('vendor_document');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_admin_can_reject_a_document_with_remarks(): void
    {
        $response = $this->withSession(['admin_id' => 1])
            ->from('/admin/vendors/17/edit')
            ->patch(route('admin.documents.verification', 1), [
                'verification_document_id' => 1,
                'verification_status' => 'Rejected',
                'verification_remarks' => 'The submitted image is unreadable.',
            ]);

        $response->assertRedirect('/admin/vendors/17/edit')
            ->assertSessionHas(
                'success',
                'Document verification status updated. Vendor remains Pending until all required documents are verified.'
            );

        $this->assertDatabaseHas('vendor_document', [
            'document_id' => 1,
            'verification_status' => 'Rejected',
            'verification_remarks' => 'The submitted image is unreadable.',
            'verified_at' => null,
        ]);

        $notification = Vendor::query()
            ->findOrFail(17)
            ->notifications()
            ->sole();

        $this->assertSame('vendor.document.rejected', $notification->data['event_type']);
        $this->assertStringContainsString(
            'The submitted image is unreadable.',
            $notification->data['message']
        );
    }

    public function test_rejection_without_remarks_returns_a_document_specific_validation_error(): void
    {
        $response = $this->withSession(['admin_id' => 1])
            ->from('/admin/vendors/17/edit')
            ->patch(route('admin.documents.verification', 1), [
                'verification_document_id' => 1,
                'verification_status' => 'Rejected',
                'verification_remarks' => '',
            ]);

        $response->assertRedirectBackWithErrors(
            'verification_remarks',
            null,
            'verification-1'
        );
    }
}
