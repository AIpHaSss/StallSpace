@extends('market-staff.layouts.app')

@section('title', $case->code)
@section('section', 'Rental Monitoring')
@section('heading', $case->code)
@section('subheading', 'Review the current installment balance and endorsement history.')

@section('content')
    @php
        $isEndorsed = $endorsementHistory->isNotEmpty();
        $statusClass = match ($case->case_status) {
            'Open' => 'staff-status-rejected',
            'Under Investigation', 'Awaiting Vendor Appearance' => 'staff-status-pending',
            'Resolved' => 'staff-status-completed',
            default => '',
        };
    @endphp

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>{{ $case->vendor?->full_name ?? 'Vendor unavailable' }}</h2>
                <p>{{ $case->vendor?->business_name ?? 'Business not recorded' }} · {{ $case->reservation?->code ?? 'Reservation unavailable' }}</p>
            </div>
            <span class="staff-status {{ $statusClass }}">
                {{ $case->case_status }}
            </span>
        </div>

        <div class="staff-readonly-grid">
            <div class="staff-readonly-field"><span>Vendor</span><strong>{{ $case->vendor?->full_name ?? 'Vendor unavailable' }}</strong></div>
            <div class="staff-readonly-field"><span>Business</span><strong>{{ $case->vendor?->business_name ?? 'Not recorded' }}</strong></div>
            <div class="staff-readonly-field"><span>Reservation</span><strong>{{ $case->reservation?->code ?? 'Not recorded' }}</strong></div>
            <div class="staff-readonly-field"><span>Case status</span><strong>{{ $case->case_status }}</strong></div>
            <div class="staff-readonly-field"><span>Original installment due date</span><strong>{{ $case->original_due_date?->format('M d, Y') ?? 'Not recorded' }}</strong></div>
            <div class="staff-readonly-field"><span>Grace period starts</span><strong>{{ $case->grace_period_starts_on?->format('M d, Y') ?? 'Not recorded' }}</strong></div>
            <div class="staff-readonly-field"><span>Grace period expires</span><strong>{{ $case->grace_period_expires_on?->format('M d, Y') ?? 'Not recorded' }}</strong></div>
            <div class="staff-readonly-field"><span>Installment amount</span><strong>₱{{ number_format((float) ($case->installment?->amount_due ?? 0), 2) }}</strong></div>
            <div class="staff-readonly-field"><span>Amount paid</span><strong>₱{{ number_format((float) ($case->installment?->amount_paid ?? 0), 2) }}</strong></div>
            <div class="staff-readonly-field"><span>Current outstanding balance</span><strong>₱{{ number_format($currentBalance, 2) }}</strong></div>
            <div class="staff-readonly-field">
                <span>Endorsement status</span>
                <strong>
                    {{ $isEndorsed
                        ? ($case->case_status === 'Resolved' ? 'Resolved after endorsement' : 'Endorsed to Market Admin')
                        : 'Not endorsed' }}
                </strong>
            </div>
        </div>

        <h3 class="staff-actions-spaced">Related stalls and responsibility</h3>
        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr><th scope="col">Stall</th><th scope="col">Map ID</th><th scope="col">Section / block</th><th scope="col">Responsible Market Staff</th></tr>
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
                        <tr><td colspan="4" class="staff-empty-cell">No stall responsibility information is available.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($canEndorse)
            <form
                method="POST"
                action="{{ route('market-staff.delinquency-cases.endorse', $case->case_id) }}"
                class="staff-actions-spaced"
                onsubmit="return confirm('Endorse this delinquency case to Market Admin? The case balance and status will not be changed.');"
            >
                @csrf
                <div class="staff-form-field">
                    <label for="endorsement-remarks">Endorsement remarks <span aria-hidden="true">*</span></label>
                    <textarea
                        id="endorsement-remarks"
                        name="remarks"
                        rows="4"
                        maxlength="3000"
                        required
                        placeholder="Summarize payment follow-up and why this case needs Admin investigation."
                    >{{ old('remarks') }}</textarea>
                </div>
                <p class="staff-field-hint">The outstanding balance is checked against the live installment before endorsement. Endorsement does not add charges or resolve the case.</p>
                <button class="staff-button staff-button-primary" type="submit">Endorse to Market Admin</button>
            </form>
        @elseif ($isEndorsed)
            <div class="staff-review-note staff-actions-spaced">
                This case has already been endorsed. Its current balance continues to follow installment payments.
            </div>
        @elseif ($case->case_status === 'Resolved' || $currentBalance <= 0)
            <div class="staff-review-note staff-actions-spaced">
                A resolved or fully paid case cannot be endorsed.
            </div>
        @endif
    </section>

    <section class="staff-panel staff-actions-spaced">
        <div class="staff-section-heading">
            <div>
                <h2>Endorsement history</h2>
                <p>Audit entries record the endorsing Staff member, timestamp, balance snapshot, and remarks.</p>
            </div>
        </div>
        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr><th scope="col">Date</th><th scope="col">Staff</th><th scope="col">Endorsement details</th></tr>
                </thead>
                <tbody>
                    @forelse ($endorsementHistory as $entry)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($entry->created_at)->format('M d, Y g:i A') }}</td>
                            <td>{{ $entry->actor_name ?: 'Market Staff' }}<small>Staff ID {{ $entry->actor_id }}</small></td>
                            <td>{{ $entry->description }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="staff-empty-cell">This case has not been endorsed.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="staff-vendor-actions staff-actions-spaced">
            <a class="staff-button staff-button-secondary" href="{{ route('market-staff.delinquency-cases.index') }}">Back to delinquency cases</a>
        </div>
    </section>
@endsection
