@extends('market-staff.layouts.app')

@section('title', 'My Stalls')
@section('section', 'Stall Directory')
@section('heading', 'My Stalls')
@section('subheading', 'View the stalls currently assigned to your Market Staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Assigned stall directory</h2>
                <p>{{ $stalls->total() }} non-archived stall(s) currently assigned to you.</p>
            </div>
            <span class="staff-status">Read-only</span>
        </div>

        <form method="GET" action="{{ route('market-staff.stalls.index') }}" class="staff-filter-grid">
            <div class="staff-form-field">
                <label for="stall-search">Search</label>
                <input
                    id="stall-search"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    maxlength="100"
                    placeholder="Stall number, location, or map ID"
                >
            </div>
            <div class="staff-form-field">
                <label for="stall-status">Status</label>
                <select id="stall-status" name="status">
                    <option value="">All statuses</option>
                    @foreach (\App\Models\Stall::STATUSES as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                            {{ $status }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="staff-form-field">
                <label for="stall-block">Block</label>
                <select id="stall-block" name="block">
                    <option value="">All assigned blocks</option>
                    @foreach ($assignedBlocks as $blockNumber)
                        <option value="{{ $blockNumber }}" @selected((string) ($filters['block'] ?? '') === (string) $blockNumber)>
                            Block {{ $blockNumber }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="staff-vendor-actions">
                <button class="staff-button staff-button-secondary" type="submit">Apply filters</button>
                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null) || filled($filters['block'] ?? null))
                    <a class="staff-button staff-button-secondary" href="{{ route('market-staff.stalls.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Stall</th>
                        <th scope="col">Category</th>
                        <th scope="col">Block</th>
                        <th scope="col">Location / map ID</th>
                        <th scope="col">Rental price</th>
                        <th scope="col">Status</th>
                        <th scope="col">Details</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($stalls as $stall)
                        <tr>
                            <td><span class="staff-table-strong">{{ $stall->stall_number }}</span></td>
                            <td>{{ $stall->stall_type ?: 'Not recorded' }}</td>
                            <td>{{ $stall->block_number !== null ? 'Block '.$stall->block_number : 'Not assigned' }}</td>
                            <td>
                                {{ $stall->stall_location ?: 'Location not recorded' }}
                                @if ($stall->map_id)
                                    <small>{{ $stall->map_id }}</small>
                                @endif
                            </td>
                            <td>{{ $stall->rental_price !== null ? '₱'.number_format((float) $stall->rental_price, 2) : 'Not recorded' }}</td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($stall->stall_status ?: 'unknown') }}">
                                    {{ $stall->stall_status ?: 'Not recorded' }}
                                </span>
                            </td>
                            <td>
                                <a
                                    class="staff-button staff-button-secondary"
                                    href="{{ route('market-staff.stalls.show', $stall->stall_id) }}"
                                >
                                    View details
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="staff-empty-cell">
                                @if (filled($filters['q'] ?? null) || filled($filters['status'] ?? null) || filled($filters['block'] ?? null))
                                    No assigned stalls match these filters.
                                @else
                                    No non-archived stalls are currently assigned to your account.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $stalls->links('vendor.pagination.stallspace', ['recordLabel' => 'stalls']) }}
    </section>
@endsection
