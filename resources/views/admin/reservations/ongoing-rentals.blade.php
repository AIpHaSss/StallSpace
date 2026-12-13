
@extends('layouts.admin')

@section('title', 'Ongoing Rentals')
@section('section', 'Reservation Management')
@section('heading', 'Ongoing Rentals')
@section('subheading', 'Monitor active and upcoming stall rental periods.')

@section('content')
<section class="panel">

    {{-- ACTIVE RENTALS --}}
    <h3 style="margin-bottom: 15px;">Active Rentals</h3>
    <p class="hint" style="margin-bottom: 15px;">
        Confirmed reservations currently within their rental period.
    </p>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Reservation</th>
                    <th>Vendor</th>
                    <th>Stalls</th>
                    <th>Start Date</th>
                    <th>End Date</th>
                    <th>Total</th>
                    <th>Payment</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody>
                @forelse ($activeRentals as $r)
                    <tr>
                        <td class="strong">{{ $r->code }}</td>

                        <td>
                            {{ $r->vendor->full_name }}
                            <small>{{ $r->vendor->business_name }}</small>
                        </td>

                        <td>
                            @forelse ($r->stalls as $stall)
                                <span style="display: inline-block; margin: 2px 3px;">
                                    {{ $stall->stall_number }}
                                </span>
                            @empty
                                <span class="hint">No stall assigned</span>
                            @endforelse
                        </td>

                        <td>{{ $r->start_date->format('M d, Y') }}</td>
                        <td>{{ $r->end_date?->format('M d, Y') ?? 'Open-ended' }}</td>

                        <td>₱{{ number_format($r->total_amount, 2) }}</td>

                        <td>
                            <span class="pill plain
                                {{ $r->payment_status_label === 'Up-to-Date' ? 'pill-green' :
                                   ($r->payment_status_label === 'Partial' ? 'pill-yellow' : 'pill-red') }}">
                                {{ $r->payment_status_label }}
                            </span>
                        </td>

                        <td>
                            <a class="edit-link"
                               href="{{ route('admin.reservations.show', $r) }}">
                                Open
                            </a>

                            @if ($r->contract_finalization_status !== \App\Models\Reservation::CONTRACT_FINALIZED)
                                <button type="button"
                                        class="edit-link"
                                        onclick="openAddStallModal({{ $r->reservation_id }})">
                                    + Add Stall
                                </button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="empty">
                            No active rentals found.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $activeRentals->links('vendor.pagination.stallspace', ['recordLabel' => 'active rentals']) }}

    <hr style="margin: 30px 0; border: 0; border-top: 1px solid #e5e7eb;">

    {{-- UPCOMING RENTALS --}}
    <h3 style="margin-bottom: 15px;">Upcoming Rentals</h3>
    <p class="hint" style="margin-bottom: 15px;">
        Confirmed reservations scheduled to start in the future.
    </p>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Reservation</th>
                    <th>Vendor</th>
                    <th>Stalls</th>
                    <th>Start Date</th>
                    <th>End Date</th>
                    <th>Total</th>
                    <th>Payment</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody>
                @forelse ($upcomingRentals as $r)
                    <tr>
                        <td class="strong">{{ $r->code }}</td>

                        <td>
                            {{ $r->vendor->full_name }}
                            <small>{{ $r->vendor->business_name }}</small>
                        </td>

                        <td>
                            @forelse ($r->stalls as $stall)
                                <span style="display: inline-block; margin: 2px 3px;">
                                    {{ $stall->stall_number }}
                                </span>
                            @empty
                                <span class="hint">No stall assigned</span>
                            @endforelse
                        </td>

                        <td>{{ $r->start_date->format('M d, Y') }}</td>
                        <td>{{ $r->end_date?->format('M d, Y') ?? 'Open-ended' }}</td>

                        <td>₱{{ number_format($r->total_amount, 2) }}</td>

                        <td>
                            <span class="pill plain
                                {{ $r->payment_status_label === 'Up-to-Date' ? 'pill-green' :
                                   ($r->payment_status_label === 'Partial' ? 'pill-yellow' : 'pill-red') }}">
                                {{ $r->payment_status_label }}
                            </span>
                        </td>

                        <td>
                            <a class="edit-link"
                               href="{{ route('admin.reservations.show', $r) }}">
                                Open
                            </a>

                            @if ($r->contract_finalization_status !== \App\Models\Reservation::CONTRACT_FINALIZED)
                                <button type="button"
                                        class="edit-link"
                                        onclick="openAddStallModal({{ $r->reservation_id }})">
                                    + Add Stall
                                </button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="empty">
                            No upcoming rentals found.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $upcomingRentals->links('vendor.pagination.stallspace', ['recordLabel' => 'upcoming rentals']) }}

