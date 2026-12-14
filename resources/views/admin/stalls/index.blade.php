@extends('layouts.admin')

@section('title', 'Stall Directory')
@section('section', 'Stall Management')
@section('heading', 'Stall directory')
@section('subheading', 'See which stalls are Available, Reserved, or Occupied.')

@section('content')

@if (session('success'))
    <div class="alert alert-success" style="margin-bottom: 15px;">
        {{ session('success') }}
    </div>
@endif

@if (session('error'))
    <div class="alert alert-danger" style="margin-bottom: 15px;">
        {{ session('error') }}
    </div>
@endif

@error('stall')
    <div class="alert alert-danger" style="margin-bottom: 15px;">
        {{ $message }}
    </div>
@enderror

<div class="actions" style="margin-bottom: 15px;">
    <a class="btn btn-primary" href="{{ route('admin.stalls.index') }}">Active stalls</a>
    <a class="btn btn-outline" href="{{ route('admin.stalls.archived') }}">Archived stalls</a>
</div>

@php
    $pillFor = [
        'Available' => 'pill-green',
        'Reserved' => 'pill-yellow',
        'Occupied' => 'pill-gray',
        'Under Maintenance' => 'pill-yellow'
    ];

    $form = $editing;
@endphp

{{-- STALL STATUS SUMMARY --}}
<div class="stat-grid" style="grid-template-columns: repeat(4, 1fr)">
    @foreach ([
        'Available' => 'Ready to reserve',
        'Reserved' => 'Pending reservation',
        'Occupied' => 'Confirmed to a vendor',
        'Under Maintenance' => 'Temporarily unavailable'
    ] as $label => $note)

        <div class="stat">
            <div class="stat-top">
                <span>{{ $label }}</span>
                @include('partials.icon', ['name' => 'store'])
            </div>

            <strong>{{ $counts[$label] ?? 0 }}</strong>
            <small>{{ $note }}</small>
        </div>

    @endforeach
</div>

{{-- GROUND FLOOR MAP AND SELECTED STALL DETAILS --}}
<div class="market-map-layout">

    {{-- GROUND FLOOR MAP --}}
    <section class="panel market-map-panel">

        <div style="margin-bottom: 15px;">
            <h3>Ground Floor Market Map</h3>
            <p class="hint">Click a stall to view its details.</p>
        </div>

        <div
            id="market-map-container"
            data-details-url="{{ route('admin.stalls.map-details', ['mapId' => '__MAP_ID__']) }}"
            style="width: 100%; overflow: auto; text-align: center;"
        >
            {!! file_get_contents(public_path('images/ground-floor-map.svg')) !!}
        </div>

    </section>

    {{-- SELECTED STALL INFORMATION --}}
    <section id="selected-stall-info" class="panel selected-stall-panel">

        <h3>Selected Stall</h3>

        {{-- DEFAULT DISPLAY --}}
        <div id="no-stall-selected">
            <div style="text-align: center; padding: 35px 10px;">
                <div style="font-size: 35px; margin-bottom: 12px;">🏪</div>
                <p class="hint">No stall selected</p>
                <p class="hint">Click a stall on the map to view its information.</p>
            </div>
        </div>

        {{-- SELECTED STALL DETAILS --}}
        <div id="stall-details" style="display: none;">

            <div style="margin: 20px 0;">
                <small class="hint">STALL NUMBER</small>
                <h2 id="selected-stall-number">None</h2>
            </div>

            <div class="field">
                <label>Map ID</label>
                <p id="selected-stall-id" class="strong">None</p>
            </div>

            <div class="field">
                <label>Section</label>
                <p id="selected-stall-section">Not available</p>
            </div>

            <div class="field">
                <label>Location</label>
                <p id="selected-stall-location">Not available</p>
            </div>

            <div class="field">
                <label>Assigned Market Staff</label>
                <p id="selected-stall-staff" class="strong">Not available</p>
            </div>

            <div class="field">
                <label>Status</label>
                <span id="selected-stall-status" class="pill pill-gray">
                    Not registered
                </span>
            </div>

            <p id="selected-stall-message" class="hint" style="margin-top: 15px;">
                Select a stall to see its details.
            </p>

        </div>


        {{-- MARKET SECTION LEGEND --}}
        <div style="margin-top: 25px; padding-top: 20px; border-top: 1px solid #e5e7eb;">

            <h3 style="margin-bottom: 15px;">Market Section Legend</h3>

            <img
                src="{{ asset('images/market-section-legend.svg') }}"
                alt="Market Section Legend"
                style="width: 100%; height: auto; display: block;"
            >

        </div>


    </section>

</div>

