<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminVendorDocumentReportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Manila']);
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Asia/Manila'));
        config(['vendor_documents.required' => ['Business Permit']]);
        Storage::fake('local');

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
        });

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name');
            $table->string('last_name');
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->unsignedInteger('staff_id')->nullable();
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('business_name')->nullable();
            $table->string('business_type')->nullable();
            $table->string('status')->default('Pending');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->unsignedInteger('vendor_id')->primary();
            $table->string('email');
            $table->string('password_hash');
            $table->timestamp('email_verified_at')->nullable();
        });

        Schema::create('vendor_document', function (Blueprint $table): void {
            $table->increments('document_id');
            $table->unsignedInteger('vendor_id');
            $table->string('document_type');
            $table->string('document_status')->nullable();
            $table->string('verification_status')->default('Pending');
            $table->date('submission_date')->nullable();
            $table->string('file_path')->nullable();
        });

        Schema::create('vendor_self_registration_requests', function (Blueprint $table): void {
            $table->increments('request_id');
            $table->string('status')->default('Pending');
            $table->timestamp('submitted_at')->nullable();
        });

        Schema::create('vendor_approval_requests', function (Blueprint $table): void {
            $table->increments('request_id');
            $table->string('request_type');
            $table->string('status')->default('Pending');
            $table->timestamp('submitted_at')->nullable();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->bigIncrements('audit_id');
            $table->string('actor_type');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('action');
            $table->string('module');
            $table->text('description');
            $table->string('affected_record_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('reservation', function (Blueprint $table): void {
            $table->increments('reservation_id');
            $table->unsignedInteger('vendor_id')->nullable();
            $table->string('reservation_status');
        });

        Schema::create('stall', function (Blueprint $table): void {
            $table->increments('stall_id');
            $table->string('stall_number');
        });

        Schema::create('reservation_stall', function (Blueprint $table): void {
            $table->unsignedInteger('reservation_id');
            $table->unsignedInteger('stall_id');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('rental_months')->nullable();
            $table->decimal('monthly_rental_rate', 12, 2)->nullable();
            $table->decimal('rental_amount', 12, 2)->nullable();
        });

        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Report',
            'last_name' => 'Administrator',
        ]);
        DB::table('market_staff')->insert([
            'staff_id' => 7,
            'first_name' => 'Assigned',
            'last_name' => 'Staff',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        foreach ([
            'reservation_stall',
            'stall',
            'reservation',
            'audit_logs',
            'vendor_approval_requests',
            'vendor_self_registration_requests',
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

    public function test_vendor_and_document_metrics_separate_period_activity_from_current_snapshots(): void
    {
        Storage::disk('local')->put('verified/business-permit.pdf', 'test');
        $verifiedVendor = $this->createVendor(
            'Verified',
            'Vendor',
            'Active',
            'Verified Goods',
            '2026-12-10 09:00:00',
            7
        );
        $pendingVendor = $this->createVendor(
            'Pending',
            'Vendor',
            'Pending',
            'Pending Goods',
            '2026-11-30 09:00:00'
        );
        $verifiedDocument = $this->createDocument(
            $verifiedVendor,
            'Verified',
            '2026-12-11',
            'verified/business-permit.pdf'
        );
        $this->createDocument($pendingVendor, 'Pending', '2026-12-12');

        DB::table('vendor_self_registration_requests')->insert([
            ['status' => 'Pending', 'submitted_at' => '2026-12-10 10:00:00'],
            ['status' => 'Rejected', 'submitted_at' => '2026-12-11 10:00:00'],
        ]);
        DB::table('vendor_approval_requests')->insert([
            ['request_type' => 'registration', 'status' => 'Approved', 'submitted_at' => '2026-12-12 10:00:00'],
            ['request_type' => 'document', 'status' => 'Pending', 'submitted_at' => '2026-12-12 10:00:00'],
        ]);
        DB::table('audit_logs')->insert([
            'actor_type' => 'market_staff',
            'actor_id' => 7,
            'actor_name' => 'Assigned Staff',
            'action' => 'document_verification_updated',
            'module' => 'Documents',
            'description' => 'Set document verification status to Verified.',
            'affected_record_id' => (string) $verifiedDocument,
            'created_at' => '2026-12-13 12:00:00',
        ]);

        $this->adminSession()
            ->get($this->reportUrl([
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary): bool =>
                $summary['metrics']['total_vendors'] === 2
                && $summary['metrics']['new_vendors'] === 1
                && $summary['metrics']['active_vendors'] === 1
                && $summary['metrics']['pending_vendors'] === 1
                && $summary['metrics']['documents_total'] === 2
                && $summary['metrics']['documents_verified'] === 1
                && $summary['metrics']['documents_pending'] === 1
                && $summary['metrics']['vendors_missing_required_documents'] === 1
                && $summary['metrics']['documents_reviewed'] === 1
                && $summary['metrics']['approved_review_events'] === 1
                && $summary['reviewers'][0]['name'] === 'Assigned Staff'
                && $summary['trends']['rows'][9]['vendor_records_created'] === 1
                && $summary['registration_requests']['self_registration'][0]['total'] === 1
            )
            ->assertSeeText('Average review time')
            ->assertSeeText('Business Permit')
            ->assertSeeText('Current unreviewed backlog')
            ->assertSeeText('Vendor records created in period');
    }

    public function test_vendor_directory_search_filters_sort_pagination_and_print_are_available(): void
    {
        $staffVendor = $this->createVendor(
            'Searchable',
            'Vendor',
            'Active',
            'North Goods',
            '2026-12-10 09:00:00',
            7
        );
        $this->createVendor(
            'Other',
            'Vendor',
            'Inactive',
            'South Goods',
            '2026-12-11 09:00:00'
        );
        $this->createDocument($staffVendor, 'Rejected', '2026-12-12');

        $this->adminSession()
            ->get($this->reportUrl([
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
                'search' => 'North Goods',
                'vendor_status' => 'Active',
                'document_status' => 'Rejected',
                'staff_id' => 7,
                'sort' => 'business_name',
                'direction' => 'asc',
            ]))
            ->assertOk()
            ->assertSeeText('Searchable Vendor')
            ->assertSeeText('North Goods')
            ->assertSeeText('Print report')
            ->assertSeeText('1 results')
            ->assertDontSeeText('vendor@example.test');

        $this->adminSession()
            ->get($this->reportUrl([
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
                'sort' => 'business_name',
                'direction' => 'asc',
            ]))
            ->assertOk()
            ->assertViewHas('vendors', fn ($vendors): bool =>
                $vendors->first()['business_name'] === 'North Goods'
            );

        for ($number = 1; $number <= 26; $number++) {
            $this->createVendor(
                'Page',
                (string) $number,
                'Active',
                'Page Goods '.$number,
                '2026-12-14 09:00:00'
            );
        }

        $this->adminSession()
            ->get($this->reportUrl([
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
                'vendor_page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('vendors', fn ($vendors): bool =>
                $vendors->total() === 28
                && $vendors->currentPage() === 2
                && $vendors->count() === 3
                && str_contains($vendors->url(2), 'vendor_page=2')
                && str_contains($vendors->url(2), 'category=vendors-documents')
            )
            ->assertSeeText('Page 26');
    }

    public function test_empty_report_states_explain_that_no_matching_records_were_found(): void
    {
        $this->adminSession()
            ->get($this->reportUrl())
            ->assertOk()
            ->assertSeeText('No vendor records are available.')
            ->assertSeeText('No document submissions are recorded.')
            ->assertSeeText('No vendor records match this reporting period and filters.');
    }

    public function test_csv_export_uses_filters_and_neutralizes_formula_cells(): void
    {
        $this->createVendor(
            'Formula',
            'Vendor',
            'Active',
            '=HYPERLINK("https://example.test","open")',
            '2026-12-10 09:00:00'
        );

        $response = $this->adminSession()
            ->get(route('admin.reports.vendors-documents.export', [
                'category' => 'vendors-documents',
                'period' => 'custom',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
                'vendor_status' => 'Active',
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Vendors & Documents report', $csv);
        $this->assertStringContainsString('Reporting period', $csv);
        $this->assertStringContainsString('Account status: Active', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('vendor@example.test', $csv);
        $this->assertStringNotContainsString('verified/business-permit.pdf', $csv);
    }

    public function test_custom_date_validation_and_admin_authorization_are_enforced(): void
    {
        $this->adminSession()
            ->get($this->reportUrl([
                'period' => 'custom',
                'date_from' => '2026-12-31',
                'date_to' => '2026-12-01',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('date_to');

        $this->withSession(['admin_id' => null])
            ->get($this->reportUrl())
            ->assertRedirect(route('admin.login'));

        $this->withSession(['admin_id' => null, 'staff_id' => 7])
            ->get($this->reportUrl())
            ->assertRedirect(route('admin.login'));
    }

    private function reportUrl(array $filters = []): string
    {
        return route('admin.reports.index', array_merge([
            'category' => 'vendors-documents',
            'period' => 'monthly',
            'date' => '2026-12-15',
        ], $filters));
    }

    private function adminSession(): static
    {
        return $this->withSession(['admin_id' => 1]);
    }

    private function createVendor(
        string $firstName,
        string $lastName,
        string $status,
        string $businessName,
        string $createdAt,
        ?int $staffId = null
    ): int {
        return (int) DB::table('vendor')->insertGetId([
            'staff_id' => $staffId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'business_name' => $businessName,
            'business_type' => 'Retail',
            'status' => $status,
            'created_at' => $createdAt,
        ]);
    }

    private function createDocument(
        int $vendorId,
        string $status,
        string $submissionDate,
        ?string $filePath = null
    ): int {
        return (int) DB::table('vendor_document')->insertGetId([
            'vendor_id' => $vendorId,
            'document_type' => 'Business Permit',
            'document_status' => 'Complete',
            'verification_status' => $status,
            'submission_date' => $submissionDate,
            'file_path' => $filePath,
        ]);
    }
}
