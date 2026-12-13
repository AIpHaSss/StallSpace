<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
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
        $administrator = $this->administrator($request);

        return view('admin.notifications.index', [
            'notifications' => $notificationsService->history($administrator),
            'unreadNotificationCount' => $notificationsService->unreadCount($administrator),
            'readRoute' => 'admin.notifications.read',
            'readAllRoute' => 'admin.notifications.read-all',
        ]);
    }

    public function markAsRead(
        Request $request,
        string $notificationId,
        PortalNotificationService $notificationsService
    ): JsonResponse|RedirectResponse {
        $notificationsService->markAsRead(
            $this->administrator($request),
            $notificationId
        );

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()
            ->route('admin.notifications.index')
            ->with('success', 'Notification marked as read.');
    }

    public function markAllAsRead(
        Request $request,
        PortalNotificationService $notificationsService
    ): JsonResponse|RedirectResponse {
        $notificationsService->markAllAsRead($this->administrator($request));

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'unread_count' => 0]);
        }

        return redirect()
            ->route('admin.notifications.index')
            ->with('success', 'All notifications marked as read.');
    }

    private function administrator(Request $request): Administrator
    {
        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);

        return $administrator;
    }
}
