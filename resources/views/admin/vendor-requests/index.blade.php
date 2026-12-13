@extends('layouts.admin')

@section('title', 'Vendor Requests')
@section('section', 'Vendor Management')
@section('heading', 'Vendor approval requests')
@section('subheading', 'Review Market Staff vendor registrations and information changes.')

@section('content')
    <section class="panel">
        <form method="GET" action="{{ route('admin.vendor-requests.index') }}" class="filters">
            <div class="search">
                @include('partials.icon', ['name' => 'search'])
                <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" placeholder="Search request, vendor, or staff">
            </div>
            <select name="type">
                <option value="">All request types</option>
                <option value="registration" @selected(($filters['type'] ?? '') === 'registration')>Registration</option>
                <option value="update" @selected(($filters['type'] ?? '') === 'update')>Information update</option>
            </select>
            <select name="status">
                <option value="" @selected(($filters['status'] ?? '') === '')>All statuses</option>
                @foreach (['Pending', 'Approved', 'Rejected'] as $status)
                    <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ $status }}</option>
                @endforeach
            </select>
            <select name="staff_id">
                <option value="">All Market Staff</option>
                @foreach ($staffMembers as $staff)
                    <option value="{{ $staff->staff_id }}" @selected((string) ($filters['staff_id'] ?? '') === (string) $staff->staff_id)>
                        {{ $staff->full_name }}{{ $staff->status === 'Inactive' ? ' (Inactive)' : '' }}
                    </option>
                @endforeach
            </select>
            <input type="date" name="from" aria-label="Submitted from" value="{{ $filters['from'] ?? '' }}">
            <input type="date" name="to" aria-label="Submitted through" value="{{ $filters['to'] ?? '' }}">
            <div class="staff-vendor-actions">
                <button class="btn btn-primary" type="submit">Apply filters</button>
                <a class="btn btn-soft" href="{{ route('admin.vendor-requests.index') }}">Clear</a>
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Request</th>
                        <th>Vendor</th>
                        <th>Submitted by</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Reviewed by</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($vendorRequests as $vendorRequest)
                        @php($submitted = $vendorRequest->submitted_data)
                        <tr>
                            <td>
                                <span class="strong">#{{ $vendorRequest->request_id }}</span>
                                <small>{{ $vendorRequest->request_type === 'registration' ? 'Registration' : 'Information update' }}</small>
                            </td>
                            <td>
                                @if ($vendorRequest->vendor)
                                    {{ $vendorRequest->vendor->full_name }}
                                @else
                                    {{ trim(($submitted['first_name'] ?? '').' '.($submitted['last_name'] ?? '')) ?: 'New vendor' }}
                                @endif
                                @if (! empty($submitted['business_name']))
                                    <small>{{ $submitted['business_name'] }}</small>
                                @endif
                            </td>
                            <td>
                                {{ $vendorRequest->staff?->full_name ?? 'Staff record unavailable' }}
                                <small>#{{ $vendorRequest->staff_id }}</small>
                            </td>
                            <td>{{ $vendorRequest->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</td>
                            <td>
                                @php($pill = ['Pending' => 'pill-yellow', 'Approved' => 'pill-green', 'Rejected' => 'pill-red'])
                                <span class="pill {{ $pill[$vendorRequest->status] ?? 'pill-gray' }}">{{ $vendorRequest->status }}</span>
                            </td>
                            <td>
                                @if ($vendorRequest->reviewer)
                                    {{ trim($vendorRequest->reviewer->first_name.' '.$vendorRequest->reviewer->last_name) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td><a class="btn btn-outline btn-sm" href="{{ route('admin.vendor-requests.show', $vendorRequest->request_id) }}">Review</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">
                                No requests match these filters.
                                @if (($filters['status'] ?? '') === 'Pending')
                                    Other request history can be viewed by selecting another status.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $vendorRequests->links('vendor.pagination.stallspace', ['recordLabel' => 'requests']) }}
    </section>
@endsection
