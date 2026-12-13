<div class="{{ $canResend ? 'admin-toolbar' : '' }}" style="margin-bottom:16px;">
    <a class="{{ $canResend ? 'button secondary' : 'btn btn-outline' }}" href="{{ route($routePrefix.'.index', request()->query()) }}">Back to Rental Email Deliveries</a>
</div>

@if ($canResend && session('success'))
    <div class="{{ $canResend ? 'flash success' : 'alert alert-success' }}" role="status">{{ session('success') }}</div>
@endif

@if ($errors->any())
    <div class="{{ $canResend ? 'flash error' : 'alert alert-error' }}" role="alert">
        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<section class="panel {{ $canResend ? 'form-card' : '' }}" aria-labelledby="delivery-details-heading">
    <div class="{{ $canResend ? 'section-heading' : '' }}">
        <div>
            <h2 id="delivery-details-heading">{{ ucfirst($category) }} delivery #{{ $delivery->getKey() }}</h2>
            <p>Review delivery metadata only. The stored payload and transport configuration are not displayed.</p>
        </div>
        @if ($canResend)
        <span class="account-status {{
            in_array($delivery->email_status, ['unconfirmed', 'suppressed'], true) ? 'pending' : 'active'
        }}">
            {{ ucfirst($delivery->email_status) }}
        </span>
        @else
            <strong>{{ ucfirst($delivery->email_status) }}</strong>
        @endif
    </div>

    @if ($delivery->email_status === 'suppressed')
        <div class="flash success" role="status" style="margin-top:16px;">
            No email was sent because installment eligibility was rechecked before SMTP. The outbox event remains available for audit.
        </div>
    @endif

    <div class="{{ $canResend ? 'activity-table-wrap' : 'table-wrap' }}" style="margin-top:16px;">
        <table class="{{ $canResend ? 'activity-table' : 'table' }}">
            <tbody>
                <tr><th>Source category / table</th><td>{{ ucfirst($category) }} · {{ $delivery->getTable() }}</td></tr>
                <tr><th>Event key</th><td>{{ $delivery->event_key }}</td></tr>
                <tr><th>Event type</th><td>{{ $eventType }}</td></tr>
                <tr><th>Vendor</th><td>{{ $vendorName ?: 'Not associated' }}</td></tr>
                <tr><th>Payment reference</th><td>{{ $paymentId ?? 'Not associated' }}</td></tr>
                <tr><th>Reservation reference</th><td>{{ $reservationId ?? 'Not associated' }}</td></tr>
                <tr><th>Installment reference</th><td>{{ $installmentId ?? 'Not associated' }}</td></tr>
                <tr><th>Recipient snapshot</th><td>{{ $recipient ?: 'Not recorded' }}</td></tr>
                <tr><th>Attempt count</th><td>{{ $delivery->email_attempts }}</td></tr>
                <tr><th>Last attempt</th><td>{{ $delivery->email_last_attempt_at?->format('Y-m-d H:i:s T') ?? 'Not recorded' }}</td></tr>
                <tr><th>SMTP started</th><td>{{ $delivery->email_smtp_started_at?->format('Y-m-d H:i:s T') ?? 'Not recorded' }}</td></tr>
                <tr><th>Created</th><td>{{ $delivery->created_at?->format('Y-m-d H:i:s T') ?? 'Not recorded' }}</td></tr>
                <tr><th>Last error</th><td>{{ $safeError }}</td></tr>
            </tbody>
        </table>
    </div>

    @if ($delivery->email_status === 'unconfirmed')
        <div style="margin-top:24px;">
            <h2>Unconfirmed delivery</h2>
            <p>The previous SMTP attempt may already have been accepted. Review does not mean the message was delivered.</p>

            @if ($canResend)
                <div class="flash error" role="alert" style="margin-top:14px;">
                    A deliberate resend may produce a duplicate if the original message was accepted by the mail server.
                </div>
                @if ($category === 'vendor')
                    <p>The outbox processor will select and revalidate the Vendor's currently verified email address when it claims this delivery.</p>
                @else
                    <p>The Admin recipient snapshot will be retained for the resend.</p>
                @endif

                <form method="POST" action="{{ route($routePrefix.'.resend', [$category, $delivery->getKey()]) }}" style="margin-top:14px;">
                    @csrf
                    <label style="display:grid;gap:6px;margin-top:12px;">
                        <span>Reason for deliberate resend</span>
                        <textarea name="reason" rows="3" maxlength="2000" required style="width:100%;padding:10px;border:1px solid var(--color-border);border-radius:8px;">{{ old('reason') }}</textarea>
                    </label>
                    <label style="display:flex;gap:8px;align-items:flex-start;margin:14px 0;">
                        <input type="checkbox" name="confirm_duplicate_risk" value="1" required @checked(old('confirm_duplicate_risk'))>
                        <span>I understand the previous email may have been accepted and this deliberate resend may cause a duplicate.</span>
                    </label>
                    <button class="{{ $canResend ? 'button danger' : 'btn btn-danger' }}" type="submit">Authorize deliberate resend</button>
                </form>
            @else
                <form method="POST" action="{{ route($routePrefix.'.review', [$category, $delivery->getKey()]) }}" style="margin-top:14px;">
                    @csrf
                    <label style="display:grid;gap:6px;margin-top:12px;">
                        <span>Review reason or remarks</span>
                        <textarea name="reason" rows="3" maxlength="2000" required style="width:100%;padding:10px;border:1px solid var(--color-border);border-radius:8px;">{{ old('reason') }}</textarea>
                    </label>
                    <button class="{{ $canResend ? 'button' : 'btn btn-primary' }}" type="submit">Mark as reviewed</button>
                </form>
            @endif
        </div>
    @endif
</section>
