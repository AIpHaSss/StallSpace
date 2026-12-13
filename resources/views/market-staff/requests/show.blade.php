@extends('market-staff.layouts.app')

@section('title', 'Request Details')
@section('section', 'Vendor Requests')
@section('heading', 'Request #'.$vendorRequest->request_id)
@section('subheading', $vendorRequest->request_type === 'registration' ? 'Vendor registration request' : 'Vendor information update request')

@section('content')
    <section class="staff-panel">
        <div class="staff-request-meta">
            <span>Submitted {{ $vendorRequest->submitted_at?->format('M d, Y g:i A') ?? 'at an unknown time' }}</span>
            @if ($vendorRequest->vendor)
                <span>Vendor #{{ $vendorRequest->vendor->vendor_id }} · {{ $vendorRequest->vendor->full_name }}</span>
            @endif
            <span>
                Status:
                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($vendorRequest->status) }}">{{ $vendorRequest->status }}</span>
            </span>
        </div>

        <div class="staff-section-heading">
            <div>
                <h2>Submitted information</h2>
                <p>Only permitted vendor profile fields are included in this request.</p>
            </div>
        </div>

        @if ($submittedFields === [])
            <div class="staff-empty"><strong>No submitted fields</strong><p>The request does not contain displayable vendor profile information.</p></div>
        @else
            <div class="staff-change-list">
                @foreach ($submittedFields as $field)
                    <div class="staff-change-item">
                        <strong>{{ $field['label'] }}</strong>
                        <p>{{ filled($field['value']) ? $field['value'] : 'Not provided' }}</p>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($vendorRequest->status !== 'Pending')
            <div class="staff-review-note">
                <strong>{{ $vendorRequest->status }} by {{ $vendorRequest->reviewer ? trim($vendorRequest->reviewer->first_name.' '.$vendorRequest->reviewer->last_name) : 'Market Administrator' }}</strong>
                @if ($vendorRequest->reviewed_at)
                    <p>Reviewed {{ $vendorRequest->reviewed_at->format('M d, Y g:i A') }}</p>
                @endif
                @if ($vendorRequest->review_remarks)
                    <p>{{ $vendorRequest->review_remarks }}</p>
                @elseif ($vendorRequest->status === 'Rejected')
                    <p>No review remarks were recorded.</p>
                @endif
            </div>
        @else
            <div class="staff-review-note">
                This request is awaiting Market Administrator review. You can continue to view its status here.
            </div>
        @endif

        <div class="staff-vendor-actions staff-actions-spaced">
            <a class="staff-button staff-button-secondary" href="{{ route('market-staff.requests.index') }}">Back to requests</a>
            <a class="staff-button staff-button-secondary" href="{{ route('market-staff.vendors.index') }}">My Vendors</a>
        </div>
    </section>
@endsection
