@extends('layouts.admin')

@section('title', 'Market Staff')
@section('section', 'Market Staff Management')
@section('heading', 'Market Staff directory')
@section('subheading', 'Manage staff information, employment status, and vendor assignments.')

@section('actions')
<a class="btn btn-primary" href="{{ route('admin.market-staff.create') }}">
    @include('partials.icon', ['name' => 'plus']) Add Market Staff
</a>
@endsection

@section('content')

@php
    $stats = [
        ['Total staff', $totalStaff, 'Registered market staff', 'users'],
        ['Active staff', $activeStaff, 'Currently active', 'user-check'],
        ['Inactive staff', $inactiveStaff, 'Records retained', 'users'],
    ];

    $pillFor = [
        'Active' => 'pill-green',
        'Inactive' => 'pill-gray',
    ];
@endphp

{{-- STAFF STATISTICS --}}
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
    <form method="GET"
          action="{{ route('admin.market-staff.index') }}"
          class="filters">

        <div class="search">
            @include('partials.icon', ['name' => 'search'])

            <input
                type="search"
                name="q"
                value="{{ request('q') }}"
                placeholder="Search by staff name, email, or contact number..."
            >
        </div>

        <select name="status" data-autosubmit>
            <option value="">All statuses</option>

            <option value="Active" @selected(request('status') === 'Active')>
                Active
            </option>

            <option value="Inactive" @selected(request('status') === 'Inactive')>
                Inactive
            </option>
        </select>

    </form>

    {{-- STAFF TABLE --}}
    <div class="table-wrap">

        <table class="table">

            <thead>
                <tr>
                    <th>Staff member</th>
                    <th>Contact information</th>
                    <th>Login access</th>
                    <th>Assigned vendors</th>
                    <th>Status</th>
                    <th>Registered</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody>

            @forelse ($staffMembers as $staff)

                <tr>

                    {{-- STAFF INFORMATION --}}
                    <td>
                        <div class="vendor-cell">

                            <span class="avatar av-{{ $staff->staff_id % 6 }}">
                                {{ strtoupper(substr($staff->first_name, 0, 1) . substr($staff->last_name, 0, 1)) }}
                            </span>

                            <div>
                                <span class="strong">
                                    {{ $staff->full_name }}
                                </span>

                                <small>
                                    STAFF-{{ str_pad($staff->staff_id, 4, '0', STR_PAD_LEFT) }}
                                </small>
                            </div>

                        </div>
                    </td>

                    {{-- CONTACT INFORMATION --}}
                    <td>
                        {{ $staff->contact_number ?: 'No contact number' }}

                        <small>
                            {{ $staff->email ?: 'No email registered' }}
                        </small>
                    </td>

                    {{-- LOGIN CREDENTIAL STATUS --}}
                    <td>
                        @if ($staff->activation_required)
                            <span class="pill pill-yellow">Activation pending</span>
                            <small>{{ $staff->username }}</small>
                        @elseif ($staff->hasLoginCredentials())
                            <span class="pill pill-green">Configured</span>
                            <small>
                                {{ $staff->must_change_password ? 'Password change required' : 'Ready to sign in' }}
                            </small>
                        @else
                            <span class="pill pill-gray">Not configured</span>
                        @endif
                    </td>

                    {{-- ASSIGNED VENDORS --}}
                    <td>
                        <span class="strong">
                            {{ $staff->vendors_count }}
                            {{ $staff->vendors_count === 1 ? 'Vendor' : 'Vendors' }}
                        </span>

                        <small>Currently assigned</small>
                    </td>

                    {{-- STAFF STATUS --}}
                    <td>
                        <span class="pill {{ $pillFor[$staff->status] ?? 'pill-gray' }}">
                            {{ $staff->status }}
                        </span>
                    </td>

                    {{-- REGISTRATION DATE --}}
                    <td>
                        {{ $staff->created_at?->format('d M Y') ?? '—' }}
                    </td>

                    {{-- ACTIONS --}}
                    <td>

                        <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">

                            {{-- VIEW --}}
                            <a
                                class="edit-link"
                                href="{{ route('admin.market-staff.show', $staff) }}"
                            >
                                View
                            </a>

                            {{-- EDIT --}}
                            <a
                                class="edit-link"
                                href="{{ route('admin.market-staff.edit', $staff) }}"
                            >
                                @include('partials.icon', ['name' => 'edit'])
                                Edit
                            </a>

                            {{-- ACTIVATE / DEACTIVATE --}}
                            <form
                                method="POST"
                                action="{{ route('admin.market-staff.status', $staff) }}"
                                onsubmit="return confirm('Are you sure you want to {{ $staff->status === 'Active' ? 'deactivate' : 'activate' }} this staff member?')"
                            >

                                @csrf
                                @method('PATCH')

                                <button
                                    type="submit"
                                    class="edit-link"
                                    style="border:none; background:none; cursor:pointer; font:inherit; padding:0; color:{{ $staff->status === 'Active' ? '#dc2626' : '#15803d' }};"
                                >
                                    {{ $staff->status === 'Active' ? 'Deactivate' : 'Activate' }}
                                </button>

                            </form>

                        </div>

                    </td>

                </tr>

            @empty

                <tr>
                    <td colspan="6" class="empty">
                        No Market Staff members match your search.
                    </td>
                </tr>

            @endforelse

            </tbody>

        </table>

    </div>

    {{ $staffMembers->links('vendor.pagination.stallspace', ['recordLabel' => 'staff members']) }}

</section>

<p class="muted tiny">
    Market Staff records are for authorized market administration use only.
    Inactive staff records and their historical assignments are retained.
</p>

@endsection
