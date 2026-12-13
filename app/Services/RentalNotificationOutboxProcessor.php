<?php

namespace App\Services;

use App\Mail\AdminEventNotificationMail;
use App\Mail\RentalPaymentNotificationMail;
use App\Models\DelinquencyCase;
use App\Models\InstallmentScheduleItem;
use App\Models\RentalAdminEmailDelivery;
use App\Models\RentalNotificationDelivery;
use App\Models\Reservation;
use App\Models\VendorAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class RentalNotificationOutboxProcessor
{
    private const REVALIDATED_INSTALLMENT_EVENT_TYPES = [
        'reminder_7_days',
        'due_date',
        'overdue',
        'grace_expired',
    ];

    private const EMAIL_RETRY_MINUTES = 60;

    private const DEFAULT_BATCH_SIZE = 20;

    private const MAX_BATCH_SIZE = 100;

    public function processBatch(int $limit = self::DEFAULT_BATCH_SIZE): array
    {
        if ($limit < 2 || $limit > self::MAX_BATCH_SIZE) {
            throw new \InvalidArgumentException('Outbox batch size must be between 2 and 100.');
        }

        $stats = $this->emptyStats();
        $vendorCapacity = intdiv($limit + 1, 2);
        $adminCapacity = intdiv($limit, 2);

        $vendorRecovered = $this->recoverExpiredAttempts(
            'rental_notification_deliveries',
            $vendorCapacity,
            $stats
        );
        $vendorCapacity -= $vendorRecovered;

        $legacyRecovered = $this->recoverLegacyVendorFailures(
            $vendorCapacity,
            $stats
        );
        $vendorCapacity -= $legacyRecovered;

        $adminRecovered = $this->recoverExpiredAttempts(
            'rental_admin_email_deliveries',
            $adminCapacity,
            $stats
        );
        $adminCapacity -= $adminRecovered;

        $vendorProcessed = $this->processVendorDeliveries($vendorCapacity, $stats);
        $adminProcessed = $this->processAdminDeliveries($adminCapacity, $stats);

        $remaining = $limit
            - $vendorRecovered
            - $legacyRecovered
            - $adminRecovered
            - $vendorProcessed
            - $adminProcessed;

        if ($remaining > 0) {
            $additionalVendorProcessed = $this->processVendorDeliveries($remaining, $stats);
            $remaining -= $additionalVendorProcessed;
        }

        if ($remaining > 0) {
            $this->processAdminDeliveries($remaining, $stats);
        }

        return $stats;
    }

    private function processVendorDeliveries(int $capacity, array &$stats): int
    {
        if ($capacity <= 0) {
            return 0;
        }

        $processed = 0;
        $deliveryIds = $this->eligibleIds(
            'rental_notification_deliveries',
            self::MAX_BATCH_SIZE
        );

        foreach ($deliveryIds as $deliveryId) {
            if ($processed >= $capacity) {
                break;
            }

            $processedBefore = $stats['processed'];
            $this->processVendorDeliveryAttempt((int) $deliveryId, $stats);
            $processed += $stats['processed'] - $processedBefore;
        }

        return $processed;
    }

    private function processAdminDeliveries(int $capacity, array &$stats): int
    {
        if ($capacity <= 0) {
            return 0;
        }

        $processed = 0;
        $deliveryIds = $this->eligibleIds(
            'rental_admin_email_deliveries',
            self::MAX_BATCH_SIZE
        );

        foreach ($deliveryIds as $deliveryId) {
            if ($processed >= $capacity) {
                break;
            }

            $processedBefore = $stats['processed'];
            $this->processAdminDeliveryAttempt((int) $deliveryId, $stats);
            $processed += $stats['processed'] - $processedBefore;
        }

        return $processed;
    }

    public function processPaymentNotifications(int $paymentId): array
    {
        $stats = $this->emptyStats();
        $vendorDeliveryId = RentalNotificationDelivery::query()
            ->where('event_key', "payment:{$paymentId}:recorded")
            ->where('payment_id', $paymentId)
            ->value('id');

        if ($vendorDeliveryId) {
            $this->processVendorDeliveryAttempt((int) $vendorDeliveryId, $stats);
        }

        RentalAdminEmailDelivery::query()
            ->where('payment_id', $paymentId)
            ->orderBy('id')
            ->limit(self::MAX_BATCH_SIZE - ($vendorDeliveryId ? 1 : 0))
            ->pluck('id')
            ->each(fn ($id) => $this->processAdminDeliveryAttempt((int) $id, $stats));

        return $stats;
    }

    public function processVendorDeliveryById(int $deliveryId): array
    {
        $stats = $this->emptyStats();
        $this->processVendorDeliveryAttempt($deliveryId, $stats);

        return $stats;
    }

    private function emptyStats(): array
    {
        return [
            'processed' => 0,
            'sent' => 0,
            'failed' => 0,
            'unconfirmed' => 0,
            'recovered' => 0,
        ];
    }

    private function eligibleIds(string $table, int $limit): array
    {
        $retryBefore = now()->subMinutes(self::EMAIL_RETRY_MINUTES);

        $query = DB::table($table)
            ->whereNull('email_sent_at')
            ->whereNull('email_lease_owner')
            ->where(function ($query) use ($retryBefore): void {
                $query->where(function ($pending) use ($retryBefore): void {
                    $pending->where('email_status', 'pending')
                        ->where(function ($lastAttempt) use ($retryBefore): void {
                            $lastAttempt->whereNull('email_last_attempt_at')
                                ->orWhere('email_last_attempt_at', '<=', $retryBefore);
                        });
                })
                    ->orWhere(function ($retry) use ($retryBefore): void {
                        $retry->where('email_status', 'failed')
                            ->where(function ($lastAttempt) use ($retryBefore): void {
                                $lastAttempt->whereNull('email_last_attempt_at')
                                    ->orWhere('email_last_attempt_at', '<=', $retryBefore);
                            });
                    });
            });

        if ($table === 'rental_notification_deliveries') {
            $query->whereExists(function ($account): void {
                $account->selectRaw('1')
                    ->from('vendor_accounts')
                    ->whereColumn(
                        'vendor_accounts.vendor_id',
                        'rental_notification_deliveries.vendor_id'
                    )
                    ->whereNotNull('vendor_accounts.email_verified_at');
            });
        }

        return $query->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    private function processVendorDeliveryAttempt(int $deliveryId, array &$stats): void
    {
        $attempt = $this->claimVendorDelivery($deliveryId);

        if ($attempt === null) {
            return;
        }

        $stats['processed']++;
        try {
            $mailable = new RentalPaymentNotificationMail(
                mailTitle: (string) ($attempt['payload']['title'] ?? ''),
                mailMessage: (string) ($attempt['payload']['message'] ?? ''),
            );
            $pendingMail = Mail::to($attempt['recipient']);
        } catch (Throwable $exception) {
            if ($this->markPreSmtpFailure(
                'rental_notification_deliveries',
                $deliveryId,
                $attempt['owner'],
                $exception
            )) {
                $stats['failed']++;
            }

            return;
        }

        $authorization = $this->authorizeVendorSmtp(
            $deliveryId,
            $attempt['owner'],
            $attempt['recipient']
        );
        if ($authorization !== 'authorized') {
            if ($authorization === 'failed') {
                $stats['failed']++;
            }

            return;
        }

        try {
            $pendingMail->send($mailable);
        } catch (Throwable $exception) {
            $this->markUnconfirmed(
                'rental_notification_deliveries',
                $deliveryId,
                $attempt['owner'],
                $exception
            );
            $stats['unconfirmed']++;
            $stats['failed']++;
            Log::warning('Vendor payment notification SMTP outcome is unconfirmed.', [
                'delivery_id' => $deliveryId,
                'exception' => $exception::class,
            ]);

            return;
        }

        if ($this->markSent(
            'rental_notification_deliveries',
            $deliveryId,
            $attempt['owner']
        )) {
            $stats['sent']++;

            return;
        }

        $stats['unconfirmed']++;
        $stats['failed']++;
        Log::warning('Vendor notification returned from SMTP after losing its delivery lease.', [
            'delivery_id' => $deliveryId,
        ]);
    }

    private function processAdminDeliveryAttempt(int $deliveryId, array &$stats): void
    {
        $attempt = $this->claimAdminDelivery($deliveryId);

        if ($attempt === null) {
            return;
        }

        $stats['processed']++;
        $payload = $attempt['payload'];
        try {
            $mailable = new AdminEventNotificationMail(
                notificationTitle: (string) ($payload['subject'] ?? ''),
                notificationMessage: (string) ($payload['message'] ?? ''),
                actionLabel: (string) ($payload['action_label'] ?? ''),
                actionUrl: (string) ($payload['action_url'] ?? ''),
            );
            $pendingMail = Mail::to($attempt['recipient']);
        } catch (Throwable $exception) {
            if ($this->markPreSmtpFailure(
                'rental_admin_email_deliveries',
                $deliveryId,
                $attempt['owner'],
                $exception
            )) {
                $stats['failed']++;
            }

            return;
        }

        if (! $this->ownsLiveLease(
            'rental_admin_email_deliveries',
            $deliveryId,
            $attempt['owner']
        )) {
            return;
        }

        try {
            $pendingMail->send($mailable);
        } catch (Throwable $exception) {
            $this->markUnconfirmed(
                'rental_admin_email_deliveries',
                $deliveryId,
                $attempt['owner'],
                $exception
            );
            $stats['unconfirmed']++;
            $stats['failed']++;
            Log::warning('Admin payment notification SMTP outcome is unconfirmed.', [
                'delivery_id' => $deliveryId,
                'exception' => $exception::class,
            ]);

            return;
        }

        if ($this->markSent(
            'rental_admin_email_deliveries',
            $deliveryId,
            $attempt['owner']
        )) {
            $stats['sent']++;

            return;
        }

        $stats['unconfirmed']++;
        $stats['failed']++;
        Log::warning('Admin notification returned from SMTP after losing its delivery lease.', [
            'delivery_id' => $deliveryId,
        ]);
    }

    private function claimVendorDelivery(int $deliveryId): ?array
    {
        return DB::transaction(function () use ($deliveryId): ?array {
            $delivery = RentalNotificationDelivery::query()
                ->whereKey($deliveryId)
                ->lockForUpdate()
                ->first();

            if (! $delivery || ! $this->canClaim($delivery)) {
                return null;
            }

            $account = VendorAccount::query()
                ->where('vendor_id', $delivery->vendor_id)
                ->whereNotNull('email_verified_at')
                ->first();

            if (! $account) {
                $delivery->email_last_error = 'No verified vendor account email is available.';
                $delivery->save();

                return null;
            }

            if (filter_var($account->email, FILTER_VALIDATE_EMAIL) === false) {
                $delivery->email_last_attempt_at = now();
                $delivery->email_last_error = 'The verified vendor account email address is invalid.';
                $delivery->email_lease_owner = null;
                $delivery->email_lease_expires_at = null;
                $delivery->email_smtp_started_at = null;
                $delivery->save();

                return null;
            }

            return $this->claim(
                $delivery,
                $account->email,
                $this->withScheduledInstallmentEffectiveDate($delivery)
            );
        });
    }

    private function claimAdminDelivery(int $deliveryId): ?array
    {
        return DB::transaction(function () use ($deliveryId): ?array {
            $delivery = RentalAdminEmailDelivery::query()
                ->whereKey($deliveryId)
                ->lockForUpdate()
                ->first();

            if (! $delivery || ! $this->canClaim($delivery)) {
                return null;
            }

            if (filter_var($delivery->recipient_email, FILTER_VALIDATE_EMAIL) === false) {
                $delivery->email_last_attempt_at = now();
                $delivery->email_last_error = 'The Admin recipient email address is invalid.';
                $delivery->save();

                return null;
            }

            return $this->claim($delivery, $delivery->recipient_email, $delivery->payload);
        });
    }

    private function canClaim(
        RentalNotificationDelivery|RentalAdminEmailDelivery $delivery
    ): bool {
        if (
            $delivery->email_sent_at
            || $delivery->email_status === 'sent'
            || $delivery->email_status === 'sending'
            || $delivery->email_status === 'unconfirmed'
            || $delivery->email_lease_owner !== null
        ) {
            return false;
        }

        if (! in_array($delivery->email_status, ['pending', 'failed'], true)) {
            return false;
        }

        return ! $delivery->email_last_attempt_at
            || $delivery->email_last_attempt_at->lte(
                now()->subMinutes(self::EMAIL_RETRY_MINUTES)
            );
    }

    private function claim(
        RentalNotificationDelivery|RentalAdminEmailDelivery $delivery,
        string $recipient,
        array $payload
    ): array {
        $owner = (string) Str::uuid();
        $delivery->email_status = 'sending';
        $delivery->email_lease_owner = $owner;
        $delivery->email_lease_expires_at = now()->addSeconds($this->leaseSeconds());
        $delivery->email_smtp_started_at = null;
        $delivery->email_attempts++;
        $delivery->email_last_attempt_at = now();
        $delivery->email_last_error = null;

        if ($delivery instanceof RentalNotificationDelivery) {
            $delivery->email_recipient = $recipient;
        }

        $delivery->save();

        return [
            'owner' => $owner,
            'recipient' => $recipient,
            'payload' => $payload,
        ];
    }

    private function authorizeVendorSmtp(
        int $deliveryId,
        string $owner,
        string $recipient
    ): string {
        return DB::transaction(function () use (
            $deliveryId,
            $owner,
            $recipient
        ): string {
            $candidate = RentalNotificationDelivery::query()
                ->whereKey($deliveryId)
                ->first();

            if (! $candidate) {
                return 'lost';
            }

            $case = null;
            if ($candidate->event_type === 'grace_expired') {
                $caseId = (int) ($candidate->payload['related_record_id'] ?? 0);
                if ($caseId > 0) {
                    $case = DelinquencyCase::query()
                        ->whereKey($caseId)
                        ->lockForUpdate()
                        ->first();
                }
            }

            $reservation = null;
            $schedule = null;
            $item = null;
            if ($this->isRevalidatedInstallmentNotice($candidate)) {
                if ($candidate->installment_id === null) {
                    $initialItem = null;
                } else {
                    $initialItem = InstallmentScheduleItem::query()
                        ->whereKey($candidate->installment_id)
                        ->first();
                }
                if ($initialItem) {
                    $reservationId = (int) $initialItem->schedule()
                        ->value('reservation_id');
                    if ($reservationId > 0) {
                        $reservation = Reservation::query()
                            ->whereKey($reservationId)
                            ->lockForUpdate()
                            ->first();
                    }
                    $schedule = $initialItem->schedule()
                        ->lockForUpdate()
                        ->first();
                    $item = InstallmentScheduleItem::query()
                        ->whereKey($candidate->installment_id)
                        ->lockForUpdate()
                        ->first();
                }
            }

            $delivery = RentalNotificationDelivery::query()
                ->whereKey($deliveryId)
                ->lockForUpdate()
                ->first();

            if (! $delivery || ! $this->hasLiveLease($delivery, $owner)) {
                return 'lost';
            }

            if ($this->isRevalidatedInstallmentNotice($delivery)) {
                $currentReservationId = (int) ($schedule?->reservation_id ?? 0);
                $reservationVendorMismatch = $reservation !== null
                    && (int) $reservation->vendor_id !== (int) $delivery->vendor_id;
                $caseVendorMismatch = $delivery->event_type === 'grace_expired'
                    && $case !== null
                    && $reservation !== null
                    && (
                        (int) $case->vendor_id !== (int) $delivery->vendor_id
                        || (int) $case->vendor_id !== (int) $reservation->vendor_id
                    );
                $caseIsEligible = $delivery->event_type !== 'grace_expired'
                    || (
                        $case !== null
                        && $case->case_status !== 'Resolved'
                        && (int) $case->installment_id === (int) $delivery->installment_id
                        && $reservation !== null
                        && (int) $case->reservation_id === (int) $reservation->reservation_id
                        && (int) $case->vendor_id === (int) $delivery->vendor_id
                        && (int) $case->vendor_id === (int) $reservation->vendor_id
                    );
                if (
                    ! $reservation
                    || ! $schedule
                    || ! $item
                    || (int) $candidate->installment_id !== (int) $delivery->installment_id
                    || (int) $item->schedule_id !== (int) $schedule->schedule_id
                    || $currentReservationId !== (int) $reservation->reservation_id
                    || $reservationVendorMismatch
                    || $caseVendorMismatch
                    || ! $this->isEligibleInstallmentNotice($reservation, $item)
                    || ! $caseIsEligible
                ) {
                    if ($case && $case->case_status === 'Resolved') {
                        $reason = 'The delinquency case was resolved before SMTP started.';
                    } elseif ($reservationVendorMismatch || $caseVendorMismatch) {
                        $reason = 'Reservation/vendor ownership mismatch before SMTP started.';
                    } elseif ($item && $item->outstanding_balance <= 0) {
                        $reason = 'Installment was fully paid before SMTP started.';
                    } else {
                        $reason = 'The installment reservation is no longer eligible for scheduled notices.';
                    }

                    $this->suppressScheduledEmail($delivery, $reason);

                    return 'suppressed';
                }
            }

            $account = VendorAccount::query()
                ->where('vendor_id', $delivery->vendor_id)
                ->whereNotNull('email_verified_at')
                ->lockForUpdate()
                ->first();

            if (
                ! $account
                || $account->email !== $recipient
                || filter_var($account->email, FILTER_VALIDATE_EMAIL) === false
            ) {
                $this->setRetryableFailure(
                    $delivery,
                    'PRE_SMTP: Vendor verified email changed or became unavailable before SMTP started.'
                );

                return 'failed';
            }

            $delivery->email_smtp_started_at = now();
            $delivery->save();

            return 'authorized';
        });
    }

    private function isRevalidatedInstallmentNotice(
        RentalNotificationDelivery $delivery
    ): bool {
        return in_array(
            $delivery->event_type,
            self::REVALIDATED_INSTALLMENT_EVENT_TYPES,
            true
        );
    }

    private function isEligibleInstallmentNotice(
        Reservation $reservation,
        InstallmentScheduleItem $item
    ): bool {
        return $reservation->contract_finalization_status === Reservation::CONTRACT_FINALIZED
            && in_array($reservation->reservation_status, ['Confirmed', 'Completed'], true)
            && $item->outstanding_balance > 0;
    }

    private function suppressScheduledEmail(
        RentalNotificationDelivery $delivery,
        string $reason
    ): void {
        $delivery->email_status = 'suppressed';
        $delivery->email_last_attempt_at = now();
        $delivery->email_last_error = 'SUPPRESSED_PRE_SMTP: '.$reason;
        $delivery->email_lease_owner = null;
        $delivery->email_lease_expires_at = null;
        $delivery->email_smtp_started_at = null;
        $delivery->save();
    }

    private function withScheduledInstallmentEffectiveDate(
        RentalNotificationDelivery $delivery
    ): array {
        $payload = $delivery->payload;

        if (! $this->isRevalidatedInstallmentNotice($delivery)) {
            return $payload;
        }

        $message = $payload['message'] ?? null;
        if (! is_string($message)) {
            throw new \RuntimeException(
                'A scheduled installment notification payload has no message.'
            );
        }

        $effectiveDatePrefix =
            'The installment status and payment amounts in this notice are as of ';
        if (Str::contains($message, $effectiveDatePrefix)) {
            return $payload;
        }

        $effectiveDate = $delivery->created_at?->format('M d, Y')
            ?? now()->format('M d, Y');
        $payload['message'] = rtrim($message).' '.$effectiveDatePrefix
            .$effectiveDate.'. Please check your current balance before paying.';
        $delivery->payload = $payload;
        $delivery->save();

        return $payload;
    }

    private function ownsLiveLease(string $table, int $id, string $owner): bool
    {
        return DB::transaction(function () use ($table, $id, $owner): bool {
            $delivery = $this->deliveryQuery($table, $id)->lockForUpdate()->first();

            if (! $delivery || ! $this->hasLiveLease($delivery, $owner)) {
                return false;
            }

            $delivery->email_smtp_started_at = now();
            $delivery->save();

            return true;
        });
    }

    private function hasLiveLease(
        RentalNotificationDelivery|RentalAdminEmailDelivery $delivery,
        string $owner
    ): bool {
        return $delivery->email_status === 'sending'
            && $delivery->email_lease_owner === $owner
            && $delivery->email_lease_expires_at !== null
            && $delivery->email_lease_expires_at->gt(now())
            && $delivery->email_smtp_started_at === null;
    }

    private function markPreSmtpFailure(
        string $table,
        int $id,
        string $owner,
        Throwable $exception
    ): bool {
        return DB::transaction(function () use ($table, $id, $owner, $exception): bool {
            $delivery = $this->deliveryQuery($table, $id)->lockForUpdate()->first();

            if (! $delivery || ! $this->hasLiveLease($delivery, $owner)) {
                return false;
            }

            $this->setRetryableFailure($delivery, 'PRE_SMTP: '.$exception::class);

            return true;
        });
    }

    private function setRetryableFailure(
        RentalNotificationDelivery|RentalAdminEmailDelivery $delivery,
        string $error
    ): void {
        $delivery->email_status = 'failed';
        $delivery->email_last_error = $error;
        $delivery->email_lease_owner = null;
        $delivery->email_lease_expires_at = null;
        $delivery->email_smtp_started_at = null;
        $delivery->save();
    }

    private function markUnconfirmed(
        string $table,
        int $id,
        string $owner,
        Throwable $exception
    ): void {
        DB::transaction(function () use ($table, $id, $owner, $exception): void {
            $delivery = $this->deliveryQuery($table, $id)->lockForUpdate()->first();

            if (
                ! $delivery
                || ! $this->hasLiveLeaseAfterSmtpStart($delivery, $owner)
            ) {
                return;
            }

            $delivery->email_status = 'unconfirmed';
            $delivery->email_last_error = 'SMTP outcome unknown: '.$exception::class;
            $delivery->email_lease_owner = null;
            $delivery->email_lease_expires_at = null;
            $delivery->save();
        });
    }

    private function markSent(string $table, int $id, string $owner): bool
    {
        return DB::transaction(function () use ($table, $id, $owner): bool {
            $delivery = $this->deliveryQuery($table, $id)->lockForUpdate()->first();

            if (
                ! $delivery
                || ! $this->hasLiveLeaseAfterSmtpStart($delivery, $owner)
            ) {
                return false;
            }

            $delivery->email_status = 'sent';
            $delivery->email_sent_at = now();
            $delivery->email_last_error = null;
            $delivery->email_lease_owner = null;
            $delivery->email_lease_expires_at = null;
            $delivery->save();

            return true;
        });
    }

    private function hasLiveLeaseAfterSmtpStart(
        RentalNotificationDelivery|RentalAdminEmailDelivery $delivery,
        string $owner
    ): bool {
        return $delivery->email_status === 'sending'
            && $delivery->email_lease_owner === $owner
            && $delivery->email_lease_expires_at !== null
            && $delivery->email_lease_expires_at->gt(now())
            && $delivery->email_smtp_started_at !== null;
    }

    private function recoverExpiredAttempts(
        string $table,
        int $limit,
        array &$stats
    ): int {
        $now = now();
        $ids = DB::table($table)
            ->where('email_status', 'sending')
            ->where(function ($query) use ($now): void {
                $query->whereNull('email_lease_owner')
                    ->orWhereNull('email_lease_expires_at')
                    ->orWhere('email_lease_expires_at', '<=', $now);
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $recovered = 0;
        foreach ($ids as $id) {
            $state = DB::transaction(function () use ($table, $id): ?string {
                $delivery = $this->deliveryQuery($table, (int) $id)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $delivery
                    || $delivery->email_status !== 'sending'
                    || (
                        $delivery->email_lease_owner !== null
                        && $delivery->email_lease_expires_at !== null
                        && $delivery->email_lease_expires_at->gt(now())
                    )
                ) {
                    return null;
                }

                $legacyOwnerMissing = $delivery->email_lease_owner === null
                    || $delivery->email_lease_expires_at === null;
                $state = ! $legacyOwnerMissing && $delivery->email_smtp_started_at === null
                    ? 'failed'
                    : 'unconfirmed';

                $delivery->email_status = $state;
                $delivery->email_last_error = $state === 'failed'
                    ? 'PRE_SMTP: lease expired before SMTP started.'
                    : 'SMTP outcome unknown after an expired or ownerless lease.';
                $delivery->email_lease_owner = null;
                $delivery->email_lease_expires_at = null;
                $delivery->save();

                return $state;
            });

            if ($state !== null) {
                $recovered++;
                $stats['recovered']++;
                if ($state === 'unconfirmed') {
                    $stats['unconfirmed']++;
                    $stats['failed']++;
                }
            }
        }

        return $recovered;
    }

    private function recoverLegacyVendorFailures(int $limit, array &$stats): int
    {
        if ($limit <= 0) {
            return 0;
        }

        $ids = RentalNotificationDelivery::query()
            ->where('email_status', 'failed')
            ->whereNull('email_lease_owner')
            ->whereNull('email_smtp_started_at')
            ->where(function ($query): void {
                $query->whereNull('email_last_error')
                    ->orWhere('email_last_error', '<>', 'The verified vendor account email address is invalid.')
                    ->where('email_last_error', 'not like', 'PRE_SMTP:%');
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $recovered = 0;
        foreach ($ids as $id) {
            $updated = RentalNotificationDelivery::query()
                ->whereKey($id)
                ->where('email_status', 'failed')
                ->whereNull('email_lease_owner')
                ->whereNull('email_smtp_started_at')
                ->update([
                    'email_status' => 'unconfirmed',
                    'email_last_error' => 'Legacy SMTP outcome unknown; manual review required.',
                    'updated_at' => now(),
                ]);

            if ($updated > 0) {
                $recovered++;
                $stats['recovered']++;
                $stats['unconfirmed']++;
                $stats['failed']++;
            }
        }

        return $recovered;
    }

    private function deliveryQuery(string $table, int $id): \Illuminate\Database\Eloquent\Builder
    {
        return match ($table) {
            'rental_notification_deliveries' => RentalNotificationDelivery::query()->whereKey($id),
            'rental_admin_email_deliveries' => RentalAdminEmailDelivery::query()->whereKey($id),
            default => throw new \InvalidArgumentException('Unsupported notification delivery table.'),
        };
    }

    private function leaseSeconds(): int
    {
        return max(120, (int) config('mail.mailers.smtp.timeout', 20) + 60);
    }
}
