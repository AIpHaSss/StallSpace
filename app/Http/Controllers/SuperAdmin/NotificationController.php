<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\SuperAdmin as SuperAdminModel;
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
        $superAdmin = $this->superAdmin($request);

        return view('super-admin.notifications.index', [
            'notifications' => $notificationsService->history($superAdmin),
            'unreadNotificationCount' => $notificationsService->unreadCount($superAdmin),
            'readRoute' => 'super-admin.notifications.read',
            'readAllRoute' => 'super-admin.notifications.read-all',
        ]);
    }

    public function markAsRead(
        Request $request,
        string $notificationId,
        PortalNotificationService $notificationsService
    ): JsonResponse|RedirectResponse {
        $notificationsService->markAsRead(
            $this->superAdmin($request),
            $notificationId
        );

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()
            ->route('super-admin.notifications.index')
            ->with('success', 'Notification marked as read.');
    }

    public function markAllAsRead(
        Request $request,
        PortalNotificationService $notificationsService
    ): JsonResponse|RedirectResponse {
        $notificationsService->markAllAsRead($this->superAdmin($request));

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'unread_count' => 0]);
        }

        return redirect()
            ->route('super-admin.notifications.index')
            ->with('success', 'All notifications marked as read.');
    }

    private function superAdmin(Request $request): SuperAdminModel
    {
        $superAdmin = $request->attributes->get('super_admin');
        abort_unless($superAdmin instanceof SuperAdminModel, 403);

        return $superAdmin;
    }
}
