@extends('market-staff.layouts.app')

@section('title', 'My Requests')
@section('section', 'Vendor Requests')
@section('heading', 'My Requests')
@section('subheading', 'Track vendor registration and information update requests submitted from your staff account.')

@section('content')
    <section class="staff-panel">
        <form method="GET" action="{{ route('market-staff.requests.index') }}" class="staff-filter-grid">
            <div class="staff-form-field">
                <label for="request-type">Request type</label>
                <select id="request-type" name="type">
                    <option value="">All request types</option>
                    <option value="registration" @selected(($filters['type'] ?? '') === 'registration')>Vendor registration</option>
                    <option value="update" @selected(($filters['type'] ?? '') === 'update')>Information update</option>
                </select>
            </div>
            <div class="staff-form-field">
                <label for="request-status">Status</label>
                <select id="request-status" name="status">
                    <option value="">All statuses</option>
                    @foreach (['Pending', 'Approved', 'Rejected'] as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ $status }}</option>
                    @endforeach
                </select>
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-secondary" type="submit">Apply filters</button>
                @if (filled($filters['type'] ?? null) || filled($filters['status'] ?? null))
                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.requests.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Request</th>
                        <th scope="col">Vendor</th>
                        <th scope="col">Submitted</th>
                        <th scope="col">Status</th>
                        <th scope="col">Reviewed by</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($vendorRequests as $vendorRequest)
                        @php($submitted = $vendorRequest->submitted_data)
                        <tr>
                            <td>
                                <span class="staff-table-strong">#{{ $vendorRequest->request_id }}</span>
                                <small>{{ $vendorRequest->request_type === 'registration' ? 'Registration' : 'Information update' }}</small>
                            </td>
                            <td>
                                @if ($vendorRequest->vendor)
                                    {{ $vendorRequest->vendor->full_name }}
                                @else
                                    {{ trim(($submitted['first_name'] ?? '').' '.($submitted['last_name'] ?? '')) ?: 'Registration request' }}
                                @endif
                                @if (! empty($submitted['business_name']))
                                    <small>{{ $submitted['business_name'] }}</small>
                                @endif
                            </td>
                            <td>{{ $vendorRequest->submitted_at?->format('M d, Y g:i A') ?? 'Not available' }}</td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($vendorRequest->status) }}">
                                    {{ $vendorRequest->status }}
                                </span>
                            </td>
                            <td>
                                @if ($vendorRequest->reviewer)
                                    {{ trim($vendorRequest->reviewer->first_name.' '.$vendorRequest->reviewer->last_name) }}
                                @else
                                    {{ $vendorRequest->status === 'Pending' ? 'Awaiting review' : 'Not available' }}
                                @endif
                            </td>
                            <td>
                                <a class="staff-button staff-button-secondary" href="{{ route('market-staff.requests.show', $vendorRequest->request_id) }}">View details</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="staff-empty-cell">
                                No matching requests yet.
                                <a href="{{ route('market-staff.vendors.index') }}">Go to My Vendors</a> to submit a vendor request.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $vendorRequests->links('vendor.pagination.stallspace', ['recordLabel' => 'requests']) }}
    </section>
@endsection
