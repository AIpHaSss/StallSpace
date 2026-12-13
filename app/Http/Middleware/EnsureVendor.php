<?php

namespace App\Http\Middleware;

use App\Models\Vendor;
use Closure;
use Illuminate\Http\Request;

class EnsureVendor
{
    public function handle(Request $request, Closure $next)
    {
        $vendorId = $request->session()->get('vendor_id');

        if (! $vendorId) {
            return redirect()->route('vendor.login');
        }

        $authMethod = $request->session()->get('vendor_auth_method');
        $vendor = Vendor::with('account')->find($vendorId);

        $canAccess = $authMethod === 'email'
            && ($vendor?->canAccessActivatedVendorAccount() ?? false);

        if (! $canAccess) {
            $request->session()->forget('vendor_id');
            $request->session()->forget('vendor_auth_method');

            return redirect()
                ->route('vendor.login')
                ->withErrors([
                    'email' => 'Your vendor account is unavailable or cannot sign in.',
                ]);
        }

        return $next($request);
    }
}
