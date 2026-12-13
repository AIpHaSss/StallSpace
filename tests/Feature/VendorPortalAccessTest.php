<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureVendor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VendorPortalAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->string('status');
            $table->string('access_code')->nullable();
        });

        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->integer('vendor_id')->primary();
            $table->string('email')->unique();
            $table->string('password_hash')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });

        Route::middleware(['web', EnsureVendor::class])
            ->get('/__test/vendor-portal-access', fn () => response('portal access granted'));
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('vendor_accounts');
        Schema::dropIfExists('vendor');

        parent::tearDown();
    }

    public function test_static_access_code_route_does_not_authenticate(): void
    {
        DB::table('vendor')->insert([
            'vendor_id' => 1,
            'status' => 'Active',
            'access_code' => '670972',
        ]);

        $this->post(route('vendor.verify.submit'), ['access_code' => '670972'])
            ->assertRedirect(route('vendor.login'))
            ->assertSessionMissing('vendor_id');
    }

    public function test_legacy_access_code_session_is_rejected(): void
    {
        $this->addVendor(1, 'Active', true);

        $this->withSession([
            'vendor_id' => 1,
            'vendor_auth_method' => 'access_code',
        ])->get('/__test/vendor-portal-access')
            ->assertRedirect(route('vendor.login'))
            ->assertSessionMissing('vendor_id');
    }

    public function test_pending_vendor_can_access_onboarding_without_verified_documents(): void
    {
        $this->addVendor(1, 'Pending', true);

        $this->withSession([
            'vendor_id' => 1,
            'vendor_auth_method' => 'email',
        ])->get('/__test/vendor-portal-access')
            ->assertOk()
            ->assertSeeText('portal access granted');
    }

    public function test_inactive_vendor_session_is_rejected(): void
    {
        $this->addVendor(1, 'Inactive', true);

        $this->withSession([
            'vendor_id' => 1,
            'vendor_auth_method' => 'email',
        ])->get('/__test/vendor-portal-access')
            ->assertRedirect(route('vendor.login'))
            ->assertSessionMissing('vendor_id');
    }

    private function addVendor(int $vendorId, string $status, bool $verified): void
    {
        DB::table('vendor')->insert([
            'vendor_id' => $vendorId,
            'status' => $status,
        ]);

        DB::table('vendor_accounts')->insert([
            'vendor_id' => $vendorId,
            'email' => "vendor-{$vendorId}@example.test",
            'password_hash' => null,
            'email_verified_at' => $verified ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
