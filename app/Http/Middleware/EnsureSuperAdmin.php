<?php

namespace App\Http\Middleware;

use App\Models\SuperAdmin;
use App\Support\SystemSettings;
use Closure;
use Illuminate\Http\Request;

class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $superAdminId = $request->session()->get('super_admin_id');
        $superAdmin = $superAdminId ? SuperAdmin::find($superAdminId) : null;

        if (! $superAdmin || ! $superAdmin->is_active) {
            $request->session()->forget('super_admin_id');

            return redirect()->route('super-admin.login');
        }

        $request->attributes->set('super_admin', $superAdmin);
        view()->share('superAdmin', $superAdmin);
        view()->share('systemName', app(SystemSettings::class)->systemName());

        return $next($request);
    }
}
