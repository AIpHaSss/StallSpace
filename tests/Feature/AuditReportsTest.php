<?php

namespace Tests\Feature;

use App\Http\Controllers\VendorPortalController;
use App\Models\AuditLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditReportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table) {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username')->unique();
            $table->string('password_hash');
        });

        Schema::create('vendor', function (Blueprint $table) {
            $table->increments('vendor_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('access_code')->unique();
            $table->string('status');
        });

        Schema::create('vendor_accounts', function (Blueprint $table) {
            $table->integer('vendor_id')->primary();
            $table->string('email')->unique();
            $table->string('password_hash');
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_activation_challenges', function (Blueprint $table) {
            $table->bigIncrements('challenge_id');
            $table->integer('vendor_id');
            $table->string('purpose', 20)->default('activation');
            $table->string('code_hash');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_document', function (Blueprint $table) {
            $table->increments('document_id');
            $table->integer('vendor_id');
        });

        Schema::create('reservation', function (Blueprint $table) {
            $table->increments('reservation_id');
            $table->integer('vendor_id');
            $table->string('reservation_status');
            $table->date('start_date');
            $table->date('end_date');
        });

        Schema::create('reservation_requests', function (Blueprint $table) {
            $table->increments('request_id');
            $table->integer('vendor_id');
            $table->string('request_source');
            $table->string('request_status');
        });

        $migration = require base_path(
            'database/migrations/2026_12_02_011700_create_audit_logs_table.php'
        );
        $migration->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('reservation_requests');
        Schema::dropIfExists('reservation');
        Schema::dropIfExists('vendor_document');
        Schema::dropIfExists('vendor_activation_challenges');
        Schema::dropIfExists('vendor_accounts');
        Schema::dropIfExists('vendor');
        Schema::dropIfExists('administrator');

        parent::tearDown();
    }

    public function test_admin_login_and_logout_are_audited_without_credentials(): void
    {
        $adminId = DB::table('administrator')->insertGetId([
            'first_name' => 'Ari',
            'last_name' => 'Admin',
            'username' => 'ari',
            'password_hash' => Hash::make('private-password'),
        ]);

        $this->post(route('admin.login.submit'), [
            'login_id' => 'ADM-0001',
            'password' => 'private-password',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => $adminId,
            'actor_name' => 'Ari Admin',
            'action' => 'login',
            'module' => 'Authentication',
        ]);

        $this->post(route('admin.logout'))
            ->assertRedirect(route('admin.login'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'admin',
            'actor_id' => $adminId,
            'actor_name' => 'Ari Admin',
            'action' => 'logout',
            'module' => 'Authentication',
        ]);

        $this->assertStringNotContainsString(
            'private-password',
            DB::table('audit_logs')->value('description')
        );
    }

    public function test_vendor_otp_login_and_logout_are_audited_without_the_code(): void
    {
        $vendorId = DB::table('vendor')->insertGetId([
            'first_name' => 'Vera',
            'last_name' => 'Vendor',
            'access_code' => '123456',
            'status' => 'Active',
        ]);
        DB::table('vendor_accounts')->insert([
            'vendor_id' => $vendorId,
            'email' => 'vera@example.test',
            'password_hash' => 'legacy-hash',
            'email_verified_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('vendor_activation_challenges')->insert([
            'vendor_id' => $vendorId,
            'purpose' => 'login',
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(15),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post(route('vendor.login.verify'), [
            'email' => 'vera@example.test',
            'code' => '123456',
        ])->assertRedirect(route('vendor.dashboard'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'vendor',
            'actor_id' => $vendorId,
            'actor_name' => 'Vera Vendor',
            'action' => 'vendor_account_login',
            'module' => 'Vendor Portal',
        ]);

        $request = Request::create('/my-stalls');
        $request->setLaravelSession($this->app['session']->driver());
        $request->session()->put('vendor_id', $vendorId);

        app(VendorPortalController::class)->dashboard($request);

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'vendor',
            'actor_id' => $vendorId,
            'action' => 'portal_accessed',
            'module' => 'Vendor Portal',
        ]);

        $this->post(route('vendor.logout'))
            ->assertRedirect(route('welcome'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_type' => 'vendor',
            'actor_id' => $vendorId,
            'actor_name' => 'Vera Vendor',
            'action' => 'logout',
            'module' => 'Vendor Portal',
        ]);

        $this->assertStringNotContainsString(
            '123456',
            DB::table('audit_logs')->value('description')
        );
    }

    public function test_audit_write_failure_does_not_interrupt_admin_authentication(): void
    {
        $adminId = DB::table('administrator')->insertGetId([
            'first_name' => 'Ari',
            'last_name' => 'Admin',
            'username' => 'ari',
            'password_hash' => Hash::make('private-password'),
        ]);

        Schema::drop('audit_logs');

        $this->post(route('admin.login.submit'), [
            'login_id' => 'ADM-0001',
            'password' => 'private-password',
        ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('admin_id', $adminId);

        $this->post(route('admin.logout'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_id');

        $this->assertFalse(Schema::hasTable('audit_logs'));
    }

    public function test_reports_are_admin_only_filterable_and_exported_as_read_only_csv(): void
    {
        $adminId = DB::table('administrator')->insertGetId([
            'first_name' => 'Ari',
            'last_name' => 'Admin',
            'username' => 'ari',
            'password_hash' => 'not-used',
        ]);

        AuditLog::create([
            'actor_type' => 'vendor',
            'actor_id' => 12,
            'actor_name' => 'Vera Vendor',
            'action' => 'portal_accessed',
            'module' => 'Vendor Portal',
            'description' => 'Vendor accessed the portal dashboard.',
            'affected_record_id' => '12',
            'ip_address' => '127.0.0.1',
            'created_at' => now(),
        ]);

        AuditLog::create([
            'actor_type' => 'admin',
            'actor_id' => $adminId,
            'actor_name' => 'Ari Admin',
            'action' => 'payment_recorded',
            'module' => 'Payments',
            'description' => 'Recorded a payment for a reservation.',
            'affected_record_id' => '20',
            'ip_address' => '127.0.0.1',
            'created_at' => now(),
        ]);

        $this->get(route('admin.audit-reports.index'))
            ->assertRedirect(route('admin.login'));

        $auditReport = $this->withSession(['admin_id' => $adminId])
            ->get(route('admin.audit-reports.index', [
                'actor' => 'vendor',
                'module' => 'Vendor Portal',
                'action' => 'portal_accessed',
                'q' => 'Vera Vendor',
                'date_from' => now()->toDateString(),
                'date_to' => now()->toDateString(),
            ]))
            ->assertOk()
            ->assertSeeText('Vera Vendor')
            ->assertDontSeeText('Ari Admin')
            ->assertDontSeeText('payment_recorded');

        $this->assertMatchesRegularExpression(
            '/<details class="portal-nav-group"[^>]*\bopen\b[^>]*>/',
            $auditReport->getContent()
        );

        $csvResponse = $this->withSession(['admin_id' => $adminId])
            ->get(route('admin.audit-reports.export', ['actor' => 'vendor']));

        $csvResponse->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $csvResponse->streamedContent();
        $this->assertStringContainsString('Vera Vendor', $csv);
        $this->assertStringNotContainsString('Ari Admin', $csv);

        $this->post(route('admin.audit-reports.index'))
            ->assertMethodNotAllowed();
    }
}
