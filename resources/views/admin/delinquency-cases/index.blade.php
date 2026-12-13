@extends('layouts.admin')

@section('title', 'Delinquency Cases')
@section('section', 'Rental Monitoring')
@section('heading', 'Delinquency cases')
@section('subheading', 'Review unpaid rental installments that passed the seven-day grace period.')

@section('content')
    <section class="panel">
        <form method="GET" action="{{ route('admin.delinquency-cases.index') }}" class="filters">
            <select name="status" data-autosubmit aria-label="Filter by case status">
                <option value="">All case statuses</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status }}" @selected(request('status') === $status)>
                        {{ $status }}
                    </option>
                @endforeach
            </select>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Case</th>
                        <th>Vendor / business</th>
                        <th>Stall(s)</th>
                        <th>Due / grace expired</th>
                        <th>Current balance</th>
                        <th>Days overdue</th>
                        <th>Assigned Admin</th>
                        <th>Endorsement</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($cases as $case)
                        @php($hasEndorsement = in_array((string) $case->case_id, $endorsedCaseIds, true))
                        <tr>
                            <td>
                                <a class="strong" href="{{ route('admin.delinquency-cases.show', $case->case_id) }}">
                                    {{ $case->code }}
                                </a>
                            </td>
                            <td>
                                {{ $case->vendor?->full_name ?? 'Vendor record unavailable' }}
                                <small>{{ $case->vendor?->business_name ?? 'Business not recorded' }}</small>
                            </td>
                            <td>
                                {{ $case->reservation?->stalls->pluck('stall_number')->filter()->implode(', ') ?: 'Not recorded' }}
                            </td>
                            <td>
                                {{ $case->original_due_date->format('M d, Y') }}
                                <small>Grace expired {{ $case->grace_period_expires_on->format('M d, Y') }}</small>
                            </td>
                            <td>
                                ₱{{ number_format((float) ($case->installment?->outstanding_balance ?? 0), 2) }}
                                <small>At case opening: ₱{{ number_format((float) $case->outstanding_balance_at_creation, 2) }}</small>
                            </td>
                            <td>{{ $case->days_overdue }}</td>
                            <td>
                                {{ $case->assignedAdministrator
                                    ? trim($case->assignedAdministrator->first_name.' '.$case->assignedAdministrator->last_name)
                                    : 'Unassigned' }}
                            </td>
                            <td>
                                @if ($hasEndorsement)
                                    <span class="pill {{ $case->case_status === 'Resolved' ? 'pill-gray' : 'pill-yellow' }}">
                                        {{ $case->case_status === 'Resolved' ? 'Resolved' : 'Endorsed' }}
                                    </span>
                                @else
                                    <span class="pill pill-gray">Not endorsed</span>
                                @endif
                            </td>
                            <td>
                                <span class="pill {{ $case->case_status === 'Resolved' ? 'pill-green' : 'pill-yellow' }}">
                                    {{ $case->case_status }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9">No delinquency cases found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $cases->links('vendor.pagination.stallspace', ['recordLabel' => 'cases']) }}
    </section>
@endsection
