@extends('market-staff.layouts.app')

@section('title', 'Delinquency Cases')
@section('section', 'Rental Monitoring')
@section('heading', 'Delinquency cases')
@section('subheading', 'Monitor rental installments past the seven-day grace period and endorse eligible cases to Market Admin.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Cases linked to my assigned stalls</h2>
                <p>{{ $cases->total() }} case(s) found.</p>
            </div>
        </div>

        <form method="GET" action="{{ route('market-staff.delinquency-cases.index') }}" class="staff-filter-grid">
            <div class="staff-form-field">
                <label for="case-search">Search</label>
                <input
                    id="case-search"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    maxlength="100"
                    placeholder="Vendor, business, stall, map ID, or case number"
                >
            </div>
            <div class="staff-form-field">
                <label for="case-status">Case status</label>
                <select id="case-status" name="status">
                    <option value="">All statuses</option>
                    @foreach ($statuses as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                            {{ $status }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-secondary" type="submit">Apply filters</button>
                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.delinquency-cases.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Case / reservation</th>
                        <th scope="col">Vendor</th>
                        <th scope="col">Related stalls / staff</th>
                        <th scope="col">Due / grace expiry</th>
                        <th scope="col">Installment / paid</th>
                        <th scope="col">Outstanding</th>
                        <th scope="col">Case status</th>
                        <th scope="col">Endorsement</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($cases as $case)
                        @php
                            $isEndorsed = in_array((string) $case->case_id, $endorsedCaseIds, true);
                            $currentBalance = $case->installment?->outstanding_balance
                                ?? (float) $case->current_outstanding_balance;
                        @endphp
                        <tr>
                            <td>
                                <span class="staff-table-strong">{{ $case->code }}</span>
                                <small>{{ $case->reservation?->code ?? 'Reservation unavailable' }}</small>
                            </td>
                            <td>
                                {{ $case->vendor?->full_name ?? 'Vendor unavailable' }}
                                <small>{{ $case->vendor?->business_name ?? 'Business not recorded' }}</small>
                            </td>
                            <td>
                                @forelse ($case->reservation?->stallResponsibilities ?? [] as $responsibility)
                                    <span class="staff-table-strong">{{ $responsibility->stall?->stall_number ?? 'Stall unavailable' }}</span>
                                    <small>{{ $responsibility->responsibleStaff?->full_name ?? 'Staff not assigned' }}</small>
                                @empty
                                    Not recorded
                                @endforelse
                            </td>
                            <td>
                                {{ $case->original_due_date?->format('M d, Y') ?? 'Not recorded' }}
                                <small>Grace expires {{ $case->grace_period_expires_on?->format('M d, Y') ?? 'Not recorded' }}</small>
                            </td>
                            <td>
                                ₱{{ number_format((float) ($case->installment?->amount_due ?? 0), 2) }}
                                <small>Paid ₱{{ number_format((float) ($case->installment?->amount_paid ?? 0), 2) }}</small>
                            </td>
                            <td class="{{ $currentBalance > 0 ? 'staff-table-strong' : '' }}">
                                ₱{{ number_format($currentBalance, 2) }}
                            </td>
                            <td>
                                <span class="staff-status {{ match ($case->case_status) {
                                    'Open' => 'staff-status-rejected',
                                    'Under Investigation', 'Awaiting Vendor Appearance' => 'staff-status-pending',
                                    'Resolved' => 'staff-status-completed',
                                    default => '',
                                } }}">
                                    {{ $case->case_status }}
                                </span>
                            </td>
                            <td>
                                @if ($isEndorsed)
                                    <span class="staff-status {{ $case->case_status === 'Resolved' ? 'staff-status-completed' : 'staff-status-pending' }}">
                                        {{ $case->case_status === 'Resolved' ? 'Resolved' : 'Endorsed' }}
                                    </span>
                                @else
                                    <span class="staff-status">Not endorsed</span>
                                @endif
                            </td>
                            <td>
                                <a class="staff-button staff-button-secondary" href="{{ route('market-staff.delinquency-cases.show', $case->case_id) }}">
                                    View case
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="staff-empty-cell">
                                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                                    No delinquency cases match these filters.
                                @else
                                    No delinquency cases are associated with your assigned stalls.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $cases->links('vendor.pagination.stallspace', ['recordLabel' => 'delinquency cases']) }}
    </section>
@endsection
