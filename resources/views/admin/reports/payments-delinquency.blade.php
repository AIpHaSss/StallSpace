@extends('layouts.admin')
@section('title', 'Payments & Delinquency')
@section('section', 'Reports')
@section('heading', 'Payments & Delinquency')
@section('subheading', 'Rental collections, balances, installment schedules, cases, and payment accountability.')

@section('actions')
    <a class="btn btn-outline btn-sm" href="{{ $exportUrl }}">Export CSV</a>
    <button class="btn btn-outline btn-sm" type="button" onclick="window.print()">Print report</button>
@endsection

@section('content')
<style>
.payment-report{display:grid;gap:18px}.payment-report .panel{margin:0;padding:20px}.payment-report h2{margin:0;color:var(--forest);font-size:16px}.payment-report h3{margin:0 0 10px;color:var(--forest);font-size:13px}.payment-categories,.payment-summary,.payment-grid{display:grid;gap:10px}.payment-categories{grid-template-columns:repeat(3,minmax(0,1fr))}.payment-category{padding:13px;border:1px solid var(--line);border-radius:11px;text-decoration:none;color:var(--forest)}.payment-category.current{border-color:var(--forest);box-shadow:inset 0 0 0 1px var(--forest)}.payment-category strong{display:flex;justify-content:space-between;font-size:12px}.payment-category span{color:var(--muted);font-size:9px}.payment-category p{margin:6px 0 0;color:var(--muted);font-size:10px}.payment-form{display:grid;gap:12px}.payment-primary,.payment-secondary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));align-items:end;gap:10px}.payment-custom{grid-column:span 2;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.payment-form label>span{display:block;margin-bottom:5px;color:var(--muted);font-size:10px;font-weight:800;text-transform:uppercase}.payment-form input,.payment-form select{width:100%;min-height:40px}.payment-actions{display:flex;gap:8px}.payment-period{padding:13px;border:1px solid var(--line);border-radius:10px;background:var(--paper)}.payment-period strong{color:var(--forest)}.payment-period span{color:var(--muted);font-size:11px}.payment-summary{grid-template-columns:repeat(4,minmax(0,1fr))}.payment-stat{padding:14px;border:1px solid var(--line);border-radius:10px;background:var(--paper)}.payment-stat span{color:var(--muted);font-size:10px;font-weight:800}.payment-stat strong{display:block;margin:7px 0 4px;color:var(--forest);font-size:22px}.payment-stat small{color:var(--muted);font-size:10px}.payment-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.payment-table-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:10px}.payment-report table.table{min-width:900px;margin:0}.payment-report .table th{padding:9px;background:#f4f2e7;color:#64746a;font-size:9px;text-transform:uppercase}.payment-report .table td{padding:9px;font-size:11px}.payment-empty{text-align:center;color:var(--muted)}.payment-note{padding:11px;border-left:3px solid var(--forest-2);background:#f4f6f1;color:var(--muted);font-size:10px}.payment-chip{display:inline-block;margin:2px;padding:4px 7px;border:1px solid var(--line);border-radius:999px;font-size:10px}.payment-badge{display:inline-flex;padding:3px 7px;border-radius:999px;background:#eef0ec;font-size:9px;font-weight:800}.payment-pagination{margin-top:10px}@media(max-width:900px){.payment-categories,.payment-summary{grid-template-columns:repeat(2,minmax(0,1fr))}.payment-primary,.payment-secondary{grid-template-columns:repeat(2,minmax(0,1fr))}.payment-grid{grid-template-columns:1fr}}@media(max-width:560px){.payment-categories,.payment-summary,.payment-primary,.payment-secondary{grid-template-columns:1fr}.payment-custom{grid-column:auto;grid-template-columns:1fr}.payment-report .panel{padding:15px}}@media print{.sidebar,.topbar,.page-head>div:last-child,.payment-categories-panel,.payment-filter-panel,.payment-actions,.payment-pagination{display:none!important}.payment-report{gap:9px}.payment-table-wrap{overflow:visible}.payment-report table.table{min-width:0;font-size:8px}}
</style>

<main class="payment-report">
    <section class="panel payment-categories-panel">
        @include('admin.reports.partials.category-navigation', ['currentCategory' => 'payments-delinquency'])
    </section>

    <section class="panel payment-filter-panel">
        <h2 style="margin-bottom:12px">Reporting workspace</h2>
        <form class="payment-form" method="GET" action="{{ route('admin.reports.index') }}">
            <input type="hidden" name="category" value="payments-delinquency">
            <div class="payment-primary">
                <label><span>Date range</span><select name="period">
                    @foreach(['daily'=>'Daily','weekly'=>'Weekly','monthly'=>'Monthly','quarterly'=>'Quarterly','yearly'=>'Yearly','custom'=>'Custom range'] as $value=>$label)
                        <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                    @endforeach
                </select></label>
                <label><span>Reference date</span><input type="date" name="date" value="{{ $date }}" @disabled($period === 'custom')></label>
                <div class="payment-custom" @if($period !== 'custom') hidden @endif>
                    <label><span>Start date</span><input type="date" name="date_from" value="{{ $period === 'custom' ? $dateFrom : '' }}" @disabled($period !== 'custom')></label>
                    <label><span>End date</span><input type="date" name="date_to" value="{{ $period === 'custom' ? $dateTo : '' }}" @disabled($period !== 'custom')></label>
                </div>
                <label><span>Search payments or vendors</span><input type="search" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100"></label>
            </div>
            <details @if($hasSecondaryFilters) open @endif>
                <summary>More filters</summary>
                <div class="payment-secondary">
                    <label><span>Payment status</span><select name="payment_status"><option value="">All statuses</option>@foreach(['Paid','Recorded','Pending','Cancelled','Partial'] as $status)<option value="{{ $status }}" @selected(($filters['payment_status'] ?? '') === $status)>{{ $status }}</option>@endforeach</select></label>
                    <label><span>Payment type</span><select name="payment_type"><option value="">All types</option>@foreach(['Full Payment','Partial Payment','Installment Payment','Cash'] as $type)<option value="{{ $type }}" @selected(($filters['payment_type'] ?? '') === $type)>{{ $type }}</option>@endforeach</select></label>
                    <label><span>Processor</span><select name="staff_id"><option value="">All Market Staff</option>@foreach($summary['staff'] as $staff)<option value="{{ $staff->staff_id }}" @selected((string)($filters['staff_id'] ?? '') === (string)$staff->staff_id)>{{ $staff->full_name }}</option>@endforeach</select></label>
                    <label><span>Vendor</span><select name="vendor_id"><option value="">All vendors</option>@foreach($summary['vendors'] as $vendor)<option value="{{ $vendor->vendor_id }}" @selected((string)($filters['vendor_id'] ?? '') === (string)$vendor->vendor_id)>{{ $vendor->full_name }}</option>@endforeach</select></label>
                    <label><span>Reservation reference</span><input name="reservation_reference" value="{{ $filters['reservation_reference'] ?? '' }}" placeholder="RES-1001"></label>
                    <label><span>Delinquency status</span><select name="delinquency_status"><option value="">All cases</option>@foreach(['Open','Under Investigation','Awaiting Vendor Appearance','Resolved'] as $status)<option value="{{ $status }}" @selected(($filters['delinquency_status'] ?? '') === $status)>{{ $status }}</option>@endforeach</select></label>
                    <label><span>Sort payments</span><select name="sort">@foreach(['payment_date'=>'Payment date','payment_id'=>'Payment reference','amount'=>'Amount','payment_status'=>'Status','payment_type'=>'Type'] as $value=>$label)<option value="{{ $value }}" @selected(($filters['sort'] ?? 'payment_date') === $value)>{{ $label }}</option>@endforeach</select></label>
                    <label><span>Sort order</span><select name="direction"><option value="desc" @selected(($filters['direction'] ?? 'desc') === 'desc')>Descending</option><option value="asc" @selected(($filters['direction'] ?? '') === 'asc')>Ascending</option></select></label>
                </div>
            </details>
            <div class="payment-actions"><button class="btn btn-primary btn-sm" type="submit">Apply filters</button>@if($hasFilters)<a class="btn btn-soft btn-sm" href="{{ route('admin.reports.index', ['category'=>'payments-delinquency']) }}">Clear filters</a>@endif</div>
        </form>
    </section>

    <section class="payment-period">
        <strong>{{ $rangeLabel }}</strong>
        <span>Collection date basis: payment_date. Dates interpreted in {{ $timezone }}.</span>
        <div>
            @foreach(array_filter($filters) as $key=>$value)
                @if(!in_array($key,['category','period','date','date_from','date_to','sort','direction']))
                    <span class="payment-chip">{{ \Illuminate\Support\Str::headline($key) }}: {{ $value }}</span>
                @endif
            @endforeach
        </div>
    </section>

    <section class="payment-summary">
        @foreach([
            'recorded_collections'=>['Recorded rental collections','Paid + Recorded only; payment date'],
            'payment_transactions'=>['Payment transactions','Paid + Recorded only'],
            'partial_payments'=>['Partial payments','Paid + Recorded partial type'],
            'outstanding_rental_balances'=>['Outstanding rental balances','Not separately charged from installments'],
            'outstanding_installments'=>['Outstanding installments','Current schedule balance'],
            'additional_charge_collections'=>['Additional charge collections','Reported separately'],
            'active_delinquency_cases'=>['Active delinquency cases','Read-only case status'],
            'scheduled_installments'=>['Scheduled installments','Generated schedule snapshot'],
        ] as $key=>$meta)
        <article class="payment-stat">
            <span>{{ $meta[0] }}</span>
            <strong>@if(str_contains($key,'collections') || str_contains($key,'balances') || str_contains($key,'outstanding') || str_contains($key,'amount'))₱@endif{{ str_contains($key,'collections') || str_contains($key,'balances') || str_contains($key,'outstanding') || str_contains($key,'amount') ? number_format($summary['metrics'][$key],2) : number_format($summary['metrics'][$key]) }}</strong>
            <small>{{ $meta[1] }}</small>
        </article>
        @endforeach
    </section>

    <section class="panel">
        <h2 style="margin-bottom:12px">Payment transactions</h2>
        <div class="payment-table-wrap"><table class="table"><thead><tr><th>Reference</th><th>Reservation</th><th>Vendor</th><th>Payment date</th><th>Amount</th><th>Status</th><th>Type</th><th>Processor</th></tr></thead><tbody>
        @forelse($payments as $payment)
            <tr><td>{{ $payment->official_receipt_no ?: 'Payment #'.$payment->payment_id }}</td><td>{{ $payment->reservation ? 'RES-'.(1000+$payment->reservation_id) : '—' }}</td><td>{{ $payment->reservation?->vendor?->full_name ?: '—' }}</td><td>{{ $payment->payment_date?->toDateString() }}</td><td>₱{{ number_format((float)$payment->amount,2) }}</td><td><span class="payment-badge">{{ $payment->payment_status }}</span></td><td>{{ $payment->payment_type ?: 'Not recorded' }}</td><td>{{ $payment->processedByStaff?->full_name ?: ($payment->admin?->full_name ?: 'Unattributed') }}</td></tr>
        @empty<tr><td class="payment-empty" colspan="8">No payment transactions match the filters.</td></tr>@endforelse
        </tbody></table></div>
        <div class="payment-pagination">{{ $payments->links('vendor.pagination.stallspace', ['recordLabel' => 'payments', 'ariaLabel' => 'Payment transaction pages']) }}</div>
    </section>

    <section class="payment-grid">
        <article class="panel">
            <h2 style="margin-bottom:12px">Installment schedules</h2>
            <p class="payment-note">Saved rates and generated schedules only. Statuses come from existing installment records; reporting does not modify schedules.</p>
            <div class="payment-table-wrap" style="margin-top:10px"><table class="table"><thead><tr><th>Reservation</th><th>Vendor</th><th>Installment</th><th>Due date</th><th>Due</th><th>Paid</th><th>Balance</th><th>Status</th></tr></thead><tbody>
            @forelse($installments as $item)
                <tr><td>{{ $item->schedule?->reservation ? 'RES-'.(1000+$item->schedule->reservation_id) : '—' }}</td><td>{{ $item->schedule?->reservation?->vendor?->full_name ?: '—' }}</td><td>#{{ $item->installment_number }}</td><td>{{ $item->due_date?->toDateString() ?: '—' }}</td><td>₱{{ number_format((float)$item->amount_due,2) }}</td><td>₱{{ number_format((float)$item->amount_paid,2) }}</td><td>₱{{ number_format((float)$item->outstanding_balance,2) }}</td><td>{{ $item->installment_status }}</td></tr>
            @empty<tr><td class="payment-empty" colspan="8">No installment schedules found.</td></tr>@endforelse
            </tbody></table></div>
            <div class="payment-pagination">{{ $installments->links('vendor.pagination.stallspace', ['recordLabel' => 'installments', 'ariaLabel' => 'Installment schedule pages']) }}</div>
        </article>
        <article class="panel">
            <h2 style="margin-bottom:12px">Delinquency monitoring</h2>
            <p class="payment-note">Original due date remains authoritative. The grace period is seven calendar days after the due date. No penalties are calculated.</p>
            <div class="payment-table-wrap" style="margin-top:10px"><table class="table"><thead><tr><th>Case</th><th>Reservation</th><th>Vendor</th><th>Due date</th><th>Grace ends</th><th>Balance</th><th>Status</th></tr></thead><tbody>
            @forelse($delinquencies as $case)
                <tr><td>{{ $case->code }}</td><td>RES-{{ 1000+$case->reservation_id }}</td><td>{{ $case->vendor?->full_name ?: '—' }}</td><td>{{ $case->original_due_date?->toDateString() }}</td><td>{{ $case->grace_period_expires_on?->toDateString() }}</td><td>₱{{ number_format((float)$case->current_outstanding_balance,2) }}</td><td>{{ $case->case_status }}</td></tr>
            @empty<tr><td class="payment-empty" colspan="7">No delinquency cases match the filters.</td></tr>@endforelse
            </tbody></table></div>
            <div class="payment-pagination">{{ $delinquencies->links('vendor.pagination.stallspace', ['recordLabel' => 'delinquency cases', 'ariaLabel' => 'Delinquency case pages']) }}</div>
        </article>
    </section>

    <section class="payment-grid">
        <article class="panel">
            <h2 style="margin-bottom:12px">Staff payment accountability</h2>
            <div class="payment-table-wrap"><table class="table"><thead><tr><th>Market Staff</th><th>Transactions</th><th>Collected</th><th>Full</th><th>Partial</th></tr></thead><tbody>
            @forelse($accountability['staff'] as $row)<tr><td>{{ $row['name'] }}</td><td>{{ $row['transactions'] }}</td><td>₱{{ number_format($row['collected'],2) }}</td><td>{{ $row['full_payments'] }}</td><td>{{ $row['partial_payments'] }}</td></tr>@empty<tr><td class="payment-empty" colspan="5">No attributed recorded payments.</td></tr>@endforelse
            <tr><td>Unattributed payments</td><td>{{ $accountability['unattributed']['transactions'] }}</td><td>₱{{ number_format($accountability['unattributed']['collected'],2) }}</td><td>—</td><td>—</td></tr>
            </tbody></table></div>
        </article>
        <article class="panel">
            <h2 style="margin-bottom:12px">Reminder delivery</h2>
            <p class="payment-note">Successful email delivery requires email_status = sent and email_sent_at. Attempts and failures remain separate.</p>
            <div class="payment-table-wrap" style="margin-top:10px"><table class="table"><thead><tr><th>Event</th><th>Related</th><th>In-system</th><th>Email status</th><th>Attempts</th><th>Last attempt</th></tr></thead><tbody>
            @forelse($reminders as $delivery)<tr><td>{{ $delivery->event_type }}</td><td>{{ $delivery->installment_id ? 'Installment #'.$delivery->installment_id : ($delivery->payment_id ? 'Payment #'.$delivery->payment_id : '—') }}</td><td>{{ $delivery->in_system_sent_at?->toDateTimeString() ?: '—' }}</td><td>{{ $delivery->email_status }}</td><td>{{ $delivery->email_attempts }}</td><td>{{ $delivery->email_last_attempt_at?->toDateTimeString() ?: '—' }}</td></tr>@empty<tr><td class="payment-empty" colspan="6">No reminder delivery records in the selected period.</td></tr>@endforelse
            </tbody></table></div>
            <div class="payment-pagination">{{ $reminders->links('vendor.pagination.stallspace', ['recordLabel' => 'reminder records', 'ariaLabel' => 'Reminder delivery pages']) }}</div>
        </article>
    </section>
</main>
@endsection
