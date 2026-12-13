<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;color:#24312a">
    <h1 style="margin:0 0 16px;color:#1b3b2d;font-size:22px">Update on your vendor registration</h1>
    <p style="margin:0 0 16px;line-height:1.7">Hello {{ $vendorName }},</p>
    <p style="margin:0 0 16px;line-height:1.7">
        Your StallSpace vendor registration was rejected.
    </p>
    @if (filled($reviewRemarks))
        <p style="margin:0 0 16px;line-height:1.7">
            <strong>Review reason:</strong><br>
            {{ $reviewRemarks }}
        </p>
    @endif
    <p style="margin:0 0 24px;line-height:1.7">
        If you have questions about this decision, please contact the market administration office.
    </p>
    <p style="margin:0;color:#657168;font-size:13px;line-height:1.5">Thank you,<br>StallSpace System</p>
</div>
