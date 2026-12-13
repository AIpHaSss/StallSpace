@extends('layouts.admin')

@section('title', 'Reservation Requests')
@section('section', 'Reservation Management')
@section('heading', 'Reservation requests')
@section('subheading', 'Review reservation requests submitted by Market Staff and Vendors.')

@section('content')
    <section class="panel">
        <form method="GET" action="{{ route('admin.reservation-requests.index') }}" class="filters">
            <div class="search">
                @include('partials.icon', ['name' => 'search'])
                <input
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    maxlength="100"
                    placeholder="Search request, vendor, stall, or staff"
                >
            </div>
            <select name="status" aria-label="Request status">
                <option value="">All statuses</option>
                @foreach (\App\Models\ReservationRequest::STATUSES as $status)
                    <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                        {{ $status }}
                    </option>
                @endforeach
            </select>
            <div class="staff-vendor-actions">
                <button class="btn btn-primary" type="submit">Apply filters</button>
                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                    <a class="btn btn-soft" href="{{ route('admin.reservation-requests.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Request</th>
                        <th>Vendor</th>
                        <th>Submitted by</th>
                        <th>Requested stalls</th>
                        <th>Rental period</th>
                        <th>Estimated total</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservationRequests as $reservationRequest)
                        <tr>
                            <td class="strong">#{{ $reservationRequest->request_id }}</td>
                            <td>
                                @if ($reservationRequest->vendor)
                                    {{ $reservationRequest->vendor->full_name }}
                                    @if ($reservationRequest->vendor->business_name)
                                        <small>{{ $reservationRequest->vendor->business_name }}</small>
                                    @endif
                                @else
                                    Vendor record unavailable
                                @endif
                            </td>
                            <td>
                                @if ($reservationRequest->request_source === 'vendor')
                                    Vendor (self-submitted)
                                    <small>Vendor #{{ $reservationRequest->vendor_id }}</small>
                                @else
                                    {{ $reservationRequest->staff?->full_name ?? 'Staff record unavailable' }}
                                    <small>#{{ $reservationRequest->staff_id }}</small>
                                @endif
                            </td>
                            <td>
                                @forelse ($reservationRequest->stalls as $stall)
                                    <span class="strong">{{ $stall->stall_number }}</span>@if (!$loop->last), @endif
                                @empty
                                    Not recorded
                                @endforelse
                            </td>
                            <td>
                                {{ $reservationRequest->start_date?->format('M d, Y') ?? 'Not available' }}
                                <small>to {{ $reservationRequest->end_date?->format('M d, Y') ?? 'Open-ended' }}</small>
                            </td>
                            <td>₱{{ number_format($reservationRequest->estimated_total, 2) }}</td>
                            <td>{{ $reservationRequest->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</td>
                            <td>
                                @php($statusClass = ['Pending' => 'pill-yellow', 'Approved' => 'pill-green', 'Rejected' => 'pill-red'])
                                <span class="pill {{ $statusClass[$reservationRequest->request_status] ?? 'pill-gray' }}">
                                    {{ $reservationRequest->request_status }}
                                </span>
                            </td>
                            <td>
                                <a
                                    class="btn btn-outline btn-sm"
                                    href="{{ route('admin.reservation-requests.show', $reservationRequest->request_id) }}"
                                >
                                    View details
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">
                                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                                    No reservation requests match these filters.
                                @else
                                    No reservation requests have been submitted yet.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $reservationRequests->links('vendor.pagination.stallspace', ['recordLabel' => 'requests']) }}
    </section>
@endsection
