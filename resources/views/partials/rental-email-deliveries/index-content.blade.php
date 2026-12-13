<section class="panel" style="margin-bottom:20px;">
    <form method="GET" action="{{ route($routePrefix.'.index') }}">
        <div style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
            <label>
                <span class="muted tiny">Delivery status</span>
                <select name="status" aria-label="Filter by delivery status">
                    <option value="" @selected(($filters['status'] ?? null) === null)>All statuses</option>
                    @foreach (['unconfirmed', 'pending', 'sending', 'sent', 'failed', 'suppressed'] as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                            {{ ucfirst($status) }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                <span class="muted tiny">Delivery category</span>
                <select name="category" aria-label="Filter by delivery category">
                    <option value="" @selected(empty($filters['category']))>Vendor and Admin</option>
                    <option value="vendor" @selected(($filters['category'] ?? '') === 'vendor')>Vendor</option>
                    <option value="admin" @selected(($filters['category'] ?? '') === 'admin')>Admin recipient</option>
                </select>
            </label>

            <label>
                <span class="muted tiny">Created from</span>
                <input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}">
            </label>

            <label>
                <span class="muted tiny">Created to</span>
                <input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}">
            </label>

            <button type="submit" class="{{ $canResend ? 'button' : 'btn btn-primary' }}">Apply filters</button>
            <a class="{{ $canResend ? 'button secondary' : 'btn btn-outline' }}" href="{{ route($routePrefix.'.index') }}">Clear</a>
        </div>
    </form>
</section>

<section class="panel">
    <div class="{{ $canResend ? 'activity-table-wrap' : 'table-wrap' }}">
        <table class="{{ $canResend ? 'activity-table' : 'table' }}">
            <thead>
                <tr>
                    <th>Created</th>
                    <th>Category / event</th>
                    <th>References</th>
                    <th>Recipient</th>
                    <th>Attempts</th>
                    <th>SMTP started</th>
                    <th>Status / last error</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($deliveries as $item)
                    <tr>
                        <td>{{ $item->created_at ? \Illuminate\Support\Carbon::parse($item->created_at)->format('M d, Y H:i') : 'Not recorded' }}</td>
                        <td>
                            <strong>{{ ucfirst($item->source_category) }}</strong>
                            <div>{{ $item->event_label }}</div>
                            <small>{{ $item->event_key }}</small>
                        </td>
                        <td>
                            Payment: {{ $item->payment_id ?? '—' }}<br>
                            Reservation: {{ $item->reservation_id ?? '—' }}<br>
                            Installment: {{ $item->installment_id ?? '—' }}
                            @if ($item->vendor_name)
                                <small>Vendor: {{ $item->vendor_name }}</small>
                            @endif
                        </td>
                        <td>{{ $item->masked_recipient }}</td>
                        <td>
                            {{ $item->email_attempts }}
                            <small>{{ $item->email_last_attempt_at ? \Illuminate\Support\Carbon::parse($item->email_last_attempt_at)->format('M d, Y H:i') : 'No attempt timestamp' }}</small>
                        </td>
                        <td>{{ $item->email_smtp_started_at ? \Illuminate\Support\Carbon::parse($item->email_smtp_started_at)->format('M d, Y H:i') : 'Not recorded' }}</td>
                        <td>
                            <strong>{{ ucfirst($item->email_status) }}</strong>
                            <small>{{ $item->safe_error }}</small>
                        </td>
                        <td>
                            <a class="{{ $canResend ? 'button secondary small' : 'btn btn-outline btn-sm' }}" href="{{ route($routePrefix.'.show', [$item->source_category, $item->delivery_id]) }}">
                                View {{ ucfirst($item->source_category) }} #{{ $item->delivery_id }}
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="{{ $canResend ? 'empty-panel' : 'empty' }}" colspan="8">No rental email deliveries match these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $deliveries->links('vendor.pagination.stallspace', ['recordLabel' => 'email deliveries']) }}
</section>
