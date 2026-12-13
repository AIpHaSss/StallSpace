@extends('layouts.admin')
@section('title', 'Vendors')
@section('section', 'Vendor Management')
@section('heading', 'Vendor directory')
@section('subheading', 'Manage vendor records, contact details, and stall assignments.')

@section('actions')
<a class="btn btn-primary" href="{{ route('admin.vendors.create') }}">
    @include('partials.icon', ['name' => 'plus']) Register Vendor
</a>
@endsection

@section('content')
@php
    $stats = [
        ['Total vendors', $totalVendors, 'Registered in the market', 'users'],
        ['Active vendors', $activeVendors, 'Currently operating', 'user-check'],
        ['Pending vendors', $pendingVendors, 'Awaiting activation', 'clock'],
        ['Inactive vendors', $inactiveVendors, 'Records retained', 'users'],
    ];

    $pillFor = [
        'Active' => 'pill-green',
        'Pending' => 'pill-yellow',
        'Inactive' => 'pill-gray'
    ];
@endphp

<div class="stat-grid">
    @foreach ($stats as [$label, $value, $note, $icon])
        <div class="stat">
            <div class="stat-top">
                <span>{{ $label }}</span>
                @include('partials.icon', ['name' => $icon])
            </div>

            <strong>{{ $value }}</strong>
            <small>{{ $note }}</small>
        </div>
    @endforeach
</div>

<section class="panel">

    {{-- SEARCH AND FILTERS --}}
    <form method="GET" action="{{ route('admin.vendors.index') }}" class="filters">

        <div class="search">
            @include('partials.icon', ['name' => 'search'])

            <input
                type="search"
                name="q"
                value="{{ request('q') }}"
                placeholder="Search by name, business, phone, or stall..."
            >
        </div>

        <select name="status" data-autosubmit>
            <option value="">All statuses</option>

            @foreach (\App\Models\Vendor::STATUSES as $s)
                <option value="{{ $s }}" @selected(request('status') === $s)>
                    {{ $s }}
                </option>
            @endforeach
        </select>

        <select name="section" data-autosubmit>
            <option value="">All sections</option>

            @foreach ($sections as $s)
                <option value="{{ $s }}" @selected(request('section') === $s)>
                    {{ $s }}
                </option>
            @endforeach
        </select>

    </form>

    {{-- VENDOR TABLE --}}
    <div class="table-wrap">

        <table class="table">

            <thead>
                <tr>
                    <th>Vendor ↑</th>
                    <th>Business name</th>
                    <th>Contact information</th>
                    <th>Market staff</th>
                    <th>Assigned stalls</th>
                    <th>Registration readiness</th>
                    <th>Approval / activation</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody>

            @forelse ($vendors as $v)

                @php
                    $stalls = $v->currentReservation?->stalls ?? collect();

                    $hasHistory = $v->reservations()->exists()
                        || $v->documents()->exists();
                @endphp

                <tr>

                    {{-- VENDOR INFORMATION --}}
                    <td>
                        <div class="vendor-cell">

                            <span class="avatar av-{{ $v->vendor_id % 6 }}">
                                {{ $v->initials }}
                            </span>

                            <div>
                                <span class="strong">{{ $v->full_name }}</span>
                                <small>{{ $v->code }}</small>
                            </div>

                        </div>
                    </td>

                    {{-- BUSINESS INFORMATION --}}
                    <td>
                        <span class="strong">
                            {{ $v->business_name ?? '—' }}
                        </span>

                        <small>{{ $v->business_type }}</small>
                    </td>

                    {{-- CONTACT INFORMATION --}}
                    <td>
                        {{ $v->contact_number }}

                        <small>{{ $v->email }}</small>
                    </td>

                    {{-- ASSIGNED MARKET STAFF --}}
                    <td>
                        @if ($v->staff)
                            {{ $v->staff->full_name }}
                        @else
                            Not assigned
                            <small>Awaiting assignment</small>
                        @endif
                    </td>

                    {{-- ASSIGNED STALLS --}}
                    <td>

                        @forelse ($stalls as $stall)

                            <span class="strong">
                                {{ $stall->stall_number }}
                            </span>

                            <small>{{ $stall->stall_type }}</small>

                        @empty

                            Not assigned
                            <small>Awaiting assignment</small>

                        @endforelse

                    </td>

                    {{-- REGISTRATION, EMAIL, AND DOCUMENT STATUS --}}
                    <td>
                        @if (in_array((int) $v->vendor_id, $adminAssistedVendorIds, true))
                            <span class="strong">Admin-assisted registration</span>
                        @elseif (in_array((int) $v->vendor_id, $selfRegisteredVendorIds, true))
                            <span class="strong">Vendor self-registration</span>
                        @else
                            <span class="strong">Existing / other</span>
                        @endif

                        <small>
                            Email:
                            {{ $v->account?->email_verified_at ? 'Verified' : 'Not verified' }}
                        </small>

                        @php($missingDocuments = $v->missingRequiredDocuments())
                        <small>
                            Required documents:
                            {{ $missingDocuments === [] ? 'Complete' : 'Pending ('.count($missingDocuments).')' }}
                        </small>
                    </td>

                    {{-- VENDOR STATUS --}}
                    <td>
                        <span class="pill {{ $pillFor[$v->status] ?? '' }}">
                            {{ $v->status }}
                        </span>
                        @if ($v->status === 'Pending')
                            <small>Awaiting required document verification</small>
                        @endif
                    </td>

                    {{-- ACTIONS --}}
                    <td>

                        <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">

                            {{-- EDIT --}}
                            <a
                                class="edit-link"
                                href="{{ route('admin.vendors.edit', $v) }}"
                            >
                                @include('partials.icon', ['name' => 'edit'])
                                Edit
                            </a>

                            {{-- RECORDS LABEL --}}
                            @if ($hasHistory)
                                <span
                                    class="hint"
                                    title="This vendor has reservation or document history."
                                >
                                    Has Records
                                </span>
                            @endif

                        </div>

                    </td>

                </tr>

            @empty

                <tr>
                    <td colspan="8" class="empty">
                        No vendors match your search.
                    </td>
                </tr>

            @endforelse

            </tbody>

        </table>

    </div>

    {{ $vendors->links('vendor.pagination.stallspace', ['recordLabel' => 'vendors']) }}

</section>

<p class="muted tiny">
    Vendor information is for authorized market administration use only.
</p>

@endsection
