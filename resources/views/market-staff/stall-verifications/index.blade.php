@extends('market-staff.layouts.app')

@section('title', 'Stall Verifications')
@section('section', 'Reservations')
@section('heading', 'Stall verifications')
@section('subheading', 'Verify only the reservation stalls assigned to your Market Staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>My assigned stalls</h2>
                <p>{{ $verifications->total() }} stall verification record(s).</p>
            </div>
        </div>

        <form method="GET" action="{{ route('market-staff.stall-verifications.index') }}" class="staff-filter-grid">
            <div class="staff-form-field">
                <label for="verification-search">Search</label>
                <input
                    id="verification-search"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    maxlength="100"
                    placeholder="Reservation, vendor, stall, or map ID"
                >
            </div>
            <div class="staff-form-field">
                <label for="verification-status">Verification status</label>
                <select id="verification-status" name="status">
                    <option value="">All statuses</option>
                    @foreach (\App\Models\ReservationStall::VERIFICATION_STATUSES as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                            {{ $status }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-secondary" type="submit">Apply filters</button>
                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.stall-verifications.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Reservation</th>
                        <th scope="col">Vendor</th>
                        <th scope="col">Stall</th>
                        <th scope="col">Map / section / block</th>
                        <th scope="col">Rental period</th>
                        <th scope="col">Monthly rate</th>
                        <th scope="col">Verification</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($verifications as $verification)
                        @php
                            $stall = $verification->stall;
                            $reservation = $verification->reservation;
                            $status = $verification->staff_verification_status ?: \App\Models\ReservationStall::VERIFICATION_PENDING;
                        @endphp
                        <tr>
                            <td><span class="staff-table-strong">{{ $reservation->code }}</span></td>
                            <td>{{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }}</td>
                            <td><span class="staff-table-strong">{{ $stall?->stall_number ?? 'Stall unavailable' }}</span></td>
                            <td>
                                {{ $stall?->map_id ?: 'No map ID' }}
                                <small>{{ $stall?->section ?: 'Section not recorded' }} · Block {{ $stall?->block_number ?? 'not recorded' }}</small>
                            </td>
                            <td>
                                {{ $verification->start_date?->format('M d, Y') ?? $reservation->start_date?->format('M d, Y') ?? 'Not recorded' }}
                                – {{ $verification->end_date?->format('M d, Y') ?? $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}
                            </td>
                            <td>
                                @if ($verification->monthly_rental_rate !== null)
                                    ₱{{ number_format((float) $verification->monthly_rental_rate, 2) }}/month
                                @else
                                    Not recorded
                                @endif
                            </td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($status) }}">
                                    {{ $status }}
                                </span>
                            </td>
                            <td>
                                <a
                                    class="staff-button staff-button-secondary"
                                    href="{{ route('market-staff.stall-verifications.show', [$verification->reservation_id, $verification->stall_id]) }}"
                                >
                                    View details
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="staff-empty-cell">
                                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                                    No assigned stall verifications match these filters.
                                @else
                                    No confirmed reservation stalls are assigned to your account for verification yet.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $verifications->links('vendor.pagination.stallspace', ['recordLabel' => 'stall verifications']) }}
    </section>
@endsection
