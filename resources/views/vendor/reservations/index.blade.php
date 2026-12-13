@extends('layouts.vendor')

@section('title', 'My Reservation Requests')
@section('heading', 'My Reservation Requests')

@section('content')
    @if (session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif

    <section class="panel">
        <div class="panel-head">
            <div>
                <h3>Request history</h3>
                <p class="hint">Only requests submitted by your vendor account are shown here.</p>
            </div>
            <a class="btn btn-primary" href="{{ route('vendor.reservations.create') }}">Request a stall</a>
        </div>

        <div class="table-wrap vendor-request-table-wrap">
            <table class="table vendor-request-table">
                <thead>
                    <tr>
                        <th>Request</th>
                        <th>Stalls</th>
                        <th>Rental period</th>
                        <th>Estimated amount</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservationRequests as $reservationRequest)
                        @php
                            $estimatedTotal = $reservationRequest->stalls->sum(
                                fn ($stall) => (float) $stall->pivot->rental_amount
                            );
                            $statusClass = [
                                'Pending' => 'pill-yellow',
                                'Approved' => 'pill-green',
                                'Rejected' => 'pill-red',
                            ][$reservationRequest->request_status] ?? 'pill-gray';
                        @endphp
                        <tr>
                            <td class="strong" data-label="Request">#{{ $reservationRequest->request_id }}</td>
                            <td data-label="Stalls">
                                @forelse ($reservationRequest->stalls as $stall)
                                    {{ $stall->stall_number }}@if (!$loop->last), @endif
                                @empty
                                    Not recorded
                                @endforelse
                            </td>
                            <td data-label="Rental period">
                                {{ $reservationRequest->start_date?->format('M d, Y') ?? 'Not available' }}
                                <small>to {{ $reservationRequest->end_date?->format('M d, Y') ?? 'Open-ended' }}</small>
                            </td>
                            <td data-label="Estimated amount">₱{{ number_format($estimatedTotal, 2) }}</td>
                            <td data-label="Submitted">{{ $reservationRequest->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</td>
                            <td data-label="Status"><span class="pill {{ $statusClass }}">{{ $reservationRequest->request_status }}</span></td>
                            <td data-label="Action">
                                <a class="btn btn-outline btn-sm" href="{{ route('vendor.reservations.show', $reservationRequest->request_id) }}">
                                    View details
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">
                                You have not submitted any reservation requests.
                                <a href="{{ route('vendor.reservations.create') }}">Request a stall</a>.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $reservationRequests->links('vendor.pagination.stallspace', ['recordLabel' => 'requests']) }}
    </section>
@endsection
