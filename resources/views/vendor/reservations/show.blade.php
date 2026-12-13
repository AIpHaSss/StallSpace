@extends('layouts.vendor')

@section('title', 'Reservation Request #'.$reservationRequest->request_id)
@section('heading', 'Reservation Request #'.$reservationRequest->request_id)

@section('content')
    @php
        $statusClass = [
            'Pending' => 'pill-yellow',
            'Approved' => 'pill-green',
            'Rejected' => 'pill-red',
        ][$reservationRequest->request_status] ?? 'pill-gray';
        $estimatedTotal = $reservationRequest->stalls->sum(
            fn ($stall) => (float) $stall->pivot->rental_amount
        );
        $responsibilitiesByStall = $reservationRequest->stallResponsibilities->keyBy('stall_id');
        $responsibilityLabel = $reservationRequest->request_status === \App\Models\ReservationRequest::STATUS_PENDING
            ? 'Current responsible Market Staff'
            : 'Responsible Market Staff at decision';
    @endphp

    <section class="panel">
        <div class="panel-head">
            <div>
                <h3>Request status</h3>
                <span class="pill {{ $statusClass }}">{{ $reservationRequest->request_status }}</span>
                <p class="vendor-request-status-help">
                    @if ($reservationRequest->request_status === 'Pending')
                        Your request is awaiting Administrator review. Stall availability will be checked again before approval.
                    @elseif ($reservationRequest->request_status === 'Approved')
                        Your request was approved. The resulting reservation details are shown below.
                    @else
                        Your request was rejected. Administrator remarks are shown below.
                    @endif
                </p>
            </div>
            <a class="btn btn-outline btn-sm" href="{{ route('vendor.reservations.index') }}">Back to requests</a>
        </div>

        <div class="account-details">
            <div><small>Request reference</small><strong>#{{ $reservationRequest->request_id }}</strong></div>
            <div><small>Submitted</small><strong>{{ $reservationRequest->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</strong></div>
            <div><small>Reservation date</small><strong>{{ $reservationRequest->reservation_date?->format('M d, Y') ?? 'Not available' }}</strong></div>
            <div><small>Rental period</small><strong>{{ $reservationRequest->start_date?->format('M d, Y') ?? 'Not available' }} to {{ $reservationRequest->end_date?->format('M d, Y') ?? 'Open-ended' }}</strong></div>
            <div><small>Estimated amount</small><strong>₱{{ number_format($estimatedTotal, 2) }}</strong></div>
            <div><small>Reviewed</small><strong>{{ $reservationRequest->reviewed_at?->format('M d, Y g:i A') ?? 'Awaiting Administrator review' }}</strong></div>
            <div>
                <small>Original request coordinator</small>
                <strong>{{ $reservationRequest->staff?->full_name ?? 'Not recorded' }}</strong>
                <small>{{ $reservationRequest->staff?->status ?? 'Coordinator record unavailable' }}</small>
            </div>
        </div>
    </section>

    <section class="panel">
        <h3>Requested stalls</h3>
        <div class="table-wrap vendor-request-table-wrap">
            <table class="table vendor-request-table">
                <thead>
                    <tr>
                        <th>Stall</th>
                        <th>Category</th>
                        <th>Rental months</th>
                        <th>Estimated amount</th>
                        <th>{{ $responsibilityLabel }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservationRequest->stalls as $stall)
                        @php
                            $responsibility = $responsibilitiesByStall->get($stall->stall_id);
                            $responsibleStaff = $responsibility?->responsibleStaff;
                        @endphp
                        <tr>
                            <td data-label="Stall">{{ $stall->stall_number }}</td>
                            <td data-label="Category">{{ $stall->stall_type ?: 'Not specified' }}</td>
                            <td data-label="Rental months">{{ $stall->pivot->rental_months ?? 'Not recorded' }}</td>
                            <td data-label="Estimated amount">₱{{ number_format((float) $stall->pivot->rental_amount, 2) }}</td>
                            <td data-label="{{ $responsibilityLabel }}">
                                {{ $responsibleStaff?->full_name ?? 'Unassigned' }}
                                @if ($responsibleStaff)
                                    <small>{{ $responsibleStaff->status }}</small>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty">No stall details were recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($reservationRequest->requested_remarks)
            <p><strong>Your remarks:</strong> {{ $reservationRequest->requested_remarks }}</p>
        @endif
    </section>

    @if ($reservationRequest->request_status === 'Rejected')
        <section class="panel">
            <h3>Administrator review</h3>
            <p>
                <strong>Reviewed by:</strong>
                {{ $reservationRequest->reviewer
                    ? trim($reservationRequest->reviewer->first_name.' '.$reservationRequest->reviewer->last_name)
                    : 'Not recorded' }}
            </p>
            <p><strong>Review remarks:</strong> {{ $reservationRequest->review_remarks ?: 'No remarks were recorded.' }}</p>
        </section>
    @endif

    @if ($reservationRequest->reservation)
        <section class="panel">
            <h3>Approved reservation</h3>
            <p>
                <strong>{{ $reservationRequest->reservation->code }}</strong>
                <span class="pill pill-green">{{ $reservationRequest->reservation->reservation_status }}</span>
            </p>
            <div class="account-details">
                <div><small>Reservation date</small><strong>{{ $reservationRequest->reservation->reservation_date?->format('M d, Y') ?? 'Not available' }}</strong></div>
                <div><small>Rental period</small><strong>{{ $reservationRequest->reservation->start_date?->format('M d, Y') ?? 'Not available' }} to {{ $reservationRequest->reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}</strong></div>
                <div><small>Confirmed amount</small><strong>₱{{ number_format((float) $reservationRequest->reservation->total_amount, 2) }}</strong></div>
            </div>
            <p class="hint">The confirmed amount is recalculated by the Administrator using current stall rental rates.</p>
        </section>
    @endif

    <div class="actions">
        <a class="btn btn-outline" href="{{ route('vendor.reservations.index') }}">Back to requests</a>
        <a class="btn btn-primary" href="{{ route('vendor.reservations.create') }}">Submit another request</a>
    </div>
@endsection
