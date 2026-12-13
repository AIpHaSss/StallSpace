<?php

namespace App\Http\Middleware;

use App\Models\MarketStaff;
use Closure;
use Illuminate\Http\Request;

class EnsureMarketStaff
{
    public function handle(Request $request, Closure $next)
    {
        $staffId = $request->session()->get('market_staff_id');
        $marketStaff = $staffId
            ? MarketStaff::query()->find($staffId)
            : null;

        if (
            ! $marketStaff
            || $marketStaff->status !== 'Active'
            || $marketStaff->activation_required
        ) {
            $request->session()->forget('market_staff_id');

            return redirect()
                ->route('market-staff.login')
                ->withErrors([
                    'username' => 'Your Market Staff account is inactive or no longer available.',
                ]);
        }

        $request->attributes->set('market_staff', $marketStaff);
        $request->attributes->set('audit_actor_type', 'market_staff');

        if (
            $marketStaff->must_change_password
            && ! $request->routeIs(
                'market-staff.password.edit',
                'market-staff.password.update',
                'market-staff.logout'
            )
        ) {
            return redirect()->route('market-staff.password.edit');
        }

        return $next($request);
    }
}
