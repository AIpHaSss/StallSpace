<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class RentalPaymentNotificationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $mailTitle,
        public readonly string $mailMessage
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailTitle);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.rental-payment-notification',
            with: [
                'mailTitle' => $this->mailTitle,
                'mailMessage' => $this->mailMessage,
            ]
        );
    }
}
