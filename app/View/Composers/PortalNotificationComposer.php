<?php

namespace App\View\Composers;

use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\SuperAdmin;
use App\Models\Vendor;
use App\Support\PortalNotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use LogicException;

class PortalNotificationComposer
{
    private const PORTAL_ROUTES = [
        SuperAdmin::class => [
            'inbox' => 'super-admin.notifications.index',
            'read' => 'super-admin.notifications.read',
            'read_all' => 'super-admin.notifications.read-all',
        ],
        Administrator::class => [
            'inbox' => 'admin.notifications.index',
            'read' => 'admin.notifications.read',
            'read_all' => 'admin.notifications.read-all',
        ],
        MarketStaff::class => [
            'inbox' => 'market-staff.notifications.index',
            'read' => 'market-staff.notifications.read',
            'read_all' => 'market-staff.notifications.read-all',
        ],
        Vendor::class => [
            'inbox' => 'vendor.notifications.index',
            'read' => 'vendor.notifications.read',
            'read_all' => 'vendor.notifications.read-all',
        ],
    ];

    public function __construct(
        private readonly PortalNotificationService $notifications
    ) {}

    public function compose(View $view): void
    {
        $request = request();
        $recipient = $this->recipient($request);
        $routes = self::PORTAL_ROUTES[$recipient::class] ?? null;

        if ($routes === null) {
            throw new LogicException('No notification routes are configured for this portal account.');
        }

        $notificationBell = [
            'inboxUrl' => route($routes['inbox']),
            'readRoute' => $routes['read'],
            'readAllRoute' => $routes['read_all'],
            'unreadCount' => 0,
            'notifications' => [],
        ];

        if (Schema::hasTable('notifications')) {
            $notificationBell['unreadCount'] = $this->notifications->unreadCount($recipient);
            $notificationBell['notifications'] = $this->notifications->recent($recipient);
        }

        $view->with('notificationBell', $notificationBell);
    }

    private function recipient(Request $request): Model
    {
        foreach ([
            'super_admin' => SuperAdmin::class,
            'administrator' => Administrator::class,
            'market_staff' => MarketStaff::class,
        ] as $attribute => $modelClass) {
            $recipient = $request->attributes->get($attribute);

            if ($recipient instanceof $modelClass) {
                return $recipient;
            }
        }

        $vendorId = $request->session()->get('vendor_id');

        if (is_int($vendorId) || (is_string($vendorId) && ctype_digit($vendorId))) {
            return Vendor::query()->findOrFail((int) $vendorId);
        }

        throw new LogicException('An authenticated portal account is required for the notification dropdown.');
    }
}
