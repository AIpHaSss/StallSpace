<?php

namespace App\Services;

use App\Mail\AdminEventNotificationMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AdminNotificationEmailService
{
    public function sendToAdministrators(
        string $eventType,
        string $subject,
        string $message,
        string $actionLabel,
        string $actionUrl
    ): void {
        $recipients = $this->configuredRecipients($eventType);

        if ($recipients === []) {
            Log::warning('Admin event email was not sent because no valid recipients are configured.', [
                'event_type' => $eventType,
            ]);

            return;
        }

        foreach ($recipients as $recipient) {
            try {
                $this->sendToRecipient(
                    $recipient,
                    $subject,
                    $message,
                    $actionLabel,
                    $actionUrl
                );
            } catch (Throwable $exception) {
                Log::warning('Admin event email delivery failed.', [
                    'event_type' => $eventType,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    public function configuredRecipients(string $eventType): array
    {
        $configuredRecipients = config('notifications.admin_email_recipients', []);

        if (! is_array($configuredRecipients)) {
            Log::error('Admin event email recipients must be configured as a list.', [
                'event_type' => $eventType,
            ]);

            return [];
        }

        $recipients = [];
        $invalidRecipientCount = 0;

        foreach ($configuredRecipients as $recipient) {
            if (
                ! is_string($recipient)
                || filter_var(trim($recipient), FILTER_VALIDATE_EMAIL) === false
            ) {
                $invalidRecipientCount++;

                continue;
            }

            $recipient = trim($recipient);
            $normalizedRecipient = mb_strtolower($recipient);
            if (! array_key_exists($normalizedRecipient, $recipients)) {
                $recipients[$normalizedRecipient] = $recipient;
            }
        }

        if ($invalidRecipientCount > 0) {
            Log::warning('Invalid Admin event email recipients were skipped.', [
                'event_type' => $eventType,
                'invalid_recipient_count' => $invalidRecipientCount,
            ]);
        }

        return array_values($recipients);
    }

    public function sendToRecipient(
        string $recipient,
        string $subject,
        string $message,
        string $actionLabel,
        string $actionUrl
    ): void {
        Mail::to($recipient)->send(new AdminEventNotificationMail(
            notificationTitle: $subject,
            notificationMessage: $message,
            actionLabel: $actionLabel,
            actionUrl: $actionUrl,
        ));
    }
}
