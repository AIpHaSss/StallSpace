<?php

namespace App\Services;

use App\Jobs\SendMarketStaffActivationEmail;
use App\Models\MarketStaff;
use App\Models\MarketStaffActivationToken;
use App\Support\ProductionQueueConfigurationPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class MarketStaffActivationService
{
    private const TOKEN_LIFETIME_HOURS = 24;

    public const JOB_TIMEOUT_SECONDS = ProductionQueueConfigurationPolicy::DECLARED_WORKER_TIMEOUT_SECONDS;

    public const SMTP_TIMEOUT_SECONDS = 20;

    private const RECOVERY_MARGIN_SECONDS = ProductionQueueConfigurationPolicy::MINIMUM_WORKER_RETRY_AFTER_MARGIN_SECONDS;

    public function queueForApproval(MarketStaff $staff): string
    {
        return $this->queueActivation($staff);
    }

    public function retry(MarketStaff $staff): string
    {
        if (! $staff->activation_required) {
            throw ValidationException::withMessages([
                'activation' => 'This Market Staff account does not require activation.',
            ]);
        }

        return $this->queueActivation($staff, force: true);
    }

    public function refreshAfterEmailChange(MarketStaff $staff): string
    {
        return $this->queueActivation($staff, force: true);
    }

    public function updateProfileContactDetails(
        MarketStaff $staff,
        ?string $email,
        ?string $contactNumber
    ): ?string {
        $change = DB::transaction(function () use ($staff, $email, $contactNumber): array {
            $lockedStaff = MarketStaff::query()
                ->whereKey($staff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();
            $emailChanged = $lockedStaff->email !== $email;

            if ($emailChanged && $lockedStaff->activation_required) {
                $this->coordinateEmailChange($lockedStaff, $email);
            }

            $lockedStaff->forceFill([
                'email' => $email,
                'contact_number' => $contactNumber,
            ])->save();

            return [
                'email_changed' => $emailChanged,
                'activation_required' => (bool) $lockedStaff->activation_required,
                'active' => $lockedStaff->status === 'Active',
            ];
        });

        if ($change['email_changed'] && $change['activation_required'] && $change['active']) {
            return $this->refreshAfterEmailChange($staff->refresh());
        }

        return null;
    }

    public function assertDeliveryRuntimeConfiguration(): void
    {
        $queueConfigurationPolicy = app(ProductionQueueConfigurationPolicy::class);
        $queueConfigurationPolicy->assertValid();

        $smtpTimeout = config('mail.mailers.smtp.timeout');
        if (
            ! (
                is_int($smtpTimeout)
                || (
                    is_string($smtpTimeout)
                    && preg_match('/\A\d+\z/', $smtpTimeout) === 1
                )
            )
            || (int) $smtpTimeout < 1
            || (int) $smtpTimeout > self::SMTP_TIMEOUT_SECONDS
        ) {
            throw new RuntimeException(
                'Activation email delivery requires an SMTP timeout between 1 and '.self::SMTP_TIMEOUT_SECONDS.' seconds.'
            );
        }

        $connectionName = (string) config('queue.default');
        $connection = config("queue.connections.{$connectionName}", []);
        if (! is_array($connection)) {
            throw new RuntimeException('Activation email delivery requires a valid queue connection.');
        }

        if (($connection['driver'] ?? null) === 'sync') {
            return;
        }

        $retryAfter = $connection['retry_after'] ?? null;
        if (! $queueConfigurationPolicy->isProductionDeployment()) {
            $queueConfigurationPolicy->assertActivationRetryAfterIsSafe($retryAfter);
        }

        if (! extension_loaded('pcntl')) {
            throw new RuntimeException(
                'Activation email queue workers require PCNTL so the '
                .self::JOB_TIMEOUT_SECONDS.'-second job timeout can be enforced.'
            );
        }
    }

    public function deliveryLeaseLifetimeSeconds(): int
    {
        $connectionName = (string) config('queue.default');
        $retryAfter = config("queue.connections.{$connectionName}.retry_after");

        return max(
            self::JOB_TIMEOUT_SECONDS + self::RECOVERY_MARGIN_SECONDS,
            is_numeric($retryAfter)
                ? (int) $retryAfter + self::RECOVERY_MARGIN_SECONDS
                : self::JOB_TIMEOUT_SECONDS + self::RECOVERY_MARGIN_SECONDS
        );
    }

    public function invalidateForEmailChange(MarketStaff $staff, ?string $newEmail): void
    {
        DB::transaction(function () use ($staff, $newEmail): void {
            $lockedStaff = MarketStaff::query()
                ->whereKey($staff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->coordinateEmailChange($lockedStaff, $newEmail);
        });
    }

    public function invalidateForDeactivation(MarketStaff $staff): bool
    {
        return DB::transaction(function () use ($staff): bool {
            $lockedStaff = MarketStaff::query()
                ->whereKey($staff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            $challenge = MarketStaffActivationToken::query()
                ->where('staff_id', $lockedStaff->staff_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedStaff->activation_required || ! $challenge || $challenge->consumed_at) {
                return true;
            }

            if ($this->hasActiveDeliveryLease($challenge)) {
                return false;
            }

            if (
                in_array($challenge->delivery_status, ['processing', 'sending'], true)
                && ! $this->recoverExpiredLease($challenge)
            ) {
                return false;
            }

            $this->invalidateChallenge($challenge);

            return true;
        });
    }

    public function claimDelivery(int $activationId, string $tokenHash): ?array
    {
        return DB::transaction(function () use ($activationId, $tokenHash): ?array {
            $activationStub = MarketStaffActivationToken::query()
                ->whereKey($activationId)
                ->first(['activation_id', 'staff_id']);

            if (! $activationStub) {
                return null;
            }

            $staff = MarketStaff::query()
                ->whereKey($activationStub->staff_id)
                ->lockForUpdate()
                ->first();
            $challenge = MarketStaffActivationToken::query()
                ->whereKey($activationId)
                ->where('staff_id', $activationStub->staff_id)
                ->lockForUpdate()
                ->first();

            if (! $staff || ! $challenge || ! hash_equals($challenge->token_hash, $tokenHash)) {
                return null;
            }

            if ($challenge->consumed_at || ! $staff->activation_required || $staff->status !== 'Active') {
                return null;
            }

            if (in_array($challenge->delivery_status, ['processing', 'sending'], true)) {
                if ($this->hasActiveDeliveryLease($challenge)) {
                    return null;
                }

                $wasSending = $challenge->delivery_status === 'sending';
                if (! $this->recoverExpiredLease($challenge) || $wasSending) {
                    return null;
                }
            }

            if (! $challenge->expires_at || $challenge->expires_at->lessThanOrEqualTo(now())) {
                $challenge->update([
                    'delivery_status' => 'expired',
                    ...$this->clearedLeaseValues(),
                    'last_delivery_error' => 'The activation link expired before delivery. An Admin can resend activation.',
                ]);

                return null;
            }

            if (
                $challenge->expires_at->lessThanOrEqualTo(
                    now()->addSeconds(self::JOB_TIMEOUT_SECONDS)
                )
            ) {
                $challenge->update([
                    'delivery_status' => 'failed',
                    ...$this->clearedLeaseValues(),
                    'last_delivery_error' => 'The activation link is too close to expiry for safe delivery. An Admin can resend activation.',
                ]);

                return null;
            }

            $recipient = (string) $staff->email;
            if (! filled($recipient) || ! filled($staff->username)) {
                $challenge->update([
                    'delivery_status' => 'failed',
                    ...$this->clearedLeaseValues(),
                    'last_delivery_error' => 'A current recipient email and username are required. An Admin can retry activation.',
                ]);

                return null;
            }

            if ($challenge->delivery_status !== 'queued') {
                return null;
            }

            $owner = (string) Str::uuid();
            $claimed = MarketStaffActivationToken::query()
                ->whereKey($activationId)
                ->where('token_hash', $tokenHash)
                ->where('delivery_status', 'queued')
                ->whereNull('consumed_at')
                ->whereNull('delivery_lease_owner')
                ->where('expires_at', '>', now()->addSeconds(self::JOB_TIMEOUT_SECONDS))
                ->update([
                    'delivery_status' => 'processing',
                    'delivery_attempts' => DB::raw('delivery_attempts + 1'),
                    'last_attempted_at' => now(),
                    'delivery_lease_owner' => $owner,
                    'delivery_lease_token_hash' => $tokenHash,
                    'delivery_lease_recipient' => $recipient,
                    'delivery_lease_expires_at' => now()->addSeconds(
                        $this->deliveryLeaseLifetimeSeconds()
                    ),
                    'updated_at' => now(),
                ]);

            if ($claimed !== 1) {
                return null;
            }

            return [
                'owner' => $owner,
                'email' => $recipient,
                'name' => $staff->full_name,
                'username' => $staff->username,
                'expires_at' => $challenge->expires_at,
            ];
        });
    }

    public function beginSmtpDelivery(
        int $activationId,
        string $tokenHash,
        string $owner,
        string $recipient
    ): bool {
        return $this->ownedLeaseQuery($activationId, $tokenHash, $owner, $recipient)
            ->where('delivery_status', 'processing')
            ->where('expires_at', '>', now()->addSeconds(self::JOB_TIMEOUT_SECONDS))
            ->update([
                'delivery_status' => 'sending',
                'delivery_lease_expires_at' => now()->addSeconds(
                    $this->deliveryLeaseLifetimeSeconds()
                ),
                'last_attempted_at' => now(),
                'updated_at' => now(),
            ]) === 1;
    }

    public function markDeliverySent(
        int $activationId,
        string $tokenHash,
        string $owner,
        string $recipient
    ): bool {
        return $this->ownedLeaseQuery($activationId, $tokenHash, $owner, $recipient)
            ->where('delivery_status', 'sending')
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->update([
                'delivery_status' => 'sent',
                'sent_at' => now(),
                'last_delivery_error' => null,
                ...$this->clearedLeaseValues(),
                'updated_at' => now(),
            ]) === 1;
    }

    public function markDeliveryUnconfirmed(
        int $activationId,
        string $tokenHash,
        string $owner,
        string $recipient,
        string $message
    ): bool {
        return $this->ownedLeaseQuery($activationId, $tokenHash, $owner, $recipient)
            ->where('delivery_status', 'sending')
            ->whereNull('consumed_at')
            ->update([
                'delivery_status' => 'unconfirmed',
                'last_delivery_error' => $message,
                ...$this->clearedLeaseValues(),
                'updated_at' => now(),
            ]) === 1;
    }

    public function markDeliveryFailedWithoutLease(int $activationId, string $tokenHash): bool
    {
        return MarketStaffActivationToken::query()
            ->whereKey($activationId)
            ->where('token_hash', $tokenHash)
            ->where('delivery_status', 'queued')
            ->whereNull('delivery_lease_owner')
            ->update([
                'delivery_status' => 'failed',
                'last_delivery_error' => 'Activation email could not be delivered. An Admin can retry activation.',
                'updated_at' => now(),
            ]) === 1;
    }

    public function releaseBeforeSmtp(
        int $activationId,
        string $tokenHash,
        string $owner,
        string $recipient,
        bool $willRetry
    ): bool {
        return $this->ownedLeaseQuery($activationId, $tokenHash, $owner, $recipient)
            ->where('delivery_status', 'processing')
            ->update([
                'delivery_status' => $willRetry ? 'queued' : 'failed',
                'last_delivery_error' => 'Email delivery could not start. An Admin can retry activation.',
                ...$this->clearedLeaseValues(),
                'updated_at' => now(),
            ]) === 1;
    }

    private function ownedLeaseQuery(
        int $activationId,
        string $tokenHash,
        string $owner,
        string $recipient
    ) {
        return MarketStaffActivationToken::query()
            ->whereKey($activationId)
            ->where('token_hash', $tokenHash)
            ->where('delivery_lease_owner', $owner)
            ->where('delivery_lease_token_hash', $tokenHash)
            ->where('delivery_lease_recipient', $recipient)
            ->where('delivery_lease_expires_at', '>', now())
            ->whereExists(function ($query) use ($recipient): void {
                $query->selectRaw('1')
                    ->from('market_staff')
                    ->whereColumn(
                        'market_staff.staff_id',
                        'market_staff_activation_tokens.staff_id'
                    )
                    ->where('market_staff.email', $recipient)
                    ->where('market_staff.status', 'Active')
                    ->where('market_staff.activation_required', true);
            });
    }

    private function coordinateEmailChange(MarketStaff $lockedStaff, ?string $newEmail): void
    {
        if (! $lockedStaff->activation_required || $lockedStaff->email === $newEmail) {
            return;
        }

        $challenge = MarketStaffActivationToken::query()
            ->where('staff_id', $lockedStaff->staff_id)
            ->lockForUpdate()
            ->first();

        if (! $challenge || $challenge->consumed_at) {
            return;
        }

        if ($this->hasActiveDeliveryLease($challenge)) {
            throw ValidationException::withMessages([
                'email' => 'The activation email is currently being delivered. Try changing the email address after delivery completes.',
            ]);
        }

        if (
            in_array($challenge->delivery_status, ['processing', 'sending'], true)
            && ! $this->recoverExpiredLease($challenge)
        ) {
            throw ValidationException::withMessages([
                'email' => 'The activation email is currently being delivered. Try changing the email address after delivery completes.',
            ]);
        }

        $this->invalidateChallenge($challenge);
    }

    private function hasActiveDeliveryLease(MarketStaffActivationToken $challenge): bool
    {
        return in_array($challenge->delivery_status, ['processing', 'sending'], true)
            && filled($challenge->delivery_lease_owner)
            && $challenge->delivery_lease_expires_at?->isFuture() === true;
    }

    private function recoverExpiredLease(
        MarketStaffActivationToken $challenge
    ): bool {
        if (! in_array($challenge->delivery_status, ['processing', 'sending'], true)) {
            return false;
        }

        if ($this->hasActiveDeliveryLease($challenge)) {
            return false;
        }

        $wasSending = $challenge->delivery_status === 'sending';
        $query = MarketStaffActivationToken::query()
            ->whereKey($challenge->activation_id)
            ->where('token_hash', $challenge->token_hash)
            ->where('delivery_status', $challenge->delivery_status);

        foreach ([
            'delivery_lease_owner',
            'delivery_lease_token_hash',
            'delivery_lease_recipient',
        ] as $column) {
            $value = $challenge->getAttribute($column);
            $query = $value === null
                ? $query->whereNull($column)
                : $query->where($column, $value);
        }

        $leaseExpiresAt = $challenge->delivery_lease_expires_at;
        $query = $leaseExpiresAt
            ? $query->where('delivery_lease_expires_at', '<=', now())
            : $query->whereNull('delivery_lease_expires_at');

        $updated = $query->update([
            'delivery_status' => $wasSending ? 'unconfirmed' : 'queued',
            'last_delivery_error' => $wasSending
                ? 'Delivery outcome could not be confirmed after the lease expired or ownership was lost. Resend activation to issue a fresh link.'
                : null,
            ...$this->clearedLeaseValues(),
            'updated_at' => now(),
        ]);

        if ($updated !== 1) {
            return false;
        }

        $challenge->refresh();

        return true;
    }

    private function invalidateChallenge(MarketStaffActivationToken $challenge): void
    {
        $challenge->update([
            'delivery_status' => 'invalidated',
            'sent_at' => null,
            'last_delivery_error' => 'Activation link invalidated after staff account details changed.',
            ...$this->clearedLeaseValues(),
        ]);
    }

    private function clearedLeaseValues(): array
    {
        return [
            'delivery_lease_owner' => null,
            'delivery_lease_token_hash' => null,
            'delivery_lease_recipient' => null,
            'delivery_lease_expires_at' => null,
        ];
    }

    public function findValidChallenge(string $token): ?MarketStaffActivationToken
    {
        return MarketStaffActivationToken::query()
            ->with('staff')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('consumed_at')
            ->where('delivery_status', 'sent')
            ->where('expires_at', '>', now())
            ->whereHas('staff', function ($query): void {
                $query->where('status', 'Active')
                    ->where('activation_required', true);
            })
            ->first();
    }

    public function activate(string $token, string $password): bool
    {
        $tokenHash = hash('sha256', $token);
        $challengeStub = MarketStaffActivationToken::query()
            ->where('token_hash', $tokenHash)
            ->first(['activation_id', 'staff_id']);

        if (! $challengeStub) {
            return false;
        }

        return DB::transaction(function () use ($challengeStub, $tokenHash, $password): bool {
            $staff = MarketStaff::query()
                ->whereKey($challengeStub->staff_id)
                ->lockForUpdate()
                ->first();

            if (
                ! $staff
                || $staff->status !== 'Active'
                || ! $staff->activation_required
            ) {
                return false;
            }

            $challenge = MarketStaffActivationToken::query()
                ->whereKey($challengeStub->activation_id)
                ->where('staff_id', $staff->staff_id)
                ->lockForUpdate()
                ->first();

            if (
                ! $challenge
                || ! hash_equals($challenge->token_hash, $tokenHash)
                || $challenge->consumed_at
                || $challenge->delivery_status !== 'sent'
                || ! $challenge->expires_at
                || $challenge->expires_at->isPast()
            ) {
                return false;
            }

            $staff->forceFill([
                'password_hash' => Hash::make($password),
                'activation_required' => false,
                'activated_at' => now(),
                'must_change_password' => false,
            ])->save();

            $challenge->update([
                'consumed_at' => now(),
                'delivery_status' => 'consumed',
                'last_delivery_error' => null,
            ]);

            return true;
        });
    }

    private function queueActivation(
        MarketStaff $staff,
        bool $force = false
    ): string {
        $this->assertDeliveryRuntimeConfiguration();

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        $activationId = DB::transaction(function () use (
            $staff,
            $force,
            $tokenHash
        ): ?int {
            $lockedStaff = MarketStaff::query()
                ->whereKey($staff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedStaff->activation_required) {
                throw ValidationException::withMessages([
                    'activation' => 'The account activation flag is not set.',
                ]);
            }

            if ($lockedStaff->status !== 'Active') {
                throw ValidationException::withMessages([
                    'activation' => 'Only approved, active Staff accounts can receive an activation email.',
                ]);
            }

            if (! filled($lockedStaff->email) || ! filled($lockedStaff->username)) {
                throw ValidationException::withMessages([
                    'activation' => 'A registered email address and username are required to activate this account.',
                ]);
            }

            $challenge = MarketStaffActivationToken::query()
                ->where('staff_id', $lockedStaff->staff_id)
                ->lockForUpdate()
                ->first();

            if ($challenge && in_array($challenge->delivery_status, ['processing', 'sending'], true)) {
                if ($this->hasActiveDeliveryLease($challenge)) {
                    return null;
                }

                if (! $this->recoverExpiredLease($challenge)) {
                    return null;
                }
            }

            if (
                $challenge
                && $challenge->delivery_status === 'sent'
                && $challenge->expires_at?->isFuture()
                && ! $force
            ) {
                return null;
            }

            $values = [
                'token_hash' => $tokenHash,
                'expires_at' => now()->addHours(self::TOKEN_LIFETIME_HOURS),
                'sent_at' => null,
                'consumed_at' => null,
                'delivery_status' => 'queued',
                'delivery_attempts' => 0,
                'last_attempted_at' => now(),
                'last_delivery_error' => null,
                ...$this->clearedLeaseValues(),
            ];

            if ($challenge) {
                $challenge->update($values);

                return (int) $challenge->activation_id;
            }

            return (int) MarketStaffActivationToken::query()->create([
                'staff_id' => $lockedStaff->staff_id,
                ...$values,
            ])->activation_id;
        });

        if (! $activationId) {
            return 'in_progress';
        }

        try {
            SendMarketStaffActivationEmail::dispatch($activationId, $token);
        } catch (Throwable $exception) {
            MarketStaffActivationToken::query()
                ->whereKey($activationId)
                ->where('token_hash', $tokenHash)
                ->where('delivery_status', 'queued')
                ->whereNull('delivery_lease_owner')
                ->update([
                    'delivery_status' => 'unconfirmed',
                    'last_delivery_error' => 'The activation delivery could not be confirmed. An Admin can resend activation with a fresh link.',
                    'updated_at' => now(),
                ]);

            Log::warning('Market Staff activation email dispatch or delivery failed.', [
                'activation_id' => $activationId,
                'exception' => $exception::class,
            ]);

            return MarketStaffActivationToken::query()
                ->whereKey($activationId)
                ->where('token_hash', $tokenHash)
                ->value('delivery_status') ?? 'unconfirmed';
        }

        return MarketStaffActivationToken::query()
            ->whereKey($activationId)
            ->value('delivery_status') ?? 'not_queued';
    }
}
