<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\SuperAdmin;
use App\Models\Vendor;
use App\Notifications\MarketStaffNotification;
use App\Support\PortalNotificationDestinationResolver;
use App\Support\PortalNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class PortalNotificationAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('administrator', function (Blueprint $table): void {
            $table->increments('admin_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('super_admins', function (Blueprint $table): void {
            $table->increments('super_admin_id');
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
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('vendor', function (Blueprint $table): void {
            $table->increments('vendor_id');
            $table->unsignedInteger('staff_id')->nullable();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('business_name');
            $table->string('status')->default('Active');
            $table->string('access_code')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_accounts', function (Blueprint $table): void {
            $table->unsignedInteger('vendor_id')->primary();
            $table->string('email');
            $table->string('password_hash')->nullable();
            $table->timestamp('email_verified_at')->nullable();
        });

        $migration = require database_path(
            'migrations/2026_12_08_160700_create_notifications_table.php'
        );
        $migration->up();
    }

    protected function tearDown(): void
    {
        foreach ([
            'notifications',
            'vendor_accounts',
            'vendor',
            'market_staff',
            'super_admins',
            'administrator',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_all_four_portal_models_can_own_notifications_with_role_scoped_morph_types(): void
    {
        $recipients = $this->createRecipientsWithMatchingIds();
        $service = app(PortalNotificationService::class);

        foreach ($recipients as $portal => $recipient) {
            $service->send(
                $recipient,
                'phase1.'.$portal,
                'Private '.$portal.' notification',
                'This notification belongs only to '.$portal.'.'
            );

            $stored = $recipient->notifications()->sole();

            $this->assertSame($recipient::class, $stored->notifiable_type);
            $this->assertSame((int) $recipient->getKey(), (int) $stored->notifiable_id);
            $this->assertSame('phase1.'.$portal, $stored->data['event_type']);
        }
    }

    public function test_each_portal_lists_only_its_own_notifications_and_unread_count(): void
    {
        $recipients = $this->createRecipientsWithMatchingIds();
        $service = app(PortalNotificationService::class);

        foreach ($recipients as $portal => $recipient) {
            $service->send(
                $recipient,
                'phase1.'.$portal,
                'Private '.$portal.' notification',
                'Portal-specific message.'
            );
        }

        foreach ($this->portalRoutes() as $portal => $routes) {
            $response = $this->withSession($routes['session'])
                ->get(route($routes['index']))
                ->assertOk()
                ->assertSeeText('Private '.$portal.' notification');
            $html = $response->getContent();

            foreach (array_keys($recipients) as $otherPortal) {
                if ($otherPortal !== $portal) {
                    $response->assertDontSeeText('Private '.$otherPortal.' notification');
                }
            }

            $this->assertSame(1, $response->viewData('unreadNotificationCount'));
            $this->assertStringContainsString('data-notification-widget', $html);
            $this->assertStringContainsString('data-unread-count="1"', $html);
            $this->assertStringContainsString('portal-notification-dropdown-item is-unread', $html);
            $this->assertStringContainsString('portal-notification-category-icon', $html);
            $this->assertStringContainsString('View all notifications', $html);
            $this->assertStringContainsString('href="'.route($routes['index']).'"', $html);
            preg_match(
                '/<span\b(?=[^>]*class="portal-notification-indicator")[^>]*>/',
                $html,
                $indicator
            );
            $this->assertCount(1, $indicator);
            $this->assertDoesNotMatchRegularExpression('/\shidden(?:\s|>)/', $indicator[0]);
            $this->assertSidebarHasNoNotificationsLink($html, $routes['sidebar_labels']);
        }
    }

    public function test_each_portal_can_mark_its_own_notifications_read_without_changing_other_accounts(): void
    {
        $recipients = $this->createRecipientsWithMatchingIds();
        $service = app(PortalNotificationService::class);
        $notificationsByPortal = [];

        foreach ($recipients as $portal => $recipient) {
            foreach ([1, 2] as $index) {
                $service->send(
                    $recipient,
                    'phase1.'.$portal,
                    "Private {$portal} notification {$index}",
                    'Portal-specific message.'
                );
            }

            $notificationsByPortal[$portal] = $recipient->notifications()
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();
        }

        $expectedUnreadCounts = array_fill_keys(array_keys($recipients), 2);

        foreach ($this->portalRoutes() as $portal => $routes) {
            $recipient = $recipients[$portal];
            $firstNotification = $notificationsByPortal[$portal]->first();

            $this->withSession($routes['session'])
                ->postJson(route($routes['read'], $firstNotification->id))
                ->assertOk()
                ->assertExactJson(['ok' => true]);

            $readAt = $recipient->notifications()
                ->whereKey($firstNotification->id)
                ->firstOrFail()
                ->read_at;
            $this->assertNotNull($readAt);
            $expectedUnreadCounts[$portal] = 1;

            foreach ($recipients as $otherPortal => $otherRecipient) {
                $this->assertSame(
                    $expectedUnreadCounts[$otherPortal],
                    $otherRecipient->unreadNotifications()->count()
                );
            }

            $mixedReadResponse = $this->withSession($routes['session'])
                ->get(route($routes['index']))
                ->assertOk()
                ->assertSee('data-unread-count="1"', false)
                ->assertSee('portal-notification-dropdown-item is-read', false)
                ->assertSee('portal-notification-dropdown-item is-unread', false);
            $this->assertDoesNotMatchRegularExpression(
                '/<span\b(?=[^>]*class="portal-notification-indicator")[^>]*\shidden(?:\s|>)/',
                $mixedReadResponse->getContent()
            );

            $this->travel(2)->seconds();
            $this->withSession($routes['session'])
                ->postJson(route($routes['read'], $firstNotification->id))
                ->assertOk()
                ->assertExactJson(['ok' => true]);
            $this->assertSame(
                $readAt->toDateTimeString(),
                $recipient->notifications()
                    ->whereKey($firstNotification->id)
                    ->firstOrFail()
                    ->read_at
                    ->toDateTimeString()
            );

            $this->withSession($routes['session'])
                ->postJson(route($routes['read-all']))
                ->assertOk()
                ->assertExactJson(['ok' => true, 'unread_count' => 0]);

            $this->assertSame(0, $recipient->unreadNotifications()->count());
            $expectedUnreadCounts[$portal] = 0;

            foreach ($recipients as $otherPortal => $otherRecipient) {
                $this->assertSame(
                    $expectedUnreadCounts[$otherPortal],
                    $otherRecipient->unreadNotifications()->count()
                );
            }

            $readResponse = $this->withSession($routes['session'])
                ->get(route($routes['index']))
                ->assertOk()
                ->assertSee('data-unread-count="0"', false)
                ->assertSee('portal-notification-dropdown-item is-read', false)
                ->assertSee('data-notification-indicator', false);
            $this->assertMatchesRegularExpression(
                '/class="portal-notification-indicator"[^>]*\shidden(?:\s|>)/',
                $readResponse->getContent()
            );
        }
    }

    public function test_notification_history_is_paginated_for_all_portals(): void
    {
        $recipients = $this->createRecipientsWithMatchingIds();
        $service = app(PortalNotificationService::class);

        foreach ($recipients as $portal => $recipient) {
            for ($index = 1; $index <= 16; $index++) {
                $this->travel($index)->seconds();
                $service->send(
                    $recipient,
                    'phase1.'.$portal,
                    "Notification {$index}",
                    'Portal-specific message.'
                );
            }
        }

        foreach ($this->portalRoutes() as $portal => $routes) {
            $response = $this->withSession($routes['session'])
                ->get(route($routes['index']))
                ->assertOk();
            $notifications = $response->viewData('notifications');

            $this->assertSame(15, $notifications->perPage());
            $this->assertSame(2, $notifications->lastPage());
            $this->assertCount(15, $notifications->items());
            $recent = app(PortalNotificationService::class)->recent($recipients[$portal]);
            $this->assertCount(5, $recent);
            $this->assertSame('Notification 16', $recent[0]['title']);
        }
    }

    public function test_notification_destinations_require_a_portal_allowlisted_internal_route_and_exact_parameters(): void
    {
        $recipients = $this->createRecipientsWithMatchingIds();
        $resolver = app(PortalNotificationDestinationResolver::class);

        foreach ([
            [$recipients['super-admin'], 'super-admin.administrators.show', ['administrator' => 12]],
            [$recipients['administrator'], 'admin.market-staff.show', ['market_staff' => 12]],
            [$recipients['market-staff'], 'market-staff.stalls.show', ['stallId' => 12]],
            [$recipients['vendor'], 'vendor.reservations.show', ['requestId' => 12]],
            [$recipients['vendor'], 'vendor.account', []],
        ] as [$recipient, $route, $parameters]) {
            $validated = $resolver->forDelivery($recipient, $route, $parameters);

            $this->assertNotNull($validated);
            $this->assertStringStartsWith(
                '/',
                route($validated['route'], $validated['parameters'], false)
            );
        }

        $destination = $resolver->forDelivery(
            $recipients['market-staff'],
            'market-staff.requests.show',
            ['requestId' => '12']
        );

        $this->assertSame([
            'route' => 'market-staff.requests.show',
            'parameters' => ['requestId' => 12],
        ], $destination);

        foreach ([
            [
                $recipients['vendor'],
                'admin.vendor-requests.show',
                ['requestId' => 12],
            ],
            [
                $recipients['vendor'],
                'https://example.invalid/notifications',
                [],
            ],
            [
                $recipients['vendor'],
                'vendor.reservations.show',
                [],
            ],
            [
                $recipients['vendor'],
                'vendor.reservations.show',
                ['requestId' => 12, 'url' => 'https://example.invalid'],
            ],
        ] as [$recipient, $route, $parameters]) {
            try {
                $resolver->forDelivery($recipient, $route, $parameters);
                $this->fail('Invalid notification destination was accepted.');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        app(PortalNotificationService::class)->send(
            $recipients['vendor'],
            'phase1.invalid-destination',
            'Invalid destination',
            'This must not be stored.',
            destinationRoute: 'admin.vendor-requests.show',
            destinationParameters: ['requestId' => 12]
        );
    }

    public function test_after_commit_delivery_is_discarded_when_its_transaction_rolls_back(): void
    {
        $recipients = $this->createRecipientsWithMatchingIds();
        $recipient = $recipients['market-staff'];
        $service = app(PortalNotificationService::class);

        DB::transaction(function () use ($recipient, $service): void {
            $service->sendAfterCommit(
                $recipient,
                'phase1.after-commit',
                'Committed notification',
                'Created after commit.'
            );

            $this->assertSame(0, $recipient->notifications()->count());
        });

        $this->assertSame(1, $recipient->notifications()->count());

        try {
            DB::transaction(function () use ($recipient, $service): void {
                $service->sendAfterCommit(
                    $recipient,
                    'phase1.rollback',
                    'Rolled-back notification',
                    'This must not be created.'
                );

                throw new \RuntimeException('Roll back transaction.');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Roll back transaction.', $exception->getMessage());
        }

        $this->assertSame(1, $recipient->notifications()->count());
    }

    public function test_authenticated_portal_cannot_mark_another_portals_notification_as_read(): void
    {
        $recipients = $this->createRecipientsWithMatchingIds();
        $service = app(PortalNotificationService::class);
        $service->send(
            $recipients['vendor'],
            'phase1.vendor',
            'Vendor-only notification',
            'Private vendor message.'
        );
        $vendorNotification = $recipients['vendor']->notifications()->sole();

        $this->withSession(['admin_id' => 1])
            ->post(route('admin.notifications.read', $vendorNotification->id))
            ->assertNotFound();

        $this->assertNull(
            $recipients['vendor']->notifications()->sole()->read_at
        );
    }

    public function test_notification_routes_require_their_own_portal_sessions(): void
    {
        $this->createRecipientsWithMatchingIds();

        $this->withSession([
            'super_admin_id' => 1,
            'admin_id' => null,
        ])
            ->get(route('admin.notifications.index'))
            ->assertRedirect(route('admin.login'));

        $this->withSession([
            'admin_id' => 1,
            'super_admin_id' => null,
        ])
            ->get(route('super-admin.notifications.index'))
            ->assertRedirect(route('super-admin.login'));

        $this->withSession(['market_staff_id' => 1])
            ->get(route('vendor.notifications.index'))
            ->assertRedirect(route('vendor.login'));
    }

    public function test_existing_market_staff_notification_payloads_remain_readable(): void
    {
        $recipients = $this->createRecipientsWithMatchingIds();
        $staff = $recipients['market-staff'];
        $staff->notify(new MarketStaffNotification(
            eventType: 'vendor_request.registration.approved',
            title: 'Legacy staff notification',
            message: 'This existing payload remains readable.',
            relatedRecordType: 'vendor_approval_request',
            relatedRecordId: 12,
            destinationRoute: 'market-staff.requests.show',
            destinationParameters: ['requestId' => 12],
            displayReference: 'Request #12',
        ));

        $this->withSession(['market_staff_id' => 1])
            ->get(route('market-staff.notifications.index'))
            ->assertOk()
            ->assertSeeText('Legacy staff notification')
            ->assertSee('href="/market-staff/requests/12"', false);
    }

    private function createRecipientsWithMatchingIds(): array
    {
        DB::table('administrator')->insert([
            'admin_id' => 1,
            'first_name' => 'Alex',
            'last_name' => 'Administrator',
            'username' => 'admin',
            'password_hash' => 'not-a-real-password',
            'is_active' => true,
        ]);
        DB::table('super_admins')->insert([
            'super_admin_id' => 1,
            'first_name' => 'Sam',
            'last_name' => 'Super',
            'username' => 'super-admin',
            'password_hash' => 'not-a-real-password',
            'is_active' => true,
        ]);
        DB::table('market_staff')->insert([
            'staff_id' => 1,
            'first_name' => 'Morgan',
            'last_name' => 'Staff',
            'status' => 'Active',
            'created_at' => now(),
        ]);
        DB::table('vendor')->insert([
            'vendor_id' => 1,
            'first_name' => 'Val',
            'last_name' => 'Vendor',
            'business_name' => 'Vendor One',
            'status' => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('vendor_accounts')->insert([
            'vendor_id' => 1,
            'email' => 'vendor@example.test',
            'email_verified_at' => now(),
        ]);

        return [
            'super-admin' => SuperAdmin::query()->findOrFail(1),
            'administrator' => Administrator::query()->findOrFail(1),
            'market-staff' => MarketStaff::query()->findOrFail(1),
            'vendor' => Vendor::query()->findOrFail(1),
        ];
    }

    private function portalRoutes(): array
    {
        return [
            'super-admin' => [
                'session' => ['super_admin_id' => 1],
                'index' => 'super-admin.notifications.index',
                'read' => 'super-admin.notifications.read',
                'read-all' => 'super-admin.notifications.read-all',
                'sidebar_labels' => ['Dashboard', 'Administrator Management'],
            ],
            'administrator' => [
                'session' => ['admin_id' => 1],
                'index' => 'admin.notifications.index',
                'read' => 'admin.notifications.read',
                'read-all' => 'admin.notifications.read-all',
                'sidebar_labels' => ['Dashboard', 'Stall Directory'],
            ],
            'market-staff' => [
                'session' => ['market_staff_id' => 1],
                'index' => 'market-staff.notifications.index',
                'read' => 'market-staff.notifications.read',
                'read-all' => 'market-staff.notifications.read-all',
                'sidebar_labels' => ['Dashboard', 'My Vendors', 'My Stalls'],
            ],
            'vendor' => [
                'session' => [
                    'vendor_id' => 1,
                    'vendor_auth_method' => 'email',
                ],
                'index' => 'vendor.notifications.index',
                'read' => 'vendor.notifications.read',
                'read-all' => 'vendor.notifications.read-all',
                'sidebar_labels' => ['Dashboard', 'Documents', 'Reservation Requests'],
            ],
        ];
    }

    private function assertSidebarHasNoNotificationsLink(string $html, array $expectedLabels): void
    {
        $this->assertSame(
            1,
            preg_match('/<aside\b[^>]*>.*?<\/aside>/si', $html, $sidebarMatch),
            'Expected the portal sidebar to render.'
        );
        $sidebar = $sidebarMatch[0];

        $this->assertStringNotContainsString('Notifications', $sidebar);

        foreach ($expectedLabels as $label) {
            $this->assertStringContainsString($label, $sidebar);
        }
    }
}
