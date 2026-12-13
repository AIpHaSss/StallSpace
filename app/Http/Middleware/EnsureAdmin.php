<?php

namespace App\Http\Middleware;

use App\Models\Administrator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class EnsureAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $adminId = $request->session()->get('admin_id');
        $administrator = $adminId ? Administrator::find($adminId) : null;
        $hasStatusColumn = Schema::hasColumn('administrator', 'is_active');

        if (! $administrator || ($hasStatusColumn && ! $administrator->is_active)) {
            $request->session()->forget('admin_id');
            $request->session()->regenerateToken();

            return redirect()
                ->route('admin.login')
                ->withErrors([
                    'login_id' => 'Your account is inactive or no longer available. Contact a Super Administrator.',
                ]);
        }

        if (
            $administrator->must_change_password
            && ! $request->routeIs(
                'admin.password.edit',
                'admin.password.update',
                'admin.logout'
            )
        ) {
            return redirect()->route('admin.password.edit');
        }

        $request->attributes->set('administrator', $administrator);

        return $next($request);
    }
}
