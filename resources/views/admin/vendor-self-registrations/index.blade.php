@extends('layouts.admin')

@section('title', 'Vendor Self-Registration Requests')
@section('section', 'Vendor Management')
@section('heading', 'Vendor self-registration requests')
@section('subheading', 'Review public vendor registrations separately from Market Staff submissions.')

@section('content')
    <section class="panel">
        <form method="GET" action="{{ route('admin.vendor-self-registrations.index') }}" class="filters">
            <select name="status" aria-label="Request status">
                <option value="Pending" @selected($status === 'Pending')>Pending</option>
                <option value="Approved" @selected($status === 'Approved')>Approved</option>
                <option value="Rejected" @selected($status === 'Rejected')>Rejected</option>
                <option value="all" @selected($status === 'all')>All statuses</option>
            </select>
            <div class="staff-vendor-actions">
                <button class="btn btn-primary" type="submit">Apply filter</button>
                <a class="btn btn-soft" href="{{ route('admin.vendor-self-registrations.index') }}">Pending requests</a>
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Request</th>
                        <th>Applicant</th>
                        <th>Business</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Reviewed</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($requests as $registration)
                        @php($data = $registration->submitted_data)
                        <tr>
                            <td>#{{ $registration->request_id }}</td>
                            <td>{{ trim(($data['first_name'] ?? '').' '.($data['last_name'] ?? '')) }}</td>
                            <td>{{ $data['business_name'] ?? '—' }}</td>
                            <td>{{ $registration->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</td>
                            <td>
                                <span class="pill {{ ['Pending' => 'pill-yellow', 'Approved' => 'pill-green', 'Rejected' => 'pill-red'][$registration->status] ?? 'pill-gray' }}">
                                    {{ $registration->status }}
                                </span>
                            </td>
                            <td>{{ $registration->reviewed_at?->format('M d, Y g:i A') ?? '—' }}</td>
                            <td>
                                <a class="btn btn-outline btn-sm" href="{{ route('admin.vendor-self-registrations.show', $registration->request_id) }}">Review</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No self-registration requests match this status.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $requests->links('vendor.pagination.stallspace', ['recordLabel' => 'requests']) }}
    </section>
@endsection
