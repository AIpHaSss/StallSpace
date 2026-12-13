<?php

namespace App\Services;

use App\Models\Vendor;
use App\Models\VendorAccount;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class VendorAccountProvisioner
{
    public function provision(Vendor $vendor, ?string $email = null): VendorAccount
    {
        $email = $this->normalizeEmail($email ?? $vendor->email);
        $account = VendorAccount::query()
            ->where('vendor_id', $vendor->vendor_id)
            ->lockForUpdate()
            ->first();

        if ($account) {
            return $account;
        }

        $this->assertEmailAvailable($vendor, $email);

        return VendorAccount::query()->create([
            'vendor_id' => $vendor->vendor_id,
            'email' => $email,
            'password_hash' => null,
        ]);
    }

    public function findEligibleForLogin(string $email): ?VendorAccount
    {
        $email = $this->normalizeEmail($email);

        return VendorAccount::query()->getConnection()->transaction(function () use ($email): ?VendorAccount {
            $account = VendorAccount::query()
                ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
                ->lockForUpdate()
                ->first();

            if ($account) {
                $account->load('vendor');

                return $this->isEligible($account->vendor) ? $account : null;
            }

            $vendors = Vendor::query()
                ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
                ->orderBy('vendor_id')
                ->lockForUpdate()
                ->get();

            if ($vendors->count() !== 1) {
                if ($vendors->count() > 1) {
                    Log::warning('Vendor login code was not issued because a legacy email matches multiple Vendors.', [
                        'vendor_ids' => $vendors->pluck('vendor_id')->all(),
                    ]);
                }

                return null;
            }

            $vendor = $vendors->first();

            if (! $this->isEligible($vendor)) {
                return null;
            }

            return $this->provision($vendor, $email)->load('vendor');
        });
    }

    public function synchronizeEmail(Vendor $vendor, ?string $email): void
    {
        if ($email === null || trim($email) === '') {
            return;
        }

        $email = $this->normalizeEmail($email);
        $account = VendorAccount::query()
            ->where('vendor_id', $vendor->vendor_id)
            ->lockForUpdate()
            ->first();

        if (! $account) {
            if ($this->isEligible($vendor)) {
                $this->provision($vendor, $email);
            }

            return;
        }

        if (mb_strtolower(trim($account->email)) === $email) {
            return;
        }

        $this->assertEmailAvailable($vendor, $email);

        $account->forceFill([
            'email' => $email,
            'email_verified_at' => null,
        ])->save();
        $account->loginChallenges()
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);
    }

    private function assertEmailAvailable(Vendor $vendor, string $email): void
    {
        $otherVendorUsesEmail = Vendor::query()
            ->where('vendor_id', '<>', $vendor->vendor_id)
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->exists();
        $otherAccountUsesEmail = VendorAccount::query()
            ->where('vendor_id', '<>', $vendor->vendor_id)
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->exists();

        if ($otherVendorUsesEmail || $otherAccountUsesEmail) {
            throw ValidationException::withMessages([
                'email' => 'This email address is already associated with another vendor account.',
            ]);
        }
    }

    private function normalizeEmail(?string $email): string
    {
        $normalized = mb_strtolower(trim((string) $email));

        if (
            $normalized === ''
            || mb_strlen($normalized) > 100
            || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw ValidationException::withMessages([
                'email' => 'A valid vendor email address is required for sign-in codes.',
            ]);
        }

        return $normalized;
    }

    private function isEligible(?Vendor $vendor): bool
    {
        return $vendor !== null
            && in_array($vendor->status, ['Active', 'Pending'], true);
    }
}
