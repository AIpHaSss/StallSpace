<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VendorSelfRegistrationReceivedMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $vendorName,
        public readonly string $businessName,
        public readonly string $submittedDate
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'We received your StallSpace vendor registration'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.vendor-self-registration-received',
            with: [
                'vendorName' => $this->vendorName,
                'businessName' => $this->businessName,
                'submittedDate' => $this->submittedDate,
            ]
        );
    }
}