{{-- STALL TABLE AND EDIT FORM --}}
<div class="form-grid">

    {{-- STALL DIRECTORY TABLE --}}
    <section class="panel">

        <form
            method="GET"
            action="{{ route('admin.stalls.index') }}"
            class="filters stall-directory-filters"
        >

            <div class="field stall-filter-field stall-search-field">
                <label for="stall-search">Search stalls</label>

                <div class="search">
                    @include('partials.icon', ['name' => 'search'])

                    <input
                        id="stall-search"
                        type="search"
                        name="q"
                        value="{{ request('q') }}"
                        placeholder="Stall number, section, or location"
                    >
                </div>
            </div>

            <div class="field stall-filter-field">
                <label for="stall-status-filter">Status</label>
                <select id="stall-status-filter" name="status" data-autosubmit>
                    <option value="">All statuses</option>

                    @foreach (\App\Models\Stall::STATUSES as $s)
                        <option
                            value="{{ $s }}"
                            @selected(request('status') === $s)
                        >
                            {{ $s }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="field stall-filter-field">
                <label for="stall-section-filter">Market section</label>
                <select id="stall-section-filter" name="stall_type" data-autosubmit>
                    <option value="">All Sections</option>

                    @php
                        $sectionLabels = [
                            'GROCERY' => 'Grocery',
                            'TAILORING' => 'Tailoring',
                            'FOOTWEAR' => 'Footwear',
                            'GLASSWARE' => 'Glassware',
                            'RICE' => 'Rice',
                            'COMMERCIAL' => 'Commercial',
                            'RTW' => 'RTW',
                            'NATIVE' => 'Native',
                            'NOVELTY' => 'Novelty',
                            'SCHOOL/OFFICE SUPPLIES' => 'School/Office Supplies',
                        ];
                    @endphp

                    @foreach ($sections as $section)
                        <option
                            value="{{ $section }}"
                            @selected(request('stall_type') === $section)
                        >
                            {{ $sectionLabels[$section] }}
                        </option>
                    @endforeach
                </select>
            </div>

            <a class="btn btn-outline stall-clear-filters" href="{{ route('admin.stalls.index') }}">
                Clear filters
            </a>

        </form>

        <form id="bulkStallForm" method="POST">
            @csrf
            @method('PATCH')
        </form>

        <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin:15px 0;">
            <button type="button" id="selectSameBlock">
                Select same block
            </button>

            <button type="submit"
                    form="bulkStallForm"
                    formaction="{{ route('admin.stalls.maintenance') }}"
                    class="btn btn-outline"
                    onclick="return confirm('Place the selected stalls under maintenance?');">
                Mark as Under Maintenance
            </button>

            <button type="submit"
                    form="bulkStallForm"
                    formaction="{{ route('admin.stalls.reactivate') }}"
                    class="btn btn-primary"
                    onclick="return confirm('Reactivate the selected maintenance stalls?');">
                Reactivate Selected
            </button>
        </div>
        <p class="hint stall-bulk-scope">Selections apply only to stalls shown on this page.</p>

        @error('stall_ids')
            <p class="field-error" style="margin-bottom:12px;">{{ $message }}</p>
        @enderror

        <div class="table-wrap">
            <table class="table">

                <thead>
                    <tr>
                        <th>Select</th>
                        <th>Stall</th>
                        <th>Section</th>
                        <th>Location</th>
                        <th>Market staff</th>
                        <th>Monthly rental</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                    @forelse ($stalls as $s)

                        @php
                            $blockNumber = null;
                            if (preg_match('/^GF-BLOCK-(\d+)-STALL-\d+$/', (string) $s->map_id, $matches)) {
                                $blockNumber = $matches[1];
                            }
                        @endphp

                        <tr>

                            <td>
                                <input
                                    type="checkbox"
                                    class="stall-checkbox"
                                    name="stall_ids[]"
                                    value="{{ $s->stall_id }}"
                                    data-block="{{ $blockNumber ?? '' }}"
                                    form="bulkStallForm"
                                    aria-label="Select stall {{ $s->stall_number }}"
                                >
                            </td>

                            <td class="strong">
                                {{ $s->stall_number }}
                            </td>

                            <td>
                                {{ $s->stall_type }}
                            </td>

                            <td>
                                {{ $s->stall_location }}
                            </td>

                            <td>
                                {{ $s->staff?->full_name }}
                            </td>

                            {{-- MONTHLY RENTAL PRICE --}}
                            <td class="strong" style="white-space: nowrap;">
                                ₱{{ number_format((float) ($s->rental_price ?? 0), 2) }}
                            </td>

                            <td>
                                <span class="pill {{ $pillFor[$s->stall_status] ?? '' }}">
                                    {{ $s->stall_status }}
                                </span>
                            </td>

                           {{-- STALL ACTIONS --}}
                            <td>
                                <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">

                                    {{-- EDIT BUTTON --}}
                                    <a
                                        class="edit-link"
                                        href="{{ route('admin.stalls.index', ['edit' => $s->stall_id]) }}"
                                    >
                                        @include('partials.icon', ['name' => 'edit'])
                                        Edit
                                    </a>

                                    {{-- ARCHIVE BUTTON --}}
                                    <form
                                        method="POST"
                                        action="{{ route('admin.stalls.destroy', $s->stall_id) }}"
                                        onsubmit="return confirm('Are you sure you want to archive stall {{ $s->stall_number }}? It will no longer be available for new reservations. Historical records will be preserved.');"
                                        style="display: inline;"
                                    >
                                        @csrf
                                        @method('DELETE')

                                        <button
                                            type="submit"
                                            style="border: none; background: none; color: #dc2626; cursor: pointer; font: inherit; padding: 0;"
                                        >
                                            Archive
                                        </button>
                                    </form>

                                </div>
                            </td>

                        </tr>

                    @empty

                        <tr>
                            <td colspan="8" class="empty">
                                No stalls found.
                            </td>
                        </tr>

                    @endforelse

                </tbody>

            </table>
        </div>

        {{ $stalls->links('vendor.pagination.stallspace', ['recordLabel' => 'stalls']) }}

    </section>

    @if ($form)
        {{-- EDIT STALL FORM --}}
        <section class="panel">

            <h3>Edit stall {{ $form->stall_number }}</h3>

            <form method="POST" action="{{ route('admin.stalls.update', $form) }}">

                @csrf
                @method('PUT')

                <div class="field">
                    <label for="stall_number">
                        Stall number <span class="req">*</span>
                    </label>

                    <input
                        id="stall_number"
                        name="stall_number"
                        type="text"
                        placeholder="e.g. BLK-01-ST-01"
                        value="{{ old('stall_number', $form?->stall_number) }}"
                        required
                    >

                    @error('stall_number')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                {{-- MAP ID FIELD --}}
                <div class="field">
                    <label for="map_id">Map ID</label>

                    <input
                        id="map_id"
                        name="map_id"
                        type="text"
                        placeholder="e.g. GF-BLOCK-01-STALL-01"
                        value="{{ old('map_id', $form?->map_id) }}"
                    >

                    @error('map_id')
                        <p class="field-error">{{ $message }}</p>
                    @enderror

                    <p class="hint">
                        Enter the corresponding stall ID from the ground-floor map.
                    </p>
                </div>

                {{-- SECTION DROPDOWN --}}
                <div class="field">
                    <label for="stall_type">
                        Section <span class="req">*</span>
                    </label>

                    <select id="stall_type" name="stall_type" required>
                        <option value="">Select a section</option>

                        @foreach ($sections as $section)

                            <option
                                value="{{ $section }}"
                                @selected(old('stall_type', $form?->stall_type) === $section)
                            >
                                {{ $section }}
                            </option>

                        @endforeach
                    </select>

                    @error('stall_type')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                {{-- LOCATION DROPDOWN --}}
                <div class="field">
                    <label for="stall_location">
                        Location <span class="req">*</span>
                    </label>

                    <select id="stall_location" name="stall_location" required>
                        <option value="">Select a floor</option>

                        @foreach (['Ground Floor', 'Second Floor'] as $floor)
                            <option
                                value="{{ $floor }}"
                                @selected(old('stall_location', $form?->stall_location) === $floor)
                            >
                                {{ $floor }}
                            </option>
                        @endforeach
                    </select>

                    @error('stall_location')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                {{-- STALL STATUS --}}
                <div class="field">
                    <label for="stall_status">Status</label>

                    <input
                        type="text"
                        value="{{ old('stall_status', $form?->stall_status ?? 'Available') }}"
                        readonly
                    >

                    <input
                        type="hidden"
                        id="stall_status"
                        name="stall_status"
                        value="{{ old('stall_status', $form?->stall_status ?? 'Available') }}"
                    >

                    <p class="hint">
                        Stall status is updated automatically based on reservation status and rental dates.
                    </p>
                </div>

                {{-- DESCRIPTION --}}
                <div class="field">
                    <label for="description">Description</label>

                    <textarea id="description" name="description">{{ old('description', $form?->description) }}</textarea>
                </div>

                <div class="actions" style="display:flex;gap:8px">

                    <button class="btn btn-primary" type="submit">
                        Save changes
                    </button>

                    <a class="btn btn-outline" href="{{ route('admin.stalls.index') }}">
                        Cancel
                    </a>

                </div>

            </form>

        </section>
    @endif

</div>

{{-- STALL MAP INTERACTION --}}
<script>
document.addEventListener('DOMContentLoaded', function () {

    const map = document.getElementById('market-map-container');

    const infoPanel = document.getElementById('selected-stall-info');
    const noSelection = document.getElementById('no-stall-selected');
    const stallDetails = document.getElementById('stall-details');

    const selectedNumber = document.getElementById('selected-stall-number');
    const selectedId = document.getElementById('selected-stall-id');
    const selectedSection = document.getElementById('selected-stall-section');
    const selectedLocation = document.getElementById('selected-stall-location');
    const selectedStaff = document.getElementById('selected-stall-staff');
    const selectedStatus = document.getElementById('selected-stall-status');
    const message = document.getElementById('selected-stall-message');

    if (!map) return;

    let selectedStall = null;

    const detailsUrl = map.dataset.detailsUrl;

    const stalls = map.querySelectorAll(
        '[id^="GF-BLOCK-"][id*="-STALL-"]'
    );

    stalls.forEach(function (stall) {

        stall.style.cursor = 'pointer';

        stall.addEventListener('click', async function () {

            if (selectedStall) {
                selectedStall.style.removeProperty('stroke');
                selectedStall.style.removeProperty('stroke-width');
            }

            selectedStall = stall;

            selectedStall.style.setProperty('stroke', '#16a34a');
            selectedStall.style.setProperty('stroke-width', '3');

            const mapId = selectedStall.id;

            noSelection.style.display = 'none';
            stallDetails.style.display = 'block';
            infoPanel.style.display = 'block';

            selectedId.textContent = mapId;
            selectedNumber.textContent = 'Loading...';
            selectedSection.textContent = 'Loading...';
            selectedLocation.textContent = 'Loading...';
            selectedStaff.textContent = 'Loading...';
            selectedStatus.textContent = 'Loading...';
            selectedStatus.className = 'pill pill-gray';

            message.textContent = 'Retrieving stall information from the database...';

            try {

                const url = detailsUrl.replace(
                    '__MAP_ID__',
                    encodeURIComponent(mapId)
                );

                const response = await fetch(url, {
                    headers: {
                        'Accept': 'application/json'
                    }
                });

                const data = await response.json();

                if (!response.ok) {
                    throw new Error(data.message || 'Stall record not found.');
                }

                // Display actual database information
                selectedNumber.textContent = data.stall_number;
                selectedId.textContent = data.map_id;
                selectedSection.textContent = data.stall_type || 'Not specified';
                selectedLocation.textContent = data.stall_location || 'Not specified';
                selectedStaff.textContent = data.staff_name || 'Not assigned';

                selectedStatus.textContent = data.stall_status;

                // Apply status color
                selectedStatus.className = 'pill';

                if (data.is_archived) {
                    selectedStatus.classList.add('pill-gray');
                } else if (data.stall_status === 'Available') {
                    selectedStatus.classList.add('pill-green');
                } else if (data.stall_status === 'Reserved') {
                    selectedStatus.classList.add('pill-yellow');
                } else if (data.stall_status === 'Occupied') {
                    selectedStatus.classList.add('pill-gray');
                }

                message.textContent = data.message || 'Stall information loaded successfully.';

            } catch (error) {

                selectedNumber.textContent = 'Not registered';
                selectedSection.textContent = 'Not available';
                selectedLocation.textContent = 'Not available';
                selectedStaff.textContent = 'Not available';

                selectedStatus.textContent = 'Not registered';
                selectedStatus.className = 'pill pill-gray';

                message.textContent = error.message;

            }

        });

    });

    console.log('Identified map stalls:', stalls.length);

});
</script>

{{-- STALL BULK SELECTION --}}
<script>
document.addEventListener('DOMContentLoaded', function () {
    const stallCheckboxes = Array.from(document.querySelectorAll('.stall-checkbox'));
    const selectSameBlock = document.getElementById('selectSameBlock');

    if (selectSameBlock) {
        selectSameBlock.addEventListener('click', function () {
            const selected = stallCheckboxes.find(checkbox => checkbox.checked);

            if (!selected) {
                alert('Select one stall first so the system can identify its block.');
                return;
            }

            if (!selected.dataset.block) {
                alert('The selected stall does not have a valid block number.');
                return;
            }

            const block = selected.dataset.block;

            stallCheckboxes.forEach(function (checkbox) {
                checkbox.checked = checkbox.dataset.block === block;
            });
        });
    }
});
</script>

@endsection
