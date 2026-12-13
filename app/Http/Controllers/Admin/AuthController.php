<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Rules\PasswordByteLimit;
use App\Support\AdminLoginAttemptLimiter;
use App\Support\AuditLogger;
use App\Support\FailedLoginNotificationDispatcher;
use App\Support\GeneratedLoginId;
use App\Support\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Password;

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
            'login_id' => ['required', 'string', 'max:20'],
            'password' => ['required', 'string'],
        ]);

        $administratorId = GeneratedLoginId::parse($data['login_id'], 'ADM');
        $admin = $administratorId === null ? null : Administrator::find($administratorId);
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

            return back()->withErrors(['login_id' => 'These credentials do not match our records.'])->onlyInput('login_id');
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

        return redirect()->route(
            $admin->must_change_password ? 'admin.password.edit' : 'admin.dashboard'
        );
    }

    public function editPassword(Request $request)
    {
        $administrator = $request->attributes->get('administrator');

        if (! $administrator->must_change_password) {
            return redirect()->route('admin.dashboard');
        }

        return view('admin.auth.change-password', [
            'administrator' => $administrator,
        ]);
    }

    public function updatePassword(
        Request $request,
        SystemSettings $settings
    ) {
        /** @var Administrator $administrator */
        $administrator = $request->attributes->get('administrator');

        if (! $administrator->must_change_password) {
            return redirect()->route('admin.dashboard');
        }

        $data = $request->validate([
            'password' => [
                'required',
                'string',
                'confirmed',
                'max:255',
                new PasswordByteLimit,
                Password::min($settings->minimumPasswordLength())
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
                function (string $attribute, mixed $value, \Closure $fail) use ($administrator): void {
                    if (
                        is_string($value)
                        && Hash::check($value, $administrator->password_hash)
                    ) {
                        $fail('Your new password must be different from your temporary password.');
                    }
                },
            ],
        ]);

        $administrator->password_hash = Hash::make($data['password']);
        $administrator->must_change_password = false;
        $administrator->save();

        $request->session()->regenerate();

        AuditLogger::record(
            $request,
            'password_changed',
            'Authentication',
            'Market Administrator changed their password.',
            $administrator->admin_id
        );

        return redirect()
            ->route('admin.dashboard')
            ->with('success', 'Your password has been updated.');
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
