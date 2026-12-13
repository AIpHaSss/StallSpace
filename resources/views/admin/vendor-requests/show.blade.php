@extends('layouts.admin')

@section('title', 'Review Vendor Request')
@section('section', 'Vendor Management')
@section('heading', 'Vendor request #'.$vendorRequest->request_id)
@section('subheading', $vendorRequest->request_type === 'registration' ? 'Vendor registration request' : 'Vendor information update request')

@section('back')
    <a class="btn btn-soft btn-sm" href="{{ route('admin.vendor-requests.index') }}">← Back to vendor requests</a>
@endsection

@section('content')
    <div class="stat-grid">
        <div class="stat">
            <div class="stat-top"><span>Request status</span></div>
            <strong>{{ $vendorRequest->status }}</strong>
            <small>{{ ucfirst($vendorRequest->request_type) }} request #{{ $vendorRequest->request_id }}</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Submitted by</span></div>
            <strong>{{ $vendorRequest->staff?->full_name ?? 'Staff record unavailable' }}</strong>
            <small>Staff ID #{{ $vendorRequest->staff_id }}{{ $vendorRequest->staff?->email ? ' · '.$vendorRequest->staff->email : '' }}</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Submission date</span></div>
            <strong>{{ $vendorRequest->submitted_at?->format('M d, Y') ?? 'Not available' }}</strong>
            <small>{{ $vendorRequest->submitted_at?->format('g:i A') ?? '' }}</small>
        </div>
    </div>

    @if ($vendorRequest->vendor)
        <section class="panel">
            <div class="panel-head">
                <h3>Related vendor</h3>
                <span class="pill {{ ['Active' => 'pill-green', 'Pending' => 'pill-yellow', 'Inactive' => 'pill-gray'][$vendorRequest->vendor->status] ?? 'pill-gray' }}">
                    {{ $vendorRequest->vendor->status }}
                </span>
            </div>
            <p><strong>#{{ $vendorRequest->vendor->vendor_id }} · {{ $vendorRequest->vendor->full_name }}</strong></p>
            <p>{{ $vendorRequest->vendor->business_name }}</p>
            @if ($vendorRequest->request_type === 'registration' && $vendorRequest->status === 'Approved')
                <a class="btn btn-outline btn-sm" href="{{ route('admin.vendors.edit', $vendorRequest->vendor->vendor_id) }}">
                    Open vendor record
                </a>
            @endif
        </section>
    @endif

    <section class="panel">
        <h3>Submitted information</h3>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Field</th>
                        @if ($vendorRequest->request_type === 'update')
                            <th>Current value</th>
                        @endif
                        <th>Requested value</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($submittedFields as $field)
                        <tr>
                            <td class="strong">{{ $field['label'] }}</td>
                            @if ($vendorRequest->request_type === 'update')
                                <td>{{ filled($field['current']) ? $field['current'] : 'Not provided' }}</td>
                            @endif
                            <td>{{ filled($field['requested']) ? $field['requested'] : 'Not provided' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $vendorRequest->request_type === 'update' ? 3 : 2 }}" class="empty">No displayable fields were submitted.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($vendorRequest->status === 'Pending')
        <section class="panel">
            <h3>Review request</h3>
            <form method="POST" action="{{ route('admin.vendor-requests.approve', $vendorRequest->request_id) }}">
                @csrf
                <div class="field">
                    <label for="approve-remarks">Approval remarks <span class="muted">(optional)</span></label>
                    <textarea id="approve-remarks" name="review_remarks" maxlength="1000" rows="3">{{ old('review_remarks') }}</textarea>
                    @error('review_remarks') <small class="error">{{ $message }}</small> @enderror
                </div>
                <button class="btn btn-primary" type="submit">Approve request</button>
            </form>

            <hr>

            <form method="POST" action="{{ route('admin.vendor-requests.reject', $vendorRequest->request_id) }}">
                @csrf
                <div class="field">
                    <label for="reject-remarks">Rejection remarks <span class="required">*</span></label>
                    <textarea id="reject-remarks" name="review_remarks" maxlength="1000" rows="3" required>{{ old('review_remarks') }}</textarea>
                    @error('review_remarks') <small class="error">{{ $message }}</small> @enderror
                </div>
                <button class="btn btn-danger" type="submit">Reject request</button>
            </form>
        </section>
    @else
        <section class="panel">
            <h3>Review history</h3>
            <p>
                <strong>{{ $vendorRequest->status }}</strong>
                @if ($vendorRequest->reviewer)
                    by {{ trim($vendorRequest->reviewer->first_name.' '.$vendorRequest->reviewer->last_name) }}
                @endif
                @if ($vendorRequest->reviewed_at)
                    on {{ $vendorRequest->reviewed_at->format('M d, Y g:i A') }}
                @endif
            </p>
            <p><strong>Remarks:</strong> {{ $vendorRequest->review_remarks ?: 'No remarks recorded.' }}</p>
        </section>
    @endif
@endsection
