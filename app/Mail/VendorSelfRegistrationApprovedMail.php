<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VendorSelfRegistrationApprovedMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $vendorName
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your StallSpace vendor registration has been approved'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.vendor-self-registration-approved',
            with: [
                'vendorName' => $this->vendorName,
            ]
        );
    }
}
