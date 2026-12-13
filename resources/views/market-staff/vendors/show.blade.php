@extends('market-staff.layouts.app')

@section('title', 'Vendor Details')
@section('section', 'Vendor Management')
@section('heading', $vendor->full_name)
@section('subheading', 'Vendor record #'.$vendor->vendor_id.' · Assigned to your staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Vendor information</h2>
                <p>Changes require Market Administrator approval.</p>
            </div>
            <a class="staff-button staff-button-primary" href="{{ route('market-staff.vendors.update-request.edit', $vendor->vendor_id) }}">Request information update</a>
        </div>
        <div class="staff-vendor-detail-grid">
            @foreach ([
                'First name' => $vendor->first_name,
                'Middle name' => $vendor->middle_name,
                'Last name' => $vendor->last_name,
                'Business name' => $vendor->business_name,
                'Business type' => $vendor->business_type,
                'Contact number' => $vendor->contact_number,
                'Email address' => $vendor->email,
                'Address' => $vendor->address,
                'Assigned Market Staff' => $vendor->staff?->full_name,
                'Registered' => $vendor->created_at?->format('M d, Y g:i A'),
            ] as $label => $value)
                <div class="staff-readonly-field">
                    <span>{{ $label }}</span>
                    <strong>{{ filled($value) ? $value : 'Not provided' }}</strong>
                </div>
            @endforeach
            <div class="staff-readonly-field">
                <span>Vendor status</span>
                <strong>
                    <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($vendor->status) }}">{{ $vendor->status }}</span>
                </strong>
            </div>
        </div>
    </section>

    <div class="staff-vendor-detail-grid">
        <section class="staff-panel">
            <div class="staff-section-heading">
                <div>
                    <h2>Required documents</h2>
                    <p>Verification is managed by the Market Administrator.</p>
                </div>
            </div>
            @if ($vendor->documents->isEmpty())
                <div class="staff-empty"><strong>No documents submitted</strong><p>Document submission and review details are not available yet.</p></div>
            @else
                <div class="staff-change-list">
                    @foreach ($vendor->documents as $document)
                        <div class="staff-change-item">
                            <strong>{{ $document->document_type }}</strong>
                            <p>{{ $document->quantity_submitted }}/{{ $document->quantity_required }} submitted · {{ $document->verification_status }}</p>
                            @if ($document->verification_remarks)
                                <p>{{ $document->verification_remarks }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
            @if ($missingRequiredDocuments !== [])
                <div class="staff-review-note">
                    Missing or unverified required documents: {{ implode(', ', $missingRequiredDocuments) }}.
                </div>
            @endif
        </section>

        <section class="staff-panel">
            <div class="staff-section-heading">
                <div>
                    <h2>Current assigned stalls</h2>
                    <p>Only stalls assigned to your Market Staff account are shown.</p>
                </div>
            </div>
            @forelse ($vendor->currentReservation?->stalls ?? collect() as $stall)
                <div class="staff-change-item">
                    <strong>{{ $stall->stall_number }}</strong>
                    <p>{{ $stall->stall_type ?: 'Stall type not recorded' }}</p>
                </div>
            @empty
                <div class="staff-empty"><strong>No active stall assignment</strong><p>No current Pending or Confirmed reservation has stalls assigned.</p></div>
            @endforelse
        </section>
    </div>

    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Recent reservations and payments</h2>
                <p>Latest vendor reservations with related payment records.</p>
            </div>
        </div>
        @if ($reservations->isEmpty())
            <div class="staff-empty"><strong>No reservation history</strong><p>There are no reservation records associated with this vendor.</p></div>
        @else
            <div class="staff-table-wrap">
                <table class="staff-table">
                    <thead>
                        <tr>
                            <th scope="col">Reservation</th>
                            <th scope="col">Dates</th>
                            <th scope="col">Stalls</th>
                            <th scope="col">Amount</th>
                            <th scope="col">Status</th>
                            <th scope="col">Payments</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reservations as $reservation)
                            <tr>
                                <td class="staff-table-strong">#{{ $reservation->reservation_id }}</td>
                                <td>
                                    {{ $reservation->start_date?->format('M d, Y') ?? 'Not available' }}
                                    @if ($reservation->end_date)
                                        <small>to {{ $reservation->end_date->format('M d, Y') }}</small>
                                    @endif
                                </td>
                                <td>
                                    @forelse ($reservation->stalls as $stall)
                                        {{ $stall->stall_number }}@if (! $loop->last), @endif
                                    @empty
                                        Not recorded
                                    @endforelse
                                </td>
                                <td>₱{{ number_format((float) $reservation->total_amount, 2) }}</td>
                                <td>
                                    <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservation->reservation_status) }}">{{ $reservation->reservation_status }}</span>
                                </td>
                                <td>
                                    @forelse ($reservation->payments as $payment)
                                        <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($payment->payment_status) }}">{{ $payment->payment_status }}</span>
                                        <small>₱{{ number_format((float) $payment->amount, 2) }} · {{ $payment->payment_date?->format('M d, Y') ?? 'Date unavailable' }}</small>
                                    @empty
                                        No payment records
                                    @endforelse
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