</section>


{{-- ADD STALL MODAL --}}
<div id="addStallModal"
     style="display:none; position:fixed; inset:0; background:rgba(0,0,0,.55);
            z-index:9999; align-items:center; justify-content:center; padding:20px;">

    <div style="background:white; width:100%; max-width:500px; padding:25px;
                border-radius:12px; max-height:90vh; overflow-y:auto;">

        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3>Add Stall to Existing Rental</h3>

            <button type="button"
                    onclick="closeAddStallModal()"
                    style="border:0; background:none; font-size:24px; cursor:pointer;">
                &times;
            </button>
        </div>

        <p class="hint" style="margin:10px 0 20px;">
            The additional stall will use its own rental period and separate charge.
            Responsibility will follow the stall's current owner. Existing reservation payment history will remain unchanged.
        </p>

        @if ($errors->any())
            <div style="background:#fee2e2; color:#991b1b; padding:12px;
                        border-radius:8px; margin-bottom:15px;">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <form id="addStallForm"
              method="POST"
              action="{{ route('admin.reservations.additional-stalls.store', ['reservation' => '__ID__']) }}">

            @csrf

            <div style="margin-bottom:15px;">
                <label for="additional_stall_id">Available Stall</label>

                <select name="stall_id"
                        id="additional_stall_id"
                        class="form-control"
                        required
                        style="width:100%; padding:10px; margin-top:6px;">

                    <option value="">Select a stall</option>

                    @foreach ($availableStalls as $stall)
                        <option value="{{ $stall->stall_id }}">
                            {{ $stall->stall_number }}
                            — {{ $stall->staff?->full_name ?? 'Owner unavailable' }}
                            — ₱{{ number_format($stall->rental_price, 2) }}/month
                        </option>
                    @endforeach

                </select>
            </div>

            <div style="margin-bottom:15px;">
                <label for="additional_start_date">Rental Start Date</label>

                <input type="date"
                       name="start_date"
                       id="additional_start_date"
                       class="form-control"
                       value="{{ old('start_date') }}"
                       required
                       style="width:100%; padding:10px; margin-top:6px;">
            </div>

            <div style="margin-bottom:20px;">
                <label for="additional_end_date">Rental End Date</label>

                <input type="date"
                       name="end_date"
                       id="additional_end_date"
                       class="form-control"
                       value="{{ old('end_date') }}"
                       required
                       style="width:100%; padding:10px; margin-top:6px;">
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button"
                        onclick="closeAddStallModal()"
                        class="edit-link">
                    Cancel
                </button>

                <button type="submit" class="btn btn-primary">
                    Add Stall
                </button>
            </div>

        </form>
    </div>
</div>


<script>
    function openAddStallModal(reservationId) {
        const modal = document.getElementById('addStallModal');
        const form = document.getElementById('addStallForm');
        const stallSelect = document.getElementById('additional_stall_id');

        const baseUrl = @json(route(
            'admin.reservations.additional-stalls.store',
            ['reservation' => '__ID__']
        ));

        form.action = baseUrl.replace('__ID__', reservationId);

        // Reset the dropdown
        stallSelect.value = '';

        modal.style.display = 'flex';
    }

    function closeAddStallModal() {
        document.getElementById('addStallModal').style.display = 'none';
    }

    document.getElementById('addStallModal').addEventListener('click', function(event) {
        if (event.target === this) {
            closeAddStallModal();
        }
    });
</script>

@endsection
