<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Support\AdminLoginAttemptLimiter;
use App\Support\AuditLogger;
use App\Support\FailedLoginNotificationDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class AuthController extends Controller
{
    public function loginForm(Request $request)
    {
        if ($request->session()->has('admin_id')) {
            return redirect()->route('admin.dashboard');
        }

        return view('auth.admin-login');
    }

    public function login(
        Request $request,
        FailedLoginNotificationDispatcher $failedLoginNotifications
    ) {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $admin = Administrator::where('username', $data['username'])->first();
        $inactive = $admin
            && Schema::hasColumn('administrator', 'is_active')
            && ! $admin->is_active;

        if (! $admin || $inactive || ! Hash::check($data['password'], $admin->password_hash)) {
            $request->attributes->set('admin_login_failed', true);
            AuditLogger::recordFailedLogin($request, 'market_administrator');
            $failedLoginNotifications->notifyIfThresholdReached(
                $request,
                'market_administrator'
            );

            return back()->withErrors(['username' => 'These credentials do not match our records.'])->onlyInput('username');
        }

        AdminLoginAttemptLimiter::clear($request);

        $request->session()->regenerate();
        $request->session()->put('admin_id', $admin->admin_id);

        AuditLogger::record(
            $request,
            'login',
            'Authentication',
            'Administrator signed in.',
            $admin->admin_id
        );

        return redirect()->route('admin.dashboard');
    }

    public function logout(Request $request)
    {
        AuditLogger::record(
            $request,
            'logout',
            'Authentication',
            'Administrator signed out.'
        );

        $request->session()->forget('admin_id');
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
