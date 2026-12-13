@extends('market-staff.layouts.app')

@section('title', 'Stall Details')
@section('section', 'Stall Directory')
@section('heading', 'Stall '.$stall->stall_number)
@section('subheading', 'Details for a non-archived stall currently assigned to your staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Stall information</h2>
                <p>This page is read-only. Stall assignments, status, and pricing are managed by the Market Administrator.</p>
            </div>
            <span class="staff-status">Read-only</span>
        </div>

        <div class="staff-vendor-detail-grid">
            <div class="staff-readonly-field">
                <span>Stall number</span>
                <strong>{{ $stall->stall_number }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Category</span>
                <strong>{{ $stall->stall_type ?: 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Block</span>
                <strong>{{ $stall->block_number !== null ? 'Block '.$stall->block_number : 'Not assigned' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Location</span>
                <strong>{{ $stall->stall_location ?: 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Map ID</span>
                <strong>{{ $stall->map_id ?: 'Not assigned' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Rental price</span>
                <strong>{{ $stall->rental_price !== null ? '₱'.number_format((float) $stall->rental_price, 2) : 'Not recorded' }}</strong>
            </div>
            <div class="staff-readonly-field">
                <span>Current stall status</span>
                <strong>
                    <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($stall->stall_status ?: 'unknown') }}">
                        {{ $stall->stall_status ?: 'Not recorded' }}
                    </span>
                </strong>
            </div>
            <div class="staff-readonly-field">
                <span>Today's date-based allocation check</span>
                <strong>{{ $hasAllocationConflictToday ? 'An overlapping reservation or pending request exists' : 'No overlapping reservation or pending request found' }}</strong>
            </div>
        </div>
        <div class="staff-review-note staff-actions-spaced">
            The saved stall status is shown as recorded. The date-based check is informational and does not change or replace that status.
        </div>
    </section>

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Current vendor</h2>
                <p>Vendors are shown only for reservations where your staff account is responsible for this stall.</p>
            </div>
        </div>
        @forelse ($currentVendors as $vendor)
            <div class="staff-change-item">
                <strong>#{{ $vendor->vendor_id }} · {{ $vendor->full_name }}</strong>
                @if ($vendor->business_name)
                    <p>{{ $vendor->business_name }}</p>
                @endif
                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($vendor->status ?: 'unknown') }}">
                    {{ $vendor->status ?: 'Status not recorded' }}
                </span>
            </div>
        @empty
            <div class="staff-empty">
                <strong>No current confirmed vendor</strong>
                <p>No confirmed reservation overlapping today assigns this stall to a vendor.</p>
            </div>
        @endforelse
    </section>

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Reservation history</h2>
                <p>Only reservation history for this stall is shown.</p>
            </div>
        </div>
        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Reservation</th>
                        <th scope="col">Vendor</th>
                        <th scope="col">Reservation date</th>
                        <th scope="col">Rental period</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservations as $reservation)
                        <tr>
                            <td><span class="staff-table-strong">#{{ $reservation->reservation_id }}</span></td>
                            <td>
                                @if ($reservation->vendor)
                                    {{ $reservation->vendor->full_name }}
                                    @if ($reservation->vendor->business_name)
                                        <small>{{ $reservation->vendor->business_name }}</small>
                                    @endif
                                @else
                                    Vendor no longer available
                                @endif
                            </td>
                            <td>{{ $reservation->reservation_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                            <td>
                                {{ $reservation->stall_start_date?->format('M d, Y') ?? 'Not recorded' }}
                                <small>to {{ $reservation->stall_end_date?->format('M d, Y') ?? 'Open-ended' }}</small>
                            </td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservation->reservation_status ?: 'unknown') }}">
                                    {{ $reservation->reservation_status ?: 'Not recorded' }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="staff-empty-cell">No reservation history is available for this assigned stall.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $reservations->links('vendor.pagination.stallspace', ['recordLabel' => 'reservations']) }}
    </section>

    <div class="staff-vendor-actions">
        <a class="staff-button staff-button-secondary" href="{{ route('market-staff.stalls.index') }}">Back to My Stalls</a>
    </div>
@endsection
