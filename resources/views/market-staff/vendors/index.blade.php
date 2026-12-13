@extends('market-staff.layouts.app')

@section('title', 'My Vendors')
@section('section', 'Vendor Management')
@section('heading', 'My Vendors')
@section('subheading', 'View vendors currently assigned to your Market Staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Assigned vendor directory</h2>
                <p>{{ $vendors->total() }} vendor record(s) currently assigned to you.</p>
            </div>
            <a class="staff-button staff-button-primary" href="{{ route('market-staff.vendors.create') }}">
                Submit registration request
            </a>
        </div>

        <form method="GET" action="{{ route('market-staff.vendors.index') }}" class="staff-filter-grid">
            <div class="staff-form-field">
                <label for="vendor-search">Search</label>
                <input
                    id="vendor-search"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    maxlength="100"
                    placeholder="Vendor name, business, or ID"
                >
            </div>
            <div class="staff-form-field">
                <label for="vendor-status">Status</label>
                <select id="vendor-status" name="status">
                    <option value="">All statuses</option>
                    @foreach (\App\Models\Vendor::STATUSES as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                            {{ $status }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-secondary" type="submit">Apply filters</button>
                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.vendors.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Vendor</th>
                        <th scope="col">Business</th>
                        <th scope="col">Contact</th>
                        <th scope="col">Assigned staff</th>
                        <th scope="col">Documents</th>
                        <th scope="col">Status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($vendors as $vendor)
                        @php($progress = $documentProgress[$vendor->vendor_id])
                        <tr>
                            <td>
                                <span class="staff-table-strong">#{{ $vendor->vendor_id }} · {{ $vendor->full_name }}</span>
                            </td>
                            <td>
                                {{ $vendor->business_name }}
                                @if ($vendor->business_type)
                                    <small>{{ $vendor->business_type }}</small>
                                @endif
                            </td>
                            <td>
                                <div class="staff-contact-info">
                                    @if ($vendor->contact_number)
                                        <span class="staff-contact-phone">{{ $vendor->contact_number }}</span>
                                    @endif
                                    @if ($vendor->email)
                                        <small class="staff-contact-email">{{ $vendor->email }}</small>
                                    @endif
                                </div>
                            </td>
                            <td>{{ $vendor->staff?->full_name ?? 'Not assigned' }}</td>
                            <td>
                                <span class="staff-status {{ $progress['complete'] ? 'staff-status-active' : 'staff-status-pending' }}">
                                    {{ $progress['verified'] }}/{{ $progress['required'] }} verified
                                </span>
                            </td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($vendor->status) }}">
                                    {{ $vendor->status }}
                                </span>
                            </td>
                            <td>
                                <div class="staff-vendor-actions">
                                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.vendors.show', $vendor->vendor_id) }}">View</a>
                                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.vendors.update-request.edit', $vendor->vendor_id) }}">Request update</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="staff-empty-cell">
                                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null))
                                    No assigned vendors match these filters.
                                @else
                                    No vendors are currently assigned to your account.
                                    <a href="{{ route('market-staff.vendors.create') }}">Submit a registration request</a> to begin.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $vendors->links('vendor.pagination.stallspace', ['recordLabel' => 'vendors']) }}
    </section>
@endsection
