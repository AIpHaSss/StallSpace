<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff as MarketStaffModel;
use App\Services\MarketStaffActivationService;
use App\Rules\PasswordByteLimit;
use App\Support\AuditLogger;
use App\Support\MarketStaffLoginAttemptLimiter;
use App\Support\SystemSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function loginForm(Request $request): View|RedirectResponse
    {
        $staffId = $request->session()->get('market_staff_id');
        $marketStaff = $staffId
            ? MarketStaffModel::query()->find($staffId)
            : null;

        if ($marketStaff?->status === 'Active' && ! $marketStaff->activation_required) {
            return redirect()->route(
                $marketStaff->must_change_password
                    ? 'market-staff.password.edit'
                    : 'market-staff.dashboard'
            );
        }

        if ($staffId) {
            $request->session()->forget('market_staff_id');
        }

        return view('market-staff.auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $request->merge([
            'username' => mb_strtolower(trim((string) $request->input('username'))),
        ]);

        $data = $request->validate([
            'username' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $marketStaff = MarketStaffModel::query()
            ->select([
                'staff_id',
                'first_name',
                'last_name',
                'username',
                'password_hash',
                'must_change_password',
                'status',
                'activation_required',
            ])
            ->where('username', $data['username'])
            ->first();

        $passwordMatches = false;

        if ($marketStaff && is_string($marketStaff->password_hash)) {
            $passwordMatches = Hash::check($data['password'], $marketStaff->password_hash);
        }

        if (
            ! $marketStaff
            || $marketStaff->status !== 'Active'
            || $marketStaff->activation_required
            || ! $passwordMatches
        ) {
            $request->attributes->set('market_staff_login_failed', true);
            AuditLogger::recordFailedLogin($request, 'market_staff');

            return back()
                ->withErrors(['username' => 'These credentials do not match our records.'])
                ->onlyInput('username');
        }

        MarketStaffLoginAttemptLimiter::clear($request);

        $request->session()->regenerate();
        $request->session()->put('market_staff_id', $marketStaff->staff_id);
        $request->attributes->set('market_staff', $marketStaff);
        $request->attributes->set('audit_actor_type', 'market_staff');

        AuditLogger::record(
            $request,
            'login',
            'Authentication',
            'Market Staff member signed in.',
            $marketStaff->staff_id
        );

        return redirect()->route(
            $marketStaff->must_change_password
                ? 'market-staff.password.edit'
                : 'market-staff.dashboard'
        );
    }

    public function logout(Request $request): RedirectResponse
    {
        $marketStaff = $request->attributes->get('market_staff');

        AuditLogger::record(
            $request,
            'logout',
            'Authentication',
            'Market Staff member signed out.',
            $marketStaff?->staff_id
        );

        $request->session()->forget('market_staff_id');
        $request->session()->regenerate();

        return redirect()
            ->route('market-staff.login')
            ->with('success', 'You have been signed out.');
    }

    public function editPassword(Request $request): View
    {
        return view('market-staff.auth.change-password', [
            'marketStaff' => $request->attributes->get('market_staff'),
        ]);
    }

    public function updatePassword(
        Request $request,
        SystemSettings $settings
    ): RedirectResponse {
        /** @var MarketStaffModel $marketStaff */
        $marketStaff = $request->attributes->get('market_staff');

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
                function (string $attribute, mixed $value, \Closure $fail) use ($marketStaff): void {
                    if (
                        is_string($value)
                        && is_string($marketStaff->password_hash)
                        && Hash::check($value, $marketStaff->password_hash)
                    ) {
                        $fail('Your new password must be different from your current password.');
                    }
                },
            ],
        ]);

        $marketStaff->forceFill([
            'password_hash' => Hash::make($data['password']),
            'must_change_password' => false,
        ])->save();

        $request->session()->regenerate();

        AuditLogger::record(
            $request,
            'password_changed',
            'Authentication',
            'Market Staff member changed their password.',
            $marketStaff->staff_id
        );

        return redirect()
            ->route('market-staff.dashboard')
            ->with('success', 'Your password has been updated.');
    }

    public function activationForm(
        string $token,
        MarketStaffActivationService $activation
    ): View|RedirectResponse {
        if (! $activation->findValidChallenge($token)) {
            return redirect()
                ->route('market-staff.login')
                ->withErrors([
                    'activation' => 'This activation link is invalid or expired. Contact an Admin for a new link.',
                ]);
        }

        return view('market-staff.auth.activate');
    }

    public function activate(
        Request $request,
        string $token,
        SystemSettings $settings,
        MarketStaffActivationService $activation
    ): RedirectResponse {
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
            ],
        ]);

        $challenge = $activation->findValidChallenge($token);
        if (! $challenge || ! $activation->activate($token, $data['password'])) {
            return back()->withErrors([
                'activation' => 'This activation link is invalid or expired. Contact an Admin for a new link.',
            ]);
        }

        AuditLogger::recordSystem(
            'market_staff_account_activated',
            'Authentication',
            'Market Staff member activated their account and created a password.',
            $challenge->staff_id
        );

        return redirect()
            ->route('market-staff.login')
            ->with('success', 'Your account is activated. Sign in with your username and new password.');
    }
}
