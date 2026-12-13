<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VendorSelfRegistrationPendingMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $vendorName
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your StallSpace vendor registration is still under review'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.vendor-self-registration-pending',
            with: [
                'vendorName' => $this->vendorName,
            ]
        );
    }
}
