<?php

namespace Tests\Feature;

use App\Models\MarketStaff;
use App\Notifications\MarketStaffNotification;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketStaffNotificationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('market_staff', function (Blueprint $table): void {
            $table->increments('staff_id');
            $table->string('first_name', 50);
            $table->string('last_name', 50);
            $table->string('status', 20)->default('Active');
            $table->string('username', 50)->nullable();
            $table->string('password_hash', 255)->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('created_at')->nullable();
        });

        $migration = require database_path('migrations/2026_12_08_160700_create_notifications_table.php');
        $migration->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('market_staff');

        parent::tearDown();
    }

    public function test_notifications_migration_creates_the_standard_database_notification_structure(): void
    {
        $this->assertSame(
            [
                'id',
                'type',
                'notifiable_type',
                'notifiable_id',
                'data',
                'read_at',
                'created_at',
                'updated_at',
            ],
            Schema::getColumnListing('notifications')
        );

        $columns = collect(DB::select("PRAGMA table_info('notifications')"))->keyBy('name');

        $this->assertSame(1, $columns['id']->pk);
        $this->assertSame('text', strtolower($columns['data']->type));
        $this->assertSame(0, $columns['read_at']->notnull);
        $this->assertTrue(
            collect(DB::select("PRAGMA index_list('notifications')"))
                ->contains(fn (object $index): bool => $index->name === 'notifications_notifiable_type_notifiable_id_index')
        );
    }

    public function test_market_staff_uses_laravels_database_notification_relationship(): void
    {
        $staff = $this->createStaff();
        $relationship = $staff->notifications();

        $this->assertInstanceOf(MorphMany::class, $relationship);
        $this->assertSame(MarketStaff::class, $relationship->getMorphClass());
        $this->assertSame('notifiable_id', $relationship->getForeignKeyName());
        $this->assertSame('staff_id', $relationship->getLocalKeyName());
        $this->assertSame('staff_id', $staff->getKeyName());
    }

    public function test_database_notification_is_stored_for_its_market_staff_recipient(): void
    {
        $staff = $this->createStaff();
        $notification = $this->notification();

        Notification::send($staff, $notification);

        $storedNotification = $staff->notifications()->sole();

        $this->assertInstanceOf(DatabaseNotification::class, $storedNotification);
        $this->assertSame($staff->staff_id, (int) $storedNotification->notifiable_id);
        $this->assertSame($notification->toDatabase($staff), $storedNotification->data);
    }

    public function test_notifications_support_unread_and_read_states(): void
    {
        $staff = $this->createStaff();
        Notification::send($staff, $this->notification());

        $notification = $staff->unreadNotifications()->sole();
        $this->assertNull($notification->read_at);

        $notification->markAsRead();

        $this->assertSame(0, $staff->unreadNotifications()->count());
        $this->assertSame(1, $staff->readNotifications()->count());
        $this->assertNotNull($staff->notifications()->sole()->read_at);
    }

    public function test_each_staff_member_only_retrieves_their_own_notifications(): void
    {
        $firstStaff = $this->createStaff();
        $secondStaff = $this->createStaff();

        Notification::send($firstStaff, $this->notification('first.event'));
        Notification::send($secondStaff, $this->notification('second.event'));

        $this->assertSame(
            ['first.event'],
            $firstStaff->notifications()->get()->pluck('data.event_type')->all()
        );
        $this->assertSame(
            ['second.event'],
            $secondStaff->notifications()->get()->pluck('data.event_type')->all()
        );
    }

    public function test_inactive_staff_can_still_receive_database_notifications(): void
    {
        $staff = $this->createStaff('Inactive');

        Notification::send($staff, $this->notification());

        $this->assertSame(1, $staff->unreadNotifications()->count());
        $this->assertSame('Inactive', $staff->status);
    }

    public function test_existing_staff_relationships_and_model_identity_behavior_remain_available(): void
    {
        $staff = $this->createStaff();
        $staff->username = 'market-staff';

        foreach ([
            $staff->stalls(),
            $staff->reservations(),
            $staff->payments(),
            $staff->vendors(),
            $staff->vendorApprovalRequests(),
        ] as $relationship) {
            $this->assertInstanceOf(HasMany::class, $relationship);
            $this->assertSame('staff_id', $relationship->getForeignKeyName());
            $this->assertSame('staff_id', $relationship->getLocalKeyName());
        }

        $this->assertSame('market_staff', $staff->getTable());
        $this->assertSame('staff_id', $staff->getKeyName());
        $this->assertTrue($staff->hasLoginCredentials());
    }

    public function test_notification_payload_uses_the_defined_safe_display_shape(): void
    {
        $payload = $this->notification(
            destinationRoute: 'market-staff.vendors.show',
            destinationParameters: ['vendorId' => 12],
            displayReference: 'Vendor request #12',
        )->toDatabase($this->createStaff());

        $this->assertSame([
            'event_type' => 'vendor.request.reviewed',
            'title' => 'Request reviewed',
            'message' => 'The request has been reviewed.',
            'related_record_type' => 'vendor_approval_request',
            'related_record_id' => 12,
            'destination' => [
                'route' => 'market-staff.vendors.show',
                'parameters' => ['vendorId' => 12],
            ],
            'display' => ['reference' => 'Vendor request #12'],
        ], $payload);
    }

    public function test_authenticated_staff_only_sees_their_notifications_and_unread_count(): void
    {
        $staff = $this->createStaff();
        $otherStaff = $this->createStaff();

        Notification::send($staff, $this->notification(
            eventType: 'staff.own',
            title: 'Assigned staff update',
        ));
        Notification::send($otherStaff, $this->notification(
            eventType: 'staff.other',
            title: 'Other staff private update',
        ));
        Notification::send($otherStaff, $this->notification(
            eventType: 'staff.other.second',
            title: 'Another private update',
        ));

        $response = $this->withSession(['market_staff_id' => $staff->staff_id])
            ->get(route('market-staff.notifications.index'))
            ->assertOk()
            ->assertSeeText('Assigned staff update')
            ->assertDontSeeText('Other staff private update')
            ->assertDontSeeText('Another private update')
            ->assertSee('1 notification(s) &middot; 1 unread', false)
            ->assertSee('aria-label="Notifications, 1 unread"', false)
            ->assertSee('portal-notification-dropdown-item is-unread', false);

        $this->assertSame(1, $response->viewData('unreadNotificationCount'));
    }

    public function test_notification_inbox_is_paginated(): void
    {
        $staff = $this->createStaff();

        for ($index = 1; $index <= 16; $index++) {
            Notification::send($staff, $this->notification(
                eventType: 'staff.update.'.$index,
                title: 'Update '.$index,
            ));
        }

        $response = $this->withSession(['market_staff_id' => $staff->staff_id])
            ->get(route('market-staff.notifications.index'))
            ->assertOk();

        $this->assertSame(2, $response->viewData('notifications')->lastPage());
        $this->assertCount(15, $response->viewData('notifications')->items());
    }

    public function test_staff_can_mark_an_own_notification_as_read(): void
    {
        $staff = $this->createStaff();
        $otherStaff = $this->createStaff();
        Notification::send($staff, $this->notification());
        Notification::send($otherStaff, $this->notification('other.event'));
        $notification = $staff->notifications()->sole();

        $this->withSession(['market_staff_id' => $staff->staff_id])
            ->post(route('market-staff.notifications.read', $notification->id))
            ->assertRedirect(route('market-staff.notifications.index'));

        $this->assertNotNull($staff->notifications()->sole()->read_at);
        $this->assertNull($otherStaff->notifications()->sole()->read_at);
    }

    public function test_marking_an_already_read_notification_does_not_update_it_again(): void
    {
        $staff = $this->createStaff();
        Notification::send($staff, $this->notification());
        $notification = $staff->notifications()->sole();
        $notification->markAsRead();
        $originalUpdatedAt = $notification->fresh()->updated_at->toDateTimeString();

        $this->travel(5)->seconds();
        $this->withSession(['market_staff_id' => $staff->staff_id])
            ->post(route('market-staff.notifications.read', $notification->id))
            ->assertRedirect(route('market-staff.notifications.index'));

        $this->assertSame(
            $originalUpdatedAt,
            $staff->notifications()->sole()->updated_at->toDateTimeString()
        );
    }

    public function test_staff_can_mark_all_their_unread_notifications_as_read(): void
    {
        $staff = $this->createStaff();
        $otherStaff = $this->createStaff();
        Notification::send($staff, $this->notification('staff.first'));
        Notification::send($staff, $this->notification('staff.second'));
        Notification::send($otherStaff, $this->notification('other.first'));

        $this->withSession(['market_staff_id' => $staff->staff_id])
            ->post(route('market-staff.notifications.read-all'))
            ->assertRedirect(route('market-staff.notifications.index'));

        $this->assertSame(0, $staff->unreadNotifications()->count());
        $this->assertSame(1, $otherStaff->unreadNotifications()->count());
    }

    public function test_staff_cannot_mark_another_staff_members_notification_as_read(): void
    {
        $staff = $this->createStaff();
        $otherStaff = $this->createStaff();
        Notification::send($otherStaff, $this->notification());
        $notification = $otherStaff->notifications()->sole();

        $this->withSession(['market_staff_id' => $staff->staff_id])
            ->post(route('market-staff.notifications.read', $notification->id))
            ->assertNotFound();

        $this->assertNull($otherStaff->notifications()->sole()->read_at);
    }

    public function test_invalid_notification_ids_return_not_found(): void
    {
        $staff = $this->createStaff();

        $this->withSession(['market_staff_id' => $staff->staff_id])
            ->post('/market-staff/notifications/not-a-uuid/read')
            ->assertNotFound();

        $this->post(route(
            'market-staff.notifications.read',
            '00000000-0000-4000-8000-000000000001'
        ))->assertNotFound();
    }

    public function test_unauthenticated_and_inactive_staff_cannot_access_inbox_or_read_actions(): void
    {
        $this->get(route('market-staff.notifications.index'))
            ->assertRedirect(route('market-staff.login'));
        $this->post(route('market-staff.notifications.read-all'))
            ->assertRedirect(route('market-staff.login'));

        $inactiveStaff = $this->createStaff('Inactive');
        $this->withSession(['market_staff_id' => $inactiveStaff->staff_id])
            ->get(route('market-staff.notifications.index'))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionMissing('market_staff_id');

        $this->withSession(['market_staff_id' => $inactiveStaff->staff_id])
            ->post(route('market-staff.notifications.read-all'))
            ->assertRedirect(route('market-staff.login'))
            ->assertSessionMissing('market_staff_id');
    }

    public function test_empty_inbox_and_notifications_without_destinations_render_safely(): void
    {
        $staff = $this->createStaff();
        $response = $this->withSession(['market_staff_id' => $staff->staff_id])
            ->get(route('market-staff.notifications.index'))
            ->assertOk()
            ->assertSee('0 notification(s) &middot; 0 unread', false)
            ->assertSee('aria-label="Notifications"', false)
            ->assertSee('data-unread-count="0"', false)
            ->assertSeeText("You're all caught up. New notifications will appear here.")
            ->assertSeeText('Your notifications will appear here when available.');

        $this->assertSame(0, $response->viewData('unreadNotificationCount'));

        Notification::send($staff, $this->notification(
            eventType: 'staff.no.destination',
            title: 'No destination update',
        ));

        $this->get(route('market-staff.notifications.index'))
            ->assertOk()
            ->assertSeeText('No destination update')
            ->assertDontSeeText('View related record');
    }

    public function test_only_supported_staff_routes_become_notification_links(): void
    {
        $staff = $this->createStaff();
        Notification::send($staff, $this->notification(
            eventType: 'staff.supported.destination',
            destinationRoute: 'market-staff.vendors.show',
            destinationParameters: ['vendorId' => 12],
            displayReference: 'Vendor request #12',
            title: 'Supported destination',
        ));
        Notification::send($staff, $this->notification(
            eventType: 'staff.external.destination',
            destinationRoute: 'https://example.invalid/path',
            destinationParameters: ['vendorId' => 12],
            title: 'Unsupported destination',
        ));

        $this->withSession(['market_staff_id' => $staff->staff_id])
            ->get(route('market-staff.notifications.index'))
            ->assertOk()
            ->assertSee('href="/market-staff/my-vendors/12"', false)
            ->assertDontSee('https://example.invalid/path', false);
    }

    private function createStaff(string $status = 'Active'): MarketStaff
    {
        $staffId = DB::table('market_staff')->insertGetId([
            'first_name' => 'Alex',
            'last_name' => 'Staff',
            'status' => $status,
            'created_at' => now(),
        ], 'staff_id');

        return MarketStaff::query()->findOrFail($staffId);
    }

    private function notification(
        string $eventType = 'vendor.request.reviewed',
        ?string $destinationRoute = null,
        array $destinationParameters = [],
        ?string $displayReference = null,
        string $title = 'Request reviewed',
        string $message = 'The request has been reviewed.',
    ): MarketStaffNotification {
        return new MarketStaffNotification(
            eventType: $eventType,
            title: $title,
            message: $message,
            relatedRecordType: 'vendor_approval_request',
            relatedRecordId: 12,
            destinationRoute: $destinationRoute,
            destinationParameters: $destinationParameters,
            displayReference: $displayReference,
        );
    }
}
