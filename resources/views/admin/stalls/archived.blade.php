@extends('layouts.admin')

@section('title', 'Archived Stalls')
@section('section', 'Stall Management')
@section('heading', 'Archived stalls')
@section('subheading', 'Review and restore archived stall records without recreating them.')

@section('content')

@if (session('success'))
    <div class="alert alert-success" style="margin-bottom: 15px;">
        {{ session('success') }}
    </div>
@endif

@error('stall')
    <div class="alert alert-danger" style="margin-bottom: 15px;">
        {{ $message }}
    </div>
@enderror

<div class="actions" style="margin-bottom: 15px;">
    <a class="btn btn-outline" href="{{ route('admin.stalls.index') }}">Active stalls</a>
    <a class="btn btn-primary" href="{{ route('admin.stalls.archived') }}">Archived stalls</a>
</div>

<section class="panel">
    <form method="GET" action="{{ route('admin.stalls.archived') }}" class="filters">
        <div class="field">
            <label for="archived-stall-search">Search stalls</label>
            <input
                id="archived-stall-search"
                type="search"
                name="q"
                value="{{ request('q') }}"
                placeholder="Stall number, section, location, or map ID"
            >
        </div>

        <div class="field">
            <label for="archived-stall-section">Market section</label>
            <select id="archived-stall-section" name="stall_type">
                <option value="">All Sections</option>
                @foreach ($sections as $section)
                    <option value="{{ $section }}" @selected(request('stall_type') === $section)>
                        {{ $section }}
                    </option>
                @endforeach
            </select>
        </div>

        <button class="btn btn-primary" type="submit">Search</button>
        <a class="btn btn-outline" href="{{ route('admin.stalls.archived') }}">Clear filters</a>
    </form>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Stall</th>
                    <th>Section</th>
                    <th>Location</th>
                    <th>Monthly rental</th>
                    <th>Market staff</th>
                    <th>Archived</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($stalls as $stall)
                    <tr>
                        <td class="strong">{{ $stall->stall_number }}</td>
                        <td>{{ $stall->stall_type ?? 'Not recorded' }}</td>
                        <td>{{ $stall->stall_location ?? 'Not recorded' }}</td>
                        <td class="strong" style="white-space: nowrap;">
                            ₱{{ number_format((float) ($stall->rental_price ?? 0), 2) }}
                        </td>
                        <td>{{ $stall->staff?->full_name ?? 'Not assigned' }}</td>
                        <td>
                            <span class="pill pill-gray">Archived</span>
                            <div class="hint">
                                {{ $stall->archived_at?->format('M j, Y g:i A') ?? 'Time not recorded' }}
                                @if ($stall->archived_by)
                                    <br>by {{ $stall->archived_by }}
                                @endif
                            </div>
                        </td>
                        <td>
                            <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                                <a class="edit-link" href="{{ route('admin.stalls.archived.show', $stall) }}">
                                    View
                                </a>
                                <form
                                    method="POST"
                                    action="{{ route('admin.stalls.restore', $stall) }}"
                                    onsubmit="return confirm('Restore stall {{ $stall->stall_number }}? Its existing record and status will be preserved.');"
                                >
                                    @csrf
                                    @method('PATCH')
                                    <button class="btn btn-primary" type="submit">Restore</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="empty">No archived stalls found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $stalls->links('vendor.pagination.stallspace', ['recordLabel' => 'archived stalls']) }}
</section>

@endsection
