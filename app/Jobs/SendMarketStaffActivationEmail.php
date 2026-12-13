<?php

namespace App\Jobs;

use App\Mail\MarketStaffActivationMail;
use App\Services\MarketStaffActivationService;
use App\Support\MailTransportPolicy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendMarketStaffActivationEmail implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = MarketStaffActivationService::JOB_TIMEOUT_SECONDS;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly int $activationId,
        public readonly string $token
    ) {}

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(
        MailTransportPolicy $mailTransportPolicy,
        MarketStaffActivationService $activation
    ): void
    {
        $activation->assertDeliveryRuntimeConfiguration();
        $tokenHash = hash('sha256', $this->token);
        $delivery = $activation->claimDelivery($this->activationId, $tokenHash);

        if (! $delivery) {
            return;
        }

        $owner = $delivery['owner'];
        $recipient = $delivery['email'];

        try {
            $mailTransportPolicy->assertMailerCanDeliverExternally((string) config('mail.default'));
            $activationUrl = route('market-staff.activation.form', [
                'token' => $this->token,
            ]);
            $mail = new MarketStaffActivationMail(
                staffName: $delivery['name'],
                username: $delivery['username'],
                activationUrl: $activationUrl
            );
            $pendingMail = Mail::to($recipient);
        } catch (Throwable $exception) {
            $activation->releaseBeforeSmtp(
                $this->activationId,
                $tokenHash,
                $owner,
                $recipient,
                $this->attempts() < $this->tries
            );

            throw $exception;
        }

        if (! $activation->beginSmtpDelivery($this->activationId, $tokenHash, $owner, $recipient)) {
            $activation->releaseBeforeSmtp(
                $this->activationId,
                $tokenHash,
                $owner,
                $recipient,
                false
            );

            return;
        }

        try {
            $pendingMail->send($mail);
        } catch (Throwable $exception) {
            $this->markUnconfirmed(
                $activation,
                $tokenHash,
                $owner,
                $recipient,
                'The mail transport outcome is unknown. An Admin can resend activation with a fresh link.'
            );

            Log::warning('Market Staff activation email outcome is unknown after the mail transport failed.', [
                'activation_id' => $this->activationId,
                'exception' => $exception::class,
            ]);

            return;
        }

        try {
            if (! $activation->markDeliverySent($this->activationId, $tokenHash, $owner, $recipient)) {
                Log::warning('Market Staff activation email was accepted but its delivery status could not be confirmed.', [
                    'activation_id' => $this->activationId,
                ]);
            }
        } catch (Throwable $exception) {
            $this->markUnconfirmed(
                $activation,
                $tokenHash,
                $owner,
                $recipient,
                'The mail transport accepted the message, but delivery status could not be saved. An Admin can resend activation with a fresh link.'
            );

            Log::warning('Market Staff activation email status update failed after transport acceptance.', [
                'activation_id' => $this->activationId,
                'exception' => $exception::class,
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(MarketStaffActivationService::class)->markDeliveryFailedWithoutLease(
            $this->activationId,
            hash('sha256', $this->token)
        );

        Log::warning('Market Staff activation email delivery failed.', [
            'activation_id' => $this->activationId,
            'exception' => $exception ? $exception::class : null,
        ]);
    }

    private function markUnconfirmed(
        MarketStaffActivationService $activation,
        string $tokenHash,
        string $owner,
        string $recipient,
        string $message
    ): void {
        try {
            $activation->markDeliveryUnconfirmed(
                $this->activationId,
                $tokenHash,
                $owner,
                $recipient,
                $message
            );
        } catch (Throwable $exception) {
            Log::warning('Could not persist the unconfirmed Market Staff activation delivery state.', [
                'activation_id' => $this->activationId,
                'exception' => $exception::class,
            ]);
        }
    }
}
