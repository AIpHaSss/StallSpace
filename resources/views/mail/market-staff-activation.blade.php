<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;color:#24312a">
    <h1 style="margin:0 0 16px;color:#1b3b2d;font-size:22px">Activate your Market Staff account</h1>
    <p style="margin:0 0 16px;line-height:1.7">Hello {{ $staffName }},</p>
    <p style="margin:0 0 16px;line-height:1.7">
        Your StallSpace Market Staff account has been approved.
        Your login username is <strong>{{ $username }}</strong>.
    </p>
    <p style="margin:0 0 24px;line-height:1.7">
        Use the secure link below to create your password. This link can be used once and expires in 24 hours.
    </p>
    <p style="margin:0 0 24px">
        <a href="{{ $activationUrl }}" style="display:inline-block;padding:12px 18px;background:#1b3b2d;color:#fff;text-decoration:none;border-radius:6px">
            Activate account
        </a>
    </p>
    <p style="margin:0 0 24px;color:#657168;font-size:13px;line-height:1.5">
        If you did not expect this message, contact the market administration office.
    </p>
    <p style="margin:0;color:#657168;font-size:13px;line-height:1.5">Thank you,<br>StallSpace System</p>
</div>
