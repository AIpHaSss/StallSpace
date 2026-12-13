<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use App\Support\PortalNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(
        Request $request,
        PortalNotificationService $notificationsService
    ): View {
        $marketStaff = $this->marketStaff($request);
        $notifications = $notificationsService->history($marketStaff);

        return view('market-staff.notifications.index', compact(
            'marketStaff',
            'notifications'
        ));
    }

    public function markAsRead(
        Request $request,
        string $notificationId,
        PortalNotificationService $notificationsService
    ): JsonResponse|RedirectResponse {
        $notificationsService->markAsRead(
            $this->marketStaff($request),
            $notificationId
        );

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()
            ->route('market-staff.notifications.index')
            ->with('success', 'Notification marked as read.');
    }

    public function markAllAsRead(
        Request $request,
        PortalNotificationService $notificationsService
    ): JsonResponse|RedirectResponse {
        $notificationsService->markAllAsRead($this->marketStaff($request));

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'unread_count' => 0]);
        }

        return redirect()
            ->route('market-staff.notifications.index')
            ->with('success', 'All notifications marked as read.');
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $marketStaff = $request->attributes->get('market_staff');
        abort_unless($marketStaff instanceof MarketStaff, 403);

        return $marketStaff;
    }
}
