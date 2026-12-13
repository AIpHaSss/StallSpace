<?php

namespace App\Http\Controllers;

use App\Models\Vendor;
use App\Support\PortalNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VendorNotificationController extends Controller
{
    public function index(
        Request $request,
        PortalNotificationService $notificationsService
    ): View {
        $vendor = $this->vendor($request);

        return view('vendor.notifications.index', [
            'vendor' => $vendor,
            'notifications' => $notificationsService->history($vendor),
            'unreadNotificationCount' => $notificationsService->unreadCount($vendor),
            'readRoute' => 'vendor.notifications.read',
            'readAllRoute' => 'vendor.notifications.read-all',
        ]);
    }

    public function markAsRead(
        Request $request,
        string $notificationId,
        PortalNotificationService $notificationsService
    ): JsonResponse|RedirectResponse {
        $notificationsService->markAsRead(
            $this->vendor($request),
            $notificationId
        );

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()
            ->route('vendor.notifications.index')
            ->with('success', 'Notification marked as read.');
    }

    public function markAllAsRead(
        Request $request,
        PortalNotificationService $notificationsService
    ): JsonResponse|RedirectResponse {
        $notificationsService->markAllAsRead($this->vendor($request));

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'unread_count' => 0]);
        }

        return redirect()
            ->route('vendor.notifications.index')
            ->with('success', 'All notifications marked as read.');
    }

    private function vendor(Request $request): Vendor
    {
        $vendorId = $request->session()->get('vendor_id');
        abort_unless(is_int($vendorId) || (is_string($vendorId) && ctype_digit($vendorId)), 403);

        return Vendor::query()->findOrFail((int) $vendorId);
    }
}
