<?php

namespace App\Http\Middleware;

use App\Models\Vendor;
use Closure;
use Illuminate\Http\Request;

class RedirectPendingVendorFromReservationRequests
{
    public function handle(Request $request, Closure $next)
    {
        $vendor = Vendor::with('account')->find(
            $request->session()->get('vendor_id')
        );

        if (
            $vendor?->status === 'Pending'
            && $vendor->canAccessActivatedVendorAccount()
        ) {
            return redirect()->route('vendor.reservations.activation-required');
        }

        return $next($request);
    }
}
