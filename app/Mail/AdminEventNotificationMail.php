<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class AdminEventNotificationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $notificationTitle,
        public readonly string $notificationMessage,
        public readonly string $actionLabel,
        public readonly string $actionUrl
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->notificationTitle
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.admin-event-notification',
            with: [
                'notificationTitle' => $this->notificationTitle,
                'notificationMessage' => $this->notificationMessage,
                'actionLabel' => $this->actionLabel,
                'actionUrl' => $this->actionUrl,
            ]
        );
    }
}
