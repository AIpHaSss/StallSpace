<?php

namespace App\Http\Controllers;

use App\Mail\VendorSelfRegistrationPendingMail;
use App\Models\Vendor;
use App\Models\VendorAccount;
use App\Models\VendorSelfRegistrationRequest;
use App\Services\VendorAccountProvisioner;
use App\Services\VendorLoginCodeService;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;
use Illuminate\View\View;

class VendorAccountController extends Controller
{
    public function __construct(
        private readonly VendorAccountProvisioner $accountProvisioner,
        private readonly VendorLoginCodeService $loginCodeService
    ) {}

    public function loginForm(): View
    {
        return view('vendor.login');
    }

    public function verificationForm(): View
    {
        return view('vendor.login-code');
    }

    public function requestCode(Request $request): RedirectResponse
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:100'],
        ]);

        $issuedCode = DB::transaction(function () use ($data): ?array {
            $account = $this->accountProvisioner->findEligibleForLogin($data['email']);

            if (! $account) {
                return null;
            }

            $account = VendorAccount::query()
                ->where('vendor_id', $account->vendor_id)
                ->lockForUpdate()
                ->first();
            $vendor = Vendor::query()
                ->where('vendor_id', $account?->vendor_id)
                ->lockForUpdate()
                ->first();

            if (
                ! $account
                || ! $vendor
                || ! in_array($vendor->status, ['Active', 'Pending'], true)
            ) {
                return null;
            }

            return [
                'account' => $account,
                'code' => $this->loginCodeService->issue($account),
            ];
        });

        if ($issuedCode !== null) {
            $this->loginCodeService->deliver(
                $issuedCode['account'],
                $issuedCode['code']
            );
        } else {
            $registration = VendorSelfRegistrationRequest::query()
                ->where('status', 'Pending')
                ->whereRaw('LOWER(TRIM(pending_email)) = ?', [$data['email']])
                ->first();

            if ($registration && filter_var($registration->pending_email, FILTER_VALIDATE_EMAIL)) {
                $defaultMailer = (string) config('mail.default');
                $transport = config("mail.mailers.{$defaultMailer}.transport");

                if ($transport !== 'smtp') {
                    Log::warning('Pending vendor registration email was not sent because the default mailer is not SMTP.', [
                        'request_id' => $registration->request_id,
                    ]);
                } else {
                    $submittedData = $registration->submitted_data;
                    $vendorName = trim(implode(' ', array_filter([
                        $submittedData['first_name'] ?? null,
                        $submittedData['middle_name'] ?? null,
                        $submittedData['last_name'] ?? null,
                    ])));

                    try {
                        Mail::to($registration->pending_email)->send(
                            new VendorSelfRegistrationPendingMail(
                                vendorName: $vendorName !== '' ? $vendorName : 'Vendor',
                            )
                        );
                    } catch (Throwable $exception) {
                        Log::warning('Pending vendor registration email delivery failed.', [
                            'request_id' => (int) $registration->request_id,
                            'exception' => $exception::class,
                        ]);
                    }
                }
            }
        }

        return redirect()
            ->route('vendor.login.code')
            ->with('status', 'If an approved Vendor account matches this email, a sign-in code has been sent.')
            ->with('otp_email', $data['email']);
    }

    public function verifyCode(Request $request): RedirectResponse
    {
        $request->attributes->set('vendor_code_verify_failed', true);

        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:100'],
            'code' => ['required', 'digits:6'],
        ]);

        $vendorId = DB::transaction(function () use ($data): ?int {
            $account = VendorAccount::query()
                ->whereRaw('LOWER(TRIM(email)) = ?', [$data['email']])
                ->lockForUpdate()
                ->first();

            if (! $account) {
                return null;
            }

            $vendor = Vendor::query()
                ->where('vendor_id', $account->vendor_id)
                ->lockForUpdate()
                ->first();

            if (! $vendor || ! in_array($vendor->status, ['Active', 'Pending'], true)) {
                return null;
            }

            $challenge = $account->challenges()
                ->where('purpose', 'login')
                ->whereNull('consumed_at')
                ->orderByDesc('challenge_id')
                ->lockForUpdate()
                ->first();

            if (
                ! $challenge
                || ! $challenge->expires_at->isAfter(now())
                || ! Hash::check($data['code'], $challenge->code_hash)
            ) {
                return null;
            }

            $challenge->forceFill(['consumed_at' => now()])->save();
            $account->forceFill(['email_verified_at' => now()])->save();

            return (int) $vendor->vendor_id;
        });

        if ($vendorId === null) {
            return back()
                ->withErrors([
                    'code' => 'The email or code is invalid, expired, or already used. Request a new code and try again.',
                ])
                ->onlyInput('email');
        }

        $request->attributes->set('vendor_code_verify_failed', false);
        $request->session()->regenerate();
        $request->session()->put([
            'vendor_id' => $vendorId,
            'vendor_auth_method' => 'email',
        ]);

        AuditLogger::record(
            $request,
            'vendor_account_login',
            'Vendor Portal',
            'Vendor signed in using an email one-time code.',
            $vendorId
        );

        return redirect()->route('vendor.dashboard');
    }
}
