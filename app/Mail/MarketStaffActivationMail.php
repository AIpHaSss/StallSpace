<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class MarketStaffActivationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $staffName,
        public readonly string $username,
        public readonly string $activationUrl
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Activate your StallSpace Market Staff account'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.market-staff-activation',
            with: [
                'staffName' => $this->staffName,
                'username' => $this->username,
                'activationUrl' => $this->activationUrl,
            ]
        );
    }
}
