@extends('super-admin.layouts.app')

@section('title', 'Administrator Management')
@section('section', 'Account administration')
@section('heading', 'Administrator Management')
@section('subheading', 'Search, review, and manage Market Administrator accounts.')

@section('content')
    @include('super-admin.administrators._feedback')

    @unless ($statusColumnAvailable)
        <div class="flash error" role="alert">
            Account status controls and new account creation require the administrator status migration.
            Run <code>php artisan migrate</code> after reviewing the new migration.
        </div>
    @endunless

    <div class="admin-toolbar">
        <form class="filter-form" method="GET" action="{{ route('super-admin.administrators.index') }}" data-loading>
            <div class="filter-field">
                <label for="q">Search name, username, or Login ID</label>
                <input id="q" name="q" type="search" value="{{ $search }}" maxlength="100" placeholder="Search by name, username, or Login ID...">
            </div>
            <div class="filter-field">
                <label for="status">Account status</label>
                <select id="status" name="status" @disabled(! $statusColumnAvailable)>
                    <option value="">All statuses</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                </select>
            </div>
            <button class="button" type="submit" data-loading-label="Searching...">Search</button>
            @if ($search !== '' || $status !== '')
                <a class="button secondary" href="{{ route('super-admin.administrators.index') }}">Clear filters</a>
            @endif
        </form>

        @if ($statusColumnAvailable)
            <a class="button" href="{{ route('super-admin.administrators.create') }}">Create Administrator</a>
        @else
            <span class="button secondary" aria-disabled="true" title="Apply the administrator status migration first">Create Administrator</span>
        @endif
    </div>

    <div class="data-table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">ID</th>
                    <th scope="col">Login ID</th>
                    <th scope="col">First name</th>
                    <th scope="col">Last name</th>
                    <th scope="col">Username</th>
                    <th scope="col">Status</th>
                    <th scope="col">Created</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($administrators as $administrator)
                    <tr>
                        <td>{{ $administrator->admin_id }}</td>
                        <td>{{ $administrator->loginId() }}</td>
                        <td>{{ $administrator->first_name }}</td>
                        <td>{{ $administrator->last_name }}</td>
                        <td>{{ $administrator->username }}</td>
                        <td>
                            @if ($statusColumnAvailable)
                                <span class="account-status {{ $administrator->is_active ? 'active' : 'inactive' }}">
                                    {{ $administrator->is_active ? 'Active' : 'Inactive' }}
                                </span>
                            @else
                                <span class="account-status pending">Migration required</span>
                            @endif
                        </td>
                        <td>{{ $administrator->created_at?->format('M j, Y') ?? 'Not recorded' }}</td>
                        <td>
                            <div class="row-actions">
                                <a class="button secondary small" href="{{ route('super-admin.administrators.show', $administrator->admin_id) }}">View</a>
                                <a class="button secondary small" href="{{ route('super-admin.administrators.edit', $administrator->admin_id) }}">Edit</a>
                                <a class="button secondary small" href="{{ route('super-admin.administrators.password.edit', $administrator->admin_id) }}">Reset password</a>
                                @if ($statusColumnAvailable)
                                    <form method="POST" action="{{ route('super-admin.administrators.status', $administrator->admin_id) }}" data-loading onsubmit="return confirm('{{ $administrator->is_active ? 'Deactivate' : 'Activate' }} this administrator account?')">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="is_active" value="{{ $administrator->is_active ? 0 : 1 }}">
                                        <button class="button small {{ $administrator->is_active ? 'danger' : '' }}" type="submit" data-loading-label="Updating...">
                                            {{ $administrator->is_active ? 'Deactivate' : 'Activate' }}
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="empty-panel" colspan="8">
                            {{ $search !== '' || $status !== '' ? 'No administrators match these filters.' : 'No Market Administrator accounts have been created yet.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $administrators->links('vendor.pagination.stallspace', ['recordLabel' => 'administrators']) }}
@endsection
