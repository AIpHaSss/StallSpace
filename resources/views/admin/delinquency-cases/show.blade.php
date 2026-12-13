@extends('layouts.admin')

@section('title', $case->code)
@section('section', 'Rental Monitoring')
@section('heading', $case->code)
@section('subheading', 'Delinquency review and investigation history.')

@section('back')
    <a class="btn btn-soft btn-sm" href="{{ route('admin.delinquency-cases.index') }}">Back to delinquency cases</a>
@endsection

@section('content')
    @if ($errors->any())
        <div class="alert alert-error">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if ((float) ($case->installment?->outstanding_balance ?? 0) <= 0 && $case->case_status === 'Resolved')
        <div class="alert alert-success">
            The full installment balance has been settled and this case was resolved.
        </div>
    @elseif ((float) ($case->installment?->outstanding_balance ?? 0) <= 0)
        <div class="alert alert-warning">
            The installment is fully paid. Review the case and mark it resolved when appropriate.
        </div>
    @endif

    @php
        $statusClass = [
            'Open' => 'pill-red',
            'Under Investigation' => 'pill-yellow',
            'Awaiting Vendor Appearance' => 'pill-yellow',
            'Resolved' => 'pill-green',
        ];
    @endphp

    <div class="stat-grid">
        <div class="stat">
            <div class="stat-top"><span>Case status</span></div>
            <strong><span class="pill {{ $statusClass[$case->case_status] ?? 'pill-gray' }}">{{ $case->case_status }}</span></strong>
            <small>Created {{ $case->created_at?->format('M d, Y g:i A') ?? 'Not available' }}</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Days overdue</span></div>
            <strong>{{ $case->days_overdue }}</strong>
            <small>Counted from the original due date</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Current outstanding</span></div>
            <strong>₱{{ number_format((float) ($case->installment?->outstanding_balance ?? 0), 2) }}</strong>
            <small>At case opening: ₱{{ number_format((float) $case->outstanding_balance_at_creation, 2) }}</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Assigned Market Admin</span></div>
            <strong>
                {{ $case->assignedAdministrator
                    ? trim($case->assignedAdministrator->first_name.' '.$case->assignedAdministrator->last_name)
                    : 'Unassigned' }}
            </strong>
            <small>{{ $case->admin_notified_at ? 'Administrator notified' : 'Administrator notification pending' }}</small>
        </div>
    </div>

    <section class="panel">
        <h3>Vendor and reservation</h3>
        <div class="account-details">
            <div><small>Vendor</small><strong>{{ $case->vendor?->full_name ?? 'Vendor record unavailable' }}</strong></div>
            <div><small>Business</small><strong>{{ $case->vendor?->business_name ?? 'Not recorded' }}</strong></div>
            <div><small>Reservation</small><strong>{{ $case->reservation?->code ?? 'Not recorded' }}</strong></div>
            <div><small>Assigned Market Staff</small><strong>{{ $case->reservation?->staff?->full_name ?? 'Not recorded' }}</strong></div>
            <div><small>Original installment due date</small><strong>{{ $case->original_due_date->format('M d, Y') }}</strong></div>
            <div><small>Grace period starts</small><strong>{{ $case->grace_period_starts_on?->format('M d, Y') }}</strong></div>
            <div><small>Grace period expires</small><strong>{{ $case->grace_period_expires_on->format('M d, Y') }}</strong></div>
            <div><small>Monthly installment</small><strong>₱{{ number_format((float) ($case->installment?->amount_due ?? 0), 2) }}</strong></div>
            <div><small>Amount paid to date</small><strong>₱{{ number_format((float) ($case->installment?->amount_paid ?? 0), 2) }}</strong></div>
        </div>

        <h3>Related stalls</h3>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Stall</th><th>Map ID</th><th>Section / block</th><th>Responsible Market Staff</th></tr>
                </thead>
                <tbody>
                    @forelse ($case->reservation?->stallResponsibilities ?? [] as $responsibility)
                        <tr>
                            <td>{{ $responsibility->stall?->stall_number ?? 'Stall unavailable' }}</td>
                            <td>{{ $responsibility->stall?->map_id ?: 'Not recorded' }}</td>
                            <td>{{ $responsibility->stall?->section ?: 'Not recorded' }} · Block {{ $responsibility->stall?->block_number ?? 'Not recorded' }}</td>
                            <td>{{ $responsibility->responsibleStaff?->full_name ?? 'Not assigned' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">Stall information is unavailable.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <h3>Endorsement history</h3>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Date</th><th>Market Staff</th><th>Endorsement details</th></tr>
                </thead>
                <tbody>
                    @forelse ($endorsementHistory as $entry)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($entry->created_at)->format('M d, Y g:i A') }}</td>
                            <td>{{ $entry->actor_name ?: 'Market Staff' }}<small>Staff ID {{ $entry->actor_id }}</small></td>
                            <td>{{ $entry->description }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3">This case has not been endorsed by Market Staff.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <h3>Reservation payment history</h3>
        <p>These are shared reservation-level payments; the current installment balance above is calculated from the installment ledger.</p>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Date</th><th>Payment type</th><th>Amount</th><th>Receipt</th><th>Recorded by</th></tr>
                </thead>
                <tbody>
                    @forelse ($case->reservation?->payments?->sortByDesc('payment_date') ?? [] as $payment)
                        <tr>
                            <td>{{ $payment->payment_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                            <td>{{ $payment->payment_type ?: 'Payment' }}</td>
                            <td>₱{{ number_format((float) $payment->amount, 2) }}</td>
                            <td>{{ $payment->official_receipt_no ?: '—' }}</td>
                            <td>{{ $payment->processor_name ?: 'Processor not recorded' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">No reservation payments have been recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <h3>Manage case</h3>
        <form method="POST" action="{{ route('admin.delinquency-cases.update', $case->case_id) }}" class="form-grid">
            @csrf
            @method('PATCH')

            <label>
                <span>Case status</span>
                <select name="case_status" required>
                    @foreach ($statuses as $status)
                        <option value="{{ $status }}" @selected(old('case_status', $case->case_status) === $status)>
                            {{ $status }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                <span>Assigned Market Admin</span>
                <select name="assigned_admin_id">
                    <option value="">Unassigned</option>
                    @foreach ($administrators as $administrator)
                        <option value="{{ $administrator->admin_id }}"
                            @selected((string) old('assigned_admin_id', $case->assigned_admin_id) === (string) $administrator->admin_id)>
                            {{ trim($administrator->first_name.' '.$administrator->last_name) }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label class="full">
                <span>Add investigation findings or action</span>
                <textarea name="investigation_remark" rows="4" maxlength="3000"
                    placeholder="Record investigation findings, vendor contact, or follow-up action.">{{ old('investigation_remark') }}</textarea>
            </label>

            <div class="full">
                <button class="btn btn-primary" type="submit">Save case update</button>
            </div>
        </form>

        <h3>Investigation remarks</h3>
        @if (filled($case->investigation_remarks))
            <p style="white-space: pre-line">{{ $case->investigation_remarks }}</p>
        @else
            <p>No investigation remarks have been recorded.</p>
        @endif
    </section>

    <section class="panel">
        <h3>Case audit history</h3>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Date</th><th>Actor</th><th>Action</th><th>Details</th></tr>
                </thead>
                <tbody>
                    @forelse ($auditHistory as $entry)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($entry->created_at)->format('M d, Y g:i A') }}</td>
                            <td>{{ $entry->actor_name ?: ucfirst($entry->actor_type) }}</td>
                            <td>{{ str_replace('_', ' ', $entry->action) }}</td>
                            <td>{{ $entry->description }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">No audit activity has been recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
