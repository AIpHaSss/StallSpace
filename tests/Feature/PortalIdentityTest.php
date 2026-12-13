<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class PortalIdentityTest extends TestCase
{
    public function test_shared_portal_welcome_banner_renders_personalized_content_and_optional_details(): void
    {
        $html = Blade::render(
            '<x-portal-welcome-banner workspace="VENDOR WORKSPACE" :name="$name" description="Review your market account and reservations." mark="V"><x-slot:meta>Fresh Market Goods · Vendor VEN-00041</x-slot:meta><x-slot:aside><span>Assigned Market Staff</span></x-slot:aside></x-portal-welcome-banner>',
            ['name' => 'Ralph Real']
        );

        $this->assertStringContainsString('VENDOR WORKSPACE', $html);
        $this->assertStringContainsString('Welcome, Ralph Real', $html);
        $this->assertStringContainsString('Review your market account and reservations.', $html);
        $this->assertStringContainsString('Fresh Market Goods · Vendor VEN-00041', $html);
        $this->assertStringContainsString('Assigned Market Staff', $html);
        $this->assertStringContainsString('portal-welcome__mark', $html);
        $this->assertNotSame(
            '',
            Blade::compileString(file_get_contents(resource_path('views/vendor/dashboard.blade.php')))
        );
    }

    public function test_vendor_guest_pages_identify_the_vendor_portal(): void
    {
        foreach ([
            route('welcome'),
            route('vendor.login'),
            route('vendor.login.code'),
            route('vendor.register'),
        ] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSeeText('StallSpace Vendor Portal')
                ->assertDontSeeText('Market Administrator Portal')
                ->assertDontSeeText('Market Staff Portal')
                ->assertDontSeeText('Super Admin Portal');
        }
    }

    public function test_administrator_and_market_staff_guest_pages_show_their_own_portal_identity(): void
    {
        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSeeText('Market Administrator Portal')
            ->assertSeeText('Market Administrator Sign In')
            ->assertDontSeeText('Vendor Portal')
            ->assertDontSeeText('Market Staff Portal')
            ->assertDontSeeText('Super Admin Portal');

        $this->get(route('market-staff.login'))
            ->assertOk()
            ->assertSeeText('Market Staff Portal')
            ->assertSeeText('Market Staff Sign In')
            ->assertDontSeeText('Market Administrator Portal')
            ->assertDontSeeText('Vendor Portal')
            ->assertDontSeeText('Super Admin Portal');
    }

    public function test_super_admin_login_identifies_its_own_portal(): void
    {
        $this->get(route('super-admin.login'))
            ->assertOk()
            ->assertSeeText('Super Admin Portal')
            ->assertSeeText('Super Admin sign in')
            ->assertDontSeeText('Market Administrator Portal')
            ->assertDontSeeText('Market Staff Portal')
            ->assertDontSeeText('Vendor Portal');
    }
}
