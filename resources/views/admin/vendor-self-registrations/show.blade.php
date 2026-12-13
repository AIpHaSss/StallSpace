@extends('layouts.admin')

@section('title', 'Review Vendor Self-Registration')
@section('section', 'Vendor Management')
@section('heading', 'Self-registration request #'.$registration->request_id)
@section('subheading', 'Review the submitted vendor information and account request.')

@section('back')
    <a class="btn btn-soft btn-sm" href="{{ route('admin.vendor-self-registrations.index') }}">← Back to self-registration requests</a>
@endsection

@section('content')
    @php($data = $registration->submitted_data)
    <div class="stat-grid">
        <div class="stat">
            <div class="stat-top"><span>Request status</span></div>
            <strong>{{ $registration->status }}</strong>
            <small>Submitted {{ $registration->submitted_at?->format('M d, Y g:i A') ?? 'date unavailable' }}</small>
        </div>
        <div class="stat">
            <div class="stat-top"><span>Review</span></div>
            <strong>{{ $registration->reviewer ? trim($registration->reviewer->first_name.' '.$registration->reviewer->last_name) : 'Not reviewed' }}</strong>
            <small>{{ $registration->reviewed_at?->format('M d, Y g:i A') ?? 'Awaiting review' }}</small>
        </div>
        @if ($registration->vendor)
            <div class="stat">
                <div class="stat-top"><span>Created vendor</span></div>
                <strong>{{ $registration->vendor->full_name }}</strong>
                <small>{{ $registration->vendor->code }} · {{ $registration->vendor->status }}</small>
            </div>
        @endif
    </div>

    <section class="panel">
        <h3>Submitted vendor information</h3>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr><th>First name</th><td>{{ $data['first_name'] ?? '—' }}</td></tr>
                    <tr><th>Middle name</th><td>{{ $data['middle_name'] ?? '—' }}</td></tr>
                    <tr><th>Last name</th><td>{{ $data['last_name'] ?? '—' }}</td></tr>
                    <tr><th>Business name</th><td>{{ $data['business_name'] ?? '—' }}</td></tr>
                    <tr><th>Business type</th><td>{{ $data['business_type'] ?? '—' }}</td></tr>
                    <tr><th>Mobile number</th><td>{{ $data['contact_number'] ?? '—' }}</td></tr>
                    <tr><th>Email</th><td>{{ $data['email'] ?? '—' }}</td></tr>
                    <tr><th>Address</th><td>{{ $data['address'] ?? '—' }}</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    @if ($registration->status === 'Pending')
        <section class="panel">
            <h3>Review request</h3>
            <form method="POST" action="{{ route('admin.vendor-self-registrations.approve', $registration->request_id) }}">
                @csrf
                <div class="field">
                    <label for="approve-remarks">Approval remarks <span class="muted">(optional)</span></label>
                    <textarea id="approve-remarks" name="review_remarks" maxlength="1000" rows="3">{{ old('review_remarks') }}</textarea>
                    @error('review_remarks') <small class="error">{{ $message }}</small> @enderror
                </div>
                <button class="btn btn-primary" type="submit">Approve vendor registration</button>
            </form>
            <hr>
            <form method="POST" action="{{ route('admin.vendor-self-registrations.reject', $registration->request_id) }}">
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
            <p><strong>{{ $registration->status }}</strong>
                @if ($registration->reviewer)
                    by {{ trim($registration->reviewer->first_name.' '.$registration->reviewer->last_name) }}
                @endif
                @if ($registration->reviewed_at)
                    on {{ $registration->reviewed_at->format('M d, Y g:i A') }}
                @endif
            </p>
            <p><strong>Remarks:</strong> {{ $registration->review_remarks ?: 'No remarks recorded.' }}</p>
        </section>
    @endif
@endsection
