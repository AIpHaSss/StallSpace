@extends('market-staff.layouts.app')

@section('title', 'Reservation Request History')
@section('section', 'Reservations')
@section('heading', 'Reservation request history')
@section('subheading', 'Review requests that include stalls assigned to your Market Staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Requests for my assigned stalls</h2>
                <p>{{ $reservationRequests->total() }} request(s) include at least one stall assigned to your account.</p>
            </div>
        </div>

        <form method="GET" action="{{ route('market-staff.reservations.index') }}" class="staff-filter-grid">
            <div class="staff-form-field">
                <label for="reservation-request-search">Search</label>
                <input
                    id="reservation-request-search"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    maxlength="100"
                    placeholder="Request ID, vendor, or stall number"
                >
            </div>
            <div class="staff-form-field">
                <label for="reservation-request-status">Status</label>
                <select id="reservation-request-status" name="status">
                    <option value="">All statuses</option>
                    @foreach (\App\Models\ReservationRequest::STATUSES as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                            {{ $status }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-secondary" type="submit">Apply filters</button>
                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.reservations.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Request</th>
                        <th scope="col">Vendor</th>
                        <th scope="col">Requested stalls</th>
                        <th scope="col">Reservation date</th>
                        <th scope="col">Start date</th>
                        <th scope="col">End date</th>
                        <th scope="col">Assigned stall subtotal</th>
                        <th scope="col">Submitted</th>
                        <th scope="col">Status</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservationRequests as $reservationRequest)
                        <tr>
                            <td>
                                <span class="staff-table-strong">#{{ $reservationRequest->request_id }}</span>
                            </td>
                            <td>
                                @if ($reservationRequest->vendor)
                                    {{ $reservationRequest->vendor->full_name }}
                                    @if ($reservationRequest->vendor->business_name)
                                        <small>{{ $reservationRequest->vendor->business_name }}</small>
                                    @endif
                                @else
                                    <span>Vendor no longer available</span>
                                @endif
                            </td>
                            <td>
                                @forelse ($reservationRequest->stalls as $stall)
                                    <span class="staff-table-strong">{{ $stall->stall_number }}</span>@if (!$loop->last), @endif
                                @empty
                                    Not recorded
                                @endforelse
                            </td>
                            <td>{{ $reservationRequest->reservation_date?->format('M d, Y') ?? 'Not available' }}</td>
                            <td>{{ $reservationRequest->start_date?->format('M d, Y') ?? 'Not available' }}</td>
                            <td>{{ $reservationRequest->end_date?->format('M d, Y') ?? 'Open-ended' }}</td>
                            <td>₱{{ number_format($reservationRequest->estimated_total, 2) }}</td>
                            <td>{{ $reservationRequest->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservationRequest->request_status) }}">
                                    {{ $reservationRequest->request_status }}
                                </span>
                            </td>
                            <td>
                                <a
                                    class="staff-button staff-button-secondary"
                                    href="{{ route('market-staff.reservations.show', $reservationRequest->request_id) }}"
                                >
                                    View details
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="staff-empty-cell">
                                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                                    No reservation requests match these filters.
                                @else
                                    No reservation requests include stalls assigned to your account.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $reservationRequests->links('vendor.pagination.stallspace', ['recordLabel' => 'reservation requests']) }}
    </section>
@endsection
