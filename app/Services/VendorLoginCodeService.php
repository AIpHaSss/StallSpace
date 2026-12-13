<?php

namespace App\Services;

use App\Mail\VendorLoginCodeMail;
use App\Models\VendorAccount;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class VendorLoginCodeService
{
    public function issue(VendorAccount $account): string
    {
        $now = now();

        $account->loginChallenges()
            ->whereNull('consumed_at')
            ->update(['consumed_at' => $now]);

        $code = str_pad(
            (string) random_int(0, 999999),
            6,
            '0',
            STR_PAD_LEFT
        );

        $account->challenges()->create([
            'purpose' => 'login',
            'code_hash' => Hash::make($code),
            'expires_at' => $now->copy()->addMinutes(15),
        ]);

        return $code;
    }

    public function deliver(VendorAccount $account, string $code): bool
    {
        $defaultMailer = (string) config('mail.default');
        $transport = config("mail.mailers.{$defaultMailer}.transport");

        if ($transport !== 'smtp') {
            Log::warning('Vendor login code email was not sent because the default mailer is not SMTP.', [
                'vendor_id' => $account->vendor_id,
            ]);

            return false;
        }

        try {
            Mail::to($account->email)->send(new VendorLoginCodeMail($code));

            return true;
        } catch (Throwable $exception) {
            Log::warning('Vendor login code email delivery failed.', [
                'vendor_id' => $account->vendor_id,
                'exception' => $exception::class,
            ]);

            return false;
        }
    }
}
