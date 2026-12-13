<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\SuperAdmin;
use App\Support\AuditLogger;
use App\Support\FailedLoginNotificationDispatcher;
use App\Support\SuperAdminLoginAttemptLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function loginForm(Request $request)
    {
        $superAdminId = $request->session()->get('super_admin_id');
        $superAdmin = $superAdminId ? SuperAdmin::find($superAdminId) : null;

        if ($superAdmin?->is_active) {
            return redirect()->route('super-admin.dashboard');
        }

        $request->session()->forget('super_admin_id');

        return view('super-admin.auth.login');
    }

    public function login(
        Request $request,
        FailedLoginNotificationDispatcher $failedLoginNotifications
    ) {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ]);

        $superAdmin = SuperAdmin::where('username', $data['username'])->first();

        if (
            ! $superAdmin
            || ! $superAdmin->is_active
            || ! Hash::check($data['password'], $superAdmin->password_hash)
        ) {
            $request->attributes->set('super_admin_login_failed', true);
            AuditLogger::recordFailedLogin($request, 'super_admin');
            $failedLoginNotifications->notifyIfThresholdReached(
                $request,
                'super_admin'
            );

            return back()
                ->withErrors(['username' => 'These credentials do not match our records.'])
                ->onlyInput('username');
        }

        SuperAdminLoginAttemptLimiter::clear($request);

        $request->session()->regenerate();
        $request->session()->put('super_admin_id', $superAdmin->super_admin_id);

        $superAdmin->forceFill(['last_login_at' => now()])->save();

        AuditLogger::record(
            $request,
            'login',
            'Authentication',
            'Super Administrator signed in.',
            $superAdmin->super_admin_id
        );

        return redirect()->route('super-admin.dashboard');
    }

    public function logout(Request $request)
    {
        AuditLogger::record(
            $request,
            'logout',
            'Authentication',
            'Super Administrator signed out.'
        );

        $request->session()->forget('super_admin_id');
        $request->session()->regenerateToken();

        return redirect()->route('super-admin.login');
    }
}
