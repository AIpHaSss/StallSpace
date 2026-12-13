@extends('layouts.vendor')

@section('title', 'Request a Stall')
@section('heading', 'Request a Stall')

@section('content')
    @if ($errors->any())
        <div class="alert alert-error" role="alert">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($blockers !== [])
        <div class="alert alert-info" role="status">
            <strong>Reservation access is not available yet.</strong>
            <p>Admin must approve every required document before you can view available stalls or submit a reservation request.</p>
            <ul>
                @foreach ($blockers as $blocker)
                    <li>{{ $blocker }}</li>
                @endforeach
            </ul>
            <a class="btn btn-outline" href="{{ route('vendor.documents.index') }}">Review required documents</a>
        </div>
    @else
        <form method="POST" action="{{ route('vendor.reservations.store') }}" id="vendorReservationForm">
            @csrf

            <section class="panel">
                <h3>Rental dates</h3>
                <p class="hint">
                    All stall rentals require a minimum contract period of twelve (12) months.
                </p>
                <div class="vendor-date-grid field">
                    <div>
                        <label for="reservation_date">Reservation date <span class="req">*</span></label>
                        <input id="reservation_date" name="reservation_date" type="date" min="{{ $minimumDate }}" value="{{ old('reservation_date', $minimumDate) }}" required aria-describedby="reservation-date-feedback">
                        @error('reservation_date') <p class="field-error">{{ $message }}</p> @enderror
                        <p id="reservation-date-feedback" class="field-error" role="status" aria-live="polite" hidden></p>
                    </div>
                    <div>
                        <label for="start_date">Rental start date <span class="req">*</span></label>
                        <input id="start_date" name="start_date" type="date" min="{{ $minimumDate }}" value="{{ old('start_date', $minimumDate) }}" required aria-describedby="start-date-feedback">
                        @error('start_date') <p class="field-error">{{ $message }}</p> @enderror
                        <p id="start-date-feedback" class="field-error" role="status" aria-live="polite" hidden></p>
                    </div>
                    <div>
                        <label for="end_date">Rental end date <span class="req">*</span></label>
                        <input id="end_date" name="end_date" type="date" value="{{ old('end_date') }}" required aria-describedby="end-date-hint end-date-feedback">
                        <small id="end-date-hint" class="hint">Choose a fixed end date at least twelve (12) calendar months after the rental start date.</small>
                        @error('end_date') <p class="field-error">{{ $message }}</p> @enderror
                        <p id="end-date-feedback" class="field-error" role="status" aria-live="polite" hidden></p>
                    </div>
                </div>
            </section>

            <section class="panel">
                <h3>Choose available stalls</h3>
                <p class="hint">Select one or two distinct stalls available across the market. Availability is date-specific and will be checked again when you submit.</p>
                <div class="vendor-map-layout">
                    <figure class="vendor-map-figure">
                        <figcaption id="vendor-map-help">
                            Choose an available stall on the map to review its details before confirming.
                        </figcaption>
                        <ul class="vendor-map-legend" aria-label="Map availability legend">
                            <li><span class="vendor-map-key vendor-map-key--available"></span>Available</li>
                            <li><span class="vendor-map-key vendor-map-key--selected"></span>Selected</li>
                            <li><span class="vendor-map-key vendor-map-key--unavailable"></span>Unavailable</li>
                        </ul>
                        <div
                            id="vendor-reservation-map"
                            class="vendor-map-canvas"
                            role="group"
                            aria-label="Ground floor market stall map"
                            aria-describedby="vendor-map-help"
                        >
                            {!! file_get_contents(public_path('images/ground-floor-map.svg')) !!}
                        </div>
                    </figure>
                    <aside class="vendor-market-section-legend" aria-labelledby="vendor-market-section-legend-title">
                        <h4 id="vendor-market-section-legend-title">Market Section Legend</h4>
                        <img
                            src="{{ asset('images/market-section-legend.svg') }}"
                            alt="Grocery gray; Tailoring green; Footwear orange; Glassware light gray; Rice brown; Commercial cyan; RTW purple; Native blue; Novelty dark navy; School/Office Supplies pink."
                        >
                    </aside>
                </div>
                <p id="stall-availability-message" class="hint" role="status">Loading stalls available for these dates…</p>
                @error('stall_ids') <p class="field-error">{{ $message }}</p> @enderror
                @error('stall_ids.*') <p class="field-error">{{ $message }}</p> @enderror
                <p id="vendor-stall-selection-message" class="vendor-selection-message" role="status" aria-live="polite"></p>
            </section>

            <section id="vendor-selected-stalls-section" class="panel vendor-selected-stalls-section" tabindex="-1">
                <h3>Your Selected Stalls</h3>
                <p id="vendor-stall-selection-count" class="vendor-selection-count" aria-live="polite">0 of 2 selected</p>
                <p id="vendor-selected-stalls-empty" class="hint">No stalls selected yet. Choose up to two stalls and confirm them to add them here.</p>
                <div id="vendor-selected-stalls" class="vendor-selected-stalls" aria-live="polite"></div>

                <div class="vendor-estimate-summary">
                    <p class="hint">These amounts are estimates only, not confirmed payment obligations.</p>
                    <div class="account-details" aria-live="polite">
                        <div><small>Estimated rental duration</small><strong id="vendor-estimated-months">—</strong></div>
                        <div><small>Combined monthly rental estimate</small><strong id="vendor-estimated-monthly-total">₱0.00</strong></div>
                        <div><small>Estimated total rental amount</small><strong id="vendor-estimated-total">₱0.00</strong></div>
                    </div>
                </div>
            </section>

            <dialog id="vendor-stall-information-modal" class="vendor-stall-modal" aria-labelledby="vendor-stall-modal-title" aria-describedby="vendor-stall-modal-help">
                <div class="vendor-stall-modal__content">
                    <header class="vendor-stall-modal__header">
                        <div>
                            <h2 id="vendor-stall-modal-title">Stall information</h2>
                            <span id="vendor-stall-modal-availability" class="vendor-stall-status">Unavailable</span>
                        </div>
                        <button id="vendor-stall-modal-close" class="vendor-stall-modal__close" type="button" aria-label="Close stall information">×</button>
                    </header>
                    <p id="vendor-stall-modal-help" class="hint">Review the details, then confirm to add this stall to your request.</p>
                    <dl class="vendor-stall-modal__details">
                        <div><dt>Stall code</dt><dd id="vendor-stall-modal-code">—</dd></div>
                        <div><dt>Category</dt><dd id="vendor-stall-modal-category">—</dd></div>
                        <div><dt>Floor / location</dt><dd id="vendor-stall-modal-location">—</dd></div>
                        <div><dt>Monthly rental price</dt><dd id="vendor-stall-modal-price">—</dd></div>
                        <div><dt>Current stall status</dt><dd id="vendor-stall-modal-current-status">—</dd></div>
                    </dl>
                    <p id="vendor-stall-modal-message" class="vendor-stall-modal__message" role="status" aria-live="polite"></p>
                    <footer class="vendor-stall-modal__actions">
                        <button id="vendor-stall-modal-cancel" class="btn btn-outline" type="button" autofocus>Cancel</button>
                        <button id="vendor-stall-modal-confirm" class="btn btn-primary" type="button">Confirm Selection</button>
                    </footer>
                </div>
            </dialog>

            <section class="panel">
                <div class="field">
                    <label for="requested_remarks">Remarks</label>
                    <textarea id="requested_remarks" name="requested_remarks" maxlength="2000" rows="4">{{ old('requested_remarks') }}</textarea>
                    @error('requested_remarks') <p class="field-error">{{ $message }}</p> @enderror
                </div>
            </section>

            <section class="panel">
                <details>
                    <summary id="rental-terms-heading">StallSpace Vendor Rental Terms and Conditions</summary>
                    <div>
                        <p>Please read the following terms carefully before submitting your stall reservation request.</p>

                        <ol>
                            <li>
                                <strong>Minimum Rental Period</strong>
                                <ul>
                                    <li>All stall rental requests must have a minimum rental period of <strong>twelve (12) calendar months</strong>.</li>
                                    <li>Vendors must provide a definite rental start date and end date.</li>
                                    <li>Open-ended rental periods are not accepted.</li>
                                </ul>
                            </li>
                            <li>
                                <strong>Reservation and Approval</strong>
                                <ul>
                                    <li>Submitting a reservation request is for Administrator review and approval only.</li>
                                    <li>Submitting this form does not automatically create a Reservation or Payment.</li>
                                    <li>Submitting a reservation request does not automatically guarantee approval.</li>
                                    <li>All requests are subject to stall availability, document verification, and administrative review.</li>
                                    <li>Before approval, the Administrator will recheck stall availability and applicable current rental rates.</li>
                                    <li>The reservation becomes finalized only after the required approval and rental contract finalization process.</li>
                                </ul>
                            </li>
                            <li>
                                <strong>Rental Payments</strong>
                                <ul>
                                    <li>Any rental estimates displayed with the request are for reference only and are not final or guaranteed charges.</li>
                                    <li>Vendors are responsible for paying rental installments according to their approved payment schedule.</li>
                                    <li>Partial payments are accepted, but any unpaid balance remains outstanding until fully settled.</li>
                                    <li>Vendors may review their payment schedules, payment records, and remaining balances through their accounts.</li>
                                </ul>
                            </li>
                            <li>
                                <strong>Payment Reminders and Grace Period</strong>
                                <ul>
                                    <li>Payment reminders are scheduled to be sent seven (7) days before an installment's due date. Delivery may occur later if notification processing is delayed.</li>
                                    <li>A seven (7)-calendar-day grace period applies after the original due date.</li>
                                    <li>Outstanding balances may be monitored and reviewed by the Market Administration.</li>
                                </ul>
                            </li>
                            <li>
                                <strong>Late Payments</strong>
                                <ul>
                                    <li>Late payments may require administrative review and follow-up.</li>
                                    <li>No automatic late-payment penalty is imposed by the system.</li>
                                    <li>Vendors remain responsible for settling all outstanding rental balances.</li>
                                </ul>
                            </li>
                            <li>
                                <strong>Vendor Responsibilities</strong>
                                <ul>
                                    <li>Vendors must provide accurate information and submit the required documents.</li>
                                    <li>Vendors must review their rental details, payment schedules, and account notifications regularly.</li>
                                    <li>Vendors must comply with the applicable market rules and approved rental agreement.</li>
                                </ul>
                            </li>
                            <li>
                                <strong>Rental Agreement</strong>
                                <ul>
                                    <li>The finalized rental contract contains the official rental details and applicable agreement.</li>
                                    <li>Vendors are expected to review and sign the required rental contract as part of the finalization process.</li>
                                </ul>
                            </li>
                        </ol>
                    </div>
                </details>
                <div class="field">
                    <label for="terms_accepted">
                        <input
                            id="terms_accepted"
                            name="terms_accepted"
                            type="checkbox"
                            value="1"
                            @checked(old('terms_accepted') === '1')
                            aria-invalid="{{ $errors->has('terms_accepted') ? 'true' : 'false' }}"
                            @if ($errors->has('terms_accepted')) aria-describedby="terms-accepted-error" @endif
                            required
                        >
                        By checking the acceptance box, I confirm that I have read, understood, and agreed to these rental terms and conditions.
                    </label>
                    @error('terms_accepted') <p id="terms-accepted-error" class="field-error">{{ $message }}</p> @enderror
                </div>
            </section>

            <div class="actions">
                <a class="btn btn-outline" href="{{ route('vendor.reservations.index') }}">Cancel</a>
                <button class="btn btn-primary" type="submit">Submit for Administrator review</button>
            </div>
        </form>

        <script>
        document.addEventListener('DOMContentLoaded', () => {
            const form = document.getElementById('vendorReservationForm');
            const reservationInput = document.getElementById('reservation_date');
            const startInput = document.getElementById('start_date');
            const endInput = document.getElementById('end_date');
            const dateFeedback = {
                reservation: document.getElementById('reservation-date-feedback'),
                start: document.getElementById('start-date-feedback'),
                end: document.getElementById('end-date-feedback'),
            };
            const minimumDate = @json($minimumDate);
            const availabilityMessage = document.getElementById('stall-availability-message');
            const selectionMessage = document.getElementById('vendor-stall-selection-message');
            const monthsOutput = document.getElementById('vendor-estimated-months');
            const monthlyTotalOutput = document.getElementById('vendor-estimated-monthly-total');
            const totalOutput = document.getElementById('vendor-estimated-total');
            const map = document.getElementById('vendor-reservation-map');
            const mapElements = map
                ? [...map.querySelectorAll('[id^="GF-BLOCK-"][id*="-STALL-"]')]
                : [];
            const mapNumberLabels = new Map(
                mapElements.map((element) => {
                    const label = element.nextElementSibling;

                    if (label?.tagName.toLowerCase() !== 'path') {
                        return [element, null];
                    }

                    label.classList.add('vendor-stall-number');
                    return [element, label];
                })
            );
            const selectionCount = document.getElementById('vendor-stall-selection-count');
            const selectedStallsList = document.getElementById('vendor-selected-stalls');
            const selectedStallsEmpty = document.getElementById('vendor-selected-stalls-empty');
            const selectedStallsSection = document.getElementById('vendor-selected-stalls-section');
            const stallModal = document.getElementById('vendor-stall-information-modal');
            const modalTitle = document.getElementById('vendor-stall-modal-title');
            const modalAvailability = document.getElementById('vendor-stall-modal-availability');
            const modalCode = document.getElementById('vendor-stall-modal-code');
            const modalCategory = document.getElementById('vendor-stall-modal-category');
            const modalLocation = document.getElementById('vendor-stall-modal-location');
            const modalPrice = document.getElementById('vendor-stall-modal-price');
            const modalCurrentStatus = document.getElementById('vendor-stall-modal-current-status');
            const modalMessage = document.getElementById('vendor-stall-modal-message');
            const modalCancelButton = document.getElementById('vendor-stall-modal-cancel');
            const modalCloseButton = document.getElementById('vendor-stall-modal-close');
            const modalConfirmButton = document.getElementById('vendor-stall-modal-confirm');
            const currency = new Intl.NumberFormat('en-PH', {
                style: 'currency',
                currency: 'PHP',
            });
            const stallCatalog = @json($stallCatalog);
            const catalogById = new Map(
                stallCatalog.map((stall) => [String(stall.stall_id), stall])
            );
            const catalogByMapId = new Map(
                stallCatalog.filter((stall) => stall.map_id).map((stall) => [stall.map_id, stall])
            );
            const selector = new window.StallSpaceVendorStallSelector(
                @json($initialStalls),
                @json(array_map('strval', (array) old('stall_ids', [])))
            );
            let pendingStallId = null;
            let pendingStall = null;
            let modalOpener = null;
            let requestSequence = 0;

            const addCalendarMonths = (value, monthCount) => {
                const [year, month, day] = value.split('-').map(Number);
                const targetMonth = month - 1 + monthCount;
                const targetYear = year + Math.floor(targetMonth / 12);
                const normalizedMonth = targetMonth % 12;
                const lastDay = new Date(Date.UTC(targetYear, normalizedMonth + 1, 0)).getUTCDate();
                const targetDay = Math.min(day, lastDay);

                return `${targetYear}-${String(normalizedMonth + 1).padStart(2, '0')}-${String(targetDay).padStart(2, '0')}`;
            };

            const setDateFeedback = (input, feedback, message) => {
                input.setCustomValidity(message);
                feedback.textContent = message;
                feedback.hidden = !message;
            };

            const validateDates = () => {
                const startMinimum = reservationInput.value > minimumDate
                    ? reservationInput.value
                    : minimumDate;
                startInput.min = startMinimum;

                let reservationError = '';
                if (reservationInput.value && reservationInput.value < minimumDate) {
                    reservationError = 'The reservation date cannot be earlier than today.';
                }

                let startError = '';
                if (startInput.value && startInput.value < minimumDate) {
                    startError = 'The rental start date cannot be in the past.';
                } else if (reservationInput.value && startInput.value && startInput.value < reservationInput.value) {
                    startError = 'The rental start date cannot be earlier than the reservation date.';
                }

                const minimumEndDate = startInput.value
                    ? addCalendarMonths(startInput.value, 12)
                    : '';
                endInput.min = minimumEndDate;

                let endError = '';
                if (!endInput.value) {
                    endError = 'A fixed rental end date is required.';
                } else if (minimumEndDate && endInput.value < minimumEndDate) {
                    endError = 'All stall rentals require a minimum contract period of twelve (12) months. Please select a valid rental start and end date.';
                }

                setDateFeedback(reservationInput, dateFeedback.reservation, reservationError);
                setDateFeedback(startInput, dateFeedback.start, startError);
                setDateFeedback(endInput, dateFeedback.end, endError);

                return !reservationError && !startError && !endError;
            };

            const rentalMonths = () => {
                if (!startInput.value || !endInput.value) return null;

                const [startYear, startMonth, startDay] = startInput.value.split('-').map(Number);
                const [endYear, endMonth, endDay] = endInput.value.split('-').map(Number);
                const start = Date.UTC(startYear, startMonth - 1, startDay);
                const end = Date.UTC(endYear, endMonth - 1, endDay);

                if (end <= start) return null;

                let months = ((endYear - startYear) * 12) + (endMonth - startMonth);
                if (endDay > startDay) months++;
                return Math.max(1, months);
            };

            const showSelectionMessage = (message, success = false) => {
                selectionMessage.textContent = message;
                selectionMessage.classList.toggle('is-success', success);
            };

            const setModalMessage = (message, warning = false) => {
                modalMessage.textContent = message;
                modalMessage.classList.toggle('is-warning', warning);
                modalMessage.hidden = !message;
            };

            const getModalStall = () => {
                if (!pendingStallId) return pendingStall;

                return selector.getStall(pendingStallId)
                    || catalogById.get(pendingStallId)
                    || pendingStall;
            };

            const updateStallModal = () => {
                const stall = getModalStall();
                const isAvailable = Boolean(
                    pendingStallId && selector.isAvailable(pendingStallId)
                );
                const isSelected = Boolean(
                    pendingStallId && selector.isSelected(pendingStallId)
                );
                const isAtLimit = selector.getSelectedCount() >= 2;

                modalTitle.textContent = stall?.stall_number
                    ? `Stall ${stall.stall_number}`
                    : 'Stall information unavailable';
                modalCode.textContent = stall?.stall_number || 'Not listed';
                modalCategory.textContent = stall?.stall_type || 'Not specified';
                modalLocation.textContent = stall?.stall_location || 'Not specified';
                modalPrice.textContent = stall?.rental_price === null || stall?.rental_price === undefined
                    ? 'Not listed'
                    : `${currency.format(Number(stall.rental_price))} per month`;
                const currentStatus = catalogById.get(pendingStallId)?.stall_status
                    || stall?.stall_status;
                modalCurrentStatus.textContent = currentStatus || 'Not recorded';
                modalAvailability.textContent = isAvailable
                    ? 'Available for selected dates'
                    : 'Unavailable for selected dates';
                modalAvailability.classList.toggle('is-available', isAvailable);
                modalAvailability.classList.toggle('is-unavailable', !isAvailable);
                modalConfirmButton.disabled = !isAvailable || isSelected || isAtLimit;

                if (isSelected) {
                    setModalMessage('This stall is already in Your Selected Stalls.', true);
                } else if (!isAvailable) {
                    setModalMessage('This stall is not currently available for the selected dates.', true);
                } else if (isAtLimit) {
                    setModalMessage('You already selected two stalls. Remove one from Your Selected Stalls before adding another.', true);
                } else {
                    setModalMessage('');
                }
            };

            const openStallModal = (stall, opener) => {
                pendingStall = stall || null;
                pendingStallId = stall?.stall_id ? String(stall.stall_id) : null;
                modalOpener = opener;
                updateStallModal();

                if (!stallModal.open) {
                    stallModal.showModal();
                }
            };

            const closeStallModal = () => {
                if (stallModal.open) {
                    stallModal.close();
                }
            };

            const updateMap = () => {
                mapElements.forEach((element) => {
                    const stall = catalogByMapId.get(element.id);
                    const isAvailable = Boolean(stall && selector.isAvailable(stall.stall_id));
                    const isSelected = Boolean(stall && selector.isSelected(stall.stall_id));
                    const numberLabel = mapNumberLabels.get(element);

                    element.classList.toggle('is-available', isAvailable);
                    element.classList.toggle('is-unavailable', !isAvailable);
                    element.classList.toggle('is-selected', Boolean(isSelected));
                    numberLabel?.classList.toggle('is-unavailable', !isAvailable);
                    element.setAttribute('role', 'button');
                    element.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                    element.setAttribute('aria-disabled', isAvailable ? 'false' : 'true');
                    element.setAttribute('tabindex', stall ? '0' : '-1');
                    element.setAttribute(
                        'aria-label',
                        stall
                            ? `View stall ${stall.stall_number}, ${isAvailable ? 'available' : 'unavailable'} for selected dates`
                            : 'Stall information unavailable'
                    );
                });
            };

            const updateEstimate = () => {
                const months = rentalMonths();
                let monthlyTotal = 0;
                let total = 0;
                let selectedCount = 0;

                selector.stalls.forEach((stall) => {
                    if (!selector.isSelected(stall.stall_id)) return;
                    const monthlyRate = Number(stall.rental_price);
                    monthlyTotal += monthlyRate;
                    if (months === null) return;
                    total += Math.round((monthlyRate * months + Number.EPSILON) * 100) / 100;
                    selectedCount++;
                });

                monthsOutput.textContent = months === null
                    ? 'Select a valid rental period'
                    : `${months} month${months === 1 ? '' : 's'}`;
                monthlyTotalOutput.textContent = currency.format(
                    Math.round((monthlyTotal + Number.EPSILON) * 100) / 100
                );
                totalOutput.textContent = selectedCount && months !== null
                    ? currency.format(Math.round((total + Number.EPSILON) * 100) / 100)
                    : currency.format(0);
            };

            const renderSelectedStalls = () => {
                const selectedStalls = selector.getSelectedIds()
                    .map((stallId) => selector.getStall(stallId) || catalogById.get(stallId))
                    .filter(Boolean);

                selectedStallsList.replaceChildren();
                selectedStallsEmpty.hidden = selectedStalls.length > 0;
                selectionCount.textContent = `${selectedStalls.length} of 2 selected`;

                selectedStalls.forEach((stall) => {
                    const item = document.createElement('article');
                    item.className = 'vendor-selected-stall';

                    const details = document.createElement('div');
                    details.className = 'vendor-selected-stall__details';
                    const title = document.createElement('h4');
                    title.textContent = `Stall ${stall.stall_number}`;
                    const category = document.createElement('p');
                    category.textContent = stall.stall_type || 'Category not specified';
                    const location = document.createElement('p');
                    location.textContent = stall.stall_location || 'Location not specified';
                    const price = document.createElement('p');
                    price.textContent = stall.rental_price === null || stall.rental_price === undefined
                        ? 'Monthly rental price not listed'
                        : `${currency.format(Number(stall.rental_price))} per month`;
                    const status = document.createElement('span');
                    status.className = 'vendor-stall-status vendor-stall-status--confirmed';
                    status.textContent = 'Selection confirmed';
                    details.append(title, category, location, price, status);

                    const removeButton = document.createElement('button');
                    removeButton.className = 'btn btn-outline';
                    removeButton.type = 'button';
                    removeButton.textContent = 'Remove';
                    removeButton.setAttribute('aria-label', `Remove stall ${stall.stall_number}`);
                    removeButton.addEventListener('click', () => {
                        selector.remove(stall.stall_id);
                        showSelectionMessage(`Stall ${stall.stall_number} removed from your selection.`, true);
                        renderSelectionState();
                        selectedStallsSection.focus();
                    });

                    item.append(details, removeButton);
                    selectedStallsList.appendChild(item);
                });
            };

            const syncHiddenSelectionInputs = () => {
                form.querySelectorAll('[data-selection-order]').forEach((input) => input.remove());
                selector.getSelectedIds().forEach((stallId) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'stall_ids[]';
                    input.value = stallId;
                    input.dataset.selectionOrder = 'true';
                    form.appendChild(input);
                });
            };

            const renderSelectionState = () => {
                updateMap();
                updateEstimate();
                renderSelectedStalls();
                syncHiddenSelectionInputs();
                if (stallModal.open) {
                    updateStallModal();
                }
            };

            const fetchAvailableStalls = async () => {
                const params = new URLSearchParams({ start_date: startInput.value });
                if (endInput.value) params.set('end_date', endInput.value);

                const response = await fetch(
                    `{{ route('vendor.reservations.availability') }}?${params}`,
                    { headers: { Accept: 'application/json' } }
                );
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || 'Unable to load stall availability.');
                }

                return payload.stalls || [];
            };

            const refreshAvailability = async () => {
                const sequence = ++requestSequence;
                if (!validateDates() || !startInput.value) {
                    selector.setAvailableStalls([]);
                    availabilityMessage.textContent = 'Correct the rental dates before checking stall availability.';
                    renderSelectionState();
                    return;
                }

                availabilityMessage.textContent = 'Checking availability for the selected dates…';

                try {
                    const availableStalls = await fetchAvailableStalls();
                    if (sequence !== requestSequence) return;

                    selector.setAvailableStalls(availableStalls);
                    availabilityMessage.textContent = selector.stalls.length
                        ? 'Stall availability is a snapshot and will be checked again when submitted.'
                        : 'No eligible stalls are available for the selected dates.';
                    renderSelectionState();
                } catch (error) {
                    if (sequence !== requestSequence) return;
                    selector.setAvailableStalls([]);
                    availabilityMessage.textContent = error.message;
                    renderSelectionState();
                }
            };

            const confirmPendingStall = async () => {
                const stallId = pendingStallId;
                if (!validateDates()) {
                    setModalMessage('Correct the rental dates before confirming a stall.', true);
                    return;
                }
                if (!stallId) {
                    setModalMessage('Stall information is unavailable, so it cannot be selected.', true);
                    return;
                }
                if (selector.isSelected(stallId)) {
                    setModalMessage('This stall is already in Your Selected Stalls.', true);
                    return;
                }
                if (selector.getSelectedCount() >= 2) {
                    setModalMessage('You already selected two stalls. Remove one from Your Selected Stalls before adding another.', true);
                    return;
                }
                if (!selector.isAvailable(stallId)) {
                    setModalMessage('This stall is not currently available for the selected dates.', true);
                    return;
                }
                modalConfirmButton.disabled = true;
                modalConfirmButton.textContent = 'Checking availability…';
                requestSequence++;

                try {
                    const availableStalls = await fetchAvailableStalls();
                    selector.setAvailableStalls(availableStalls);
                    availabilityMessage.textContent = selector.stalls.length
                        ? 'Stall availability is a snapshot and will be checked again when submitted.'
                        : 'No eligible stalls are available for the selected dates.';
                    renderSelectionState();

                    if (!selector.isAvailable(stallId)) {
                        updateStallModal();
                        setModalMessage('This stall is no longer available for the selected dates. Choose another stall.', true);
                        return;
                    }

                    if (selector.isSelected(stallId)) {
                        updateStallModal();
                        setModalMessage('This stall is already in Your Selected Stalls.', true);
                        return;
                    }

                    if (selector.getSelectedCount() >= 2) {
                        updateStallModal();
                        setModalMessage('You already selected two stalls. Remove one from Your Selected Stalls before adding another.', true);
                        return;
                    }

                    const stall = selector.getStall(stallId);
                    if (!selector.add(stallId)) {
                        updateStallModal();
                        setModalMessage('This stall could not be added. Review its availability and your selection limit.', true);
                        return;
                    }

                    showSelectionMessage(`Stall ${stall.stall_number} added to Your Selected Stalls.`, true);
                    renderSelectionState();
                    closeStallModal();
                } catch (error) {
                    updateStallModal();
                    setModalMessage(error.message || 'Unable to verify stall availability. Please try again.', true);
                } finally {
                    modalConfirmButton.textContent = 'Confirm Selection';
                }
            };

            mapElements.forEach((element) => {
                const inspectStall = () => {
                    openStallModal(catalogByMapId.get(element.id) || null, element);
                };

                element.addEventListener('click', inspectStall);
                element.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        inspectStall();
                    }
                });
            });

            modalCancelButton.addEventListener('click', closeStallModal);
            modalCloseButton.addEventListener('click', closeStallModal);
            modalConfirmButton.addEventListener('click', confirmPendingStall);
            stallModal.addEventListener('click', (event) => {
                if (event.target === stallModal) closeStallModal();
            });
            stallModal.addEventListener('close', () => {
                pendingStallId = null;
                pendingStall = null;
                if (modalOpener?.isConnected) {
                    modalOpener.focus();
                } else {
                    selectedStallsSection.focus();
                }
                modalOpener = null;
            });

            [reservationInput, startInput, endInput].forEach((input) => {
                input.addEventListener('input', () => {
                    validateDates();
                    renderSelectionState();
                });
                input.addEventListener('change', refreshAvailability);
            });
            form.addEventListener('submit', (event) => {
                if (!validateDates()) {
                    event.preventDefault();
                    form.querySelector(':invalid')?.focus();
                    return;
                }

                const selectedIds = selector.getSelectedIds();
                if (selectedIds.length < 1 || selectedIds.length > 2) {
                    event.preventDefault();
                    selectionMessage.textContent = 'Select one or two available stalls.';
                    return;
                }

                form.querySelectorAll('[data-selection-order]').forEach((input) => input.remove());
                form.querySelectorAll('input[name="stall_ids[]"]').forEach((input) => {
                    input.disabled = true;
                });
                selectedIds.forEach((stallId) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'stall_ids[]';
                    input.value = stallId;
                    input.dataset.selectionOrder = 'true';
                    form.appendChild(input);
                });
            });

            renderSelectionState();
            refreshAvailability();
        });
        </script>
    @endif

@endsection
