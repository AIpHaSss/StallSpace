<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VendorLoginCodeMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $loginCode
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your StallSpace vendor sign-in code'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.vendor-login-code',
            with: [
                'loginCode' => $this->loginCode,
                'loginUrl' => route('vendor.login'),
            ]
        );
    }
}
