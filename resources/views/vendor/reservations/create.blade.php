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

    <div class="alert alert-info vendor-stall-commitment" role="status">
        <strong>Your current stall commitments: {{ count($committedStallIds) }} of 2 distinct stalls.</strong>
        @if (count($committedStallIds) >= 2)
            <p>You have reached the two-stall limit and cannot add another distinct stall. A stall already in your commitments may be selected again if available for the requested dates.</p>
        @else
            <p>You may request up to {{ 2 - count($committedStallIds) }} additional distinct stall{{ 2 - count($committedStallIds) === 1 ? '' : 's' }}.</p>
        @endif
    </div>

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

            <section
                class="panel"
                data-current-commitments="{{ count($committedStallIds) }}"
                data-commitment-limit="2"
            >
                <h3>Choose available stalls</h3>
                <p class="hint">Select stalls that are available across the market. Availability and your vendor-wide two-stall limit will be checked again when you submit.</p>
                <div class="vendor-map-layout">
                    <figure class="vendor-map-figure">
                        <figcaption id="vendor-map-help">
                            Click an available stall to select it. Click a selected stall again, or use Remove below, to deselect it.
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
                <p id="vendor-stall-selection-count" class="vendor-selection-count" aria-live="polite">0 additional stalls selected; 0 of 2 distinct stalls after selection</p>
                <p id="vendor-selected-stalls-empty" class="hint">No stalls selected yet. Click available stalls on the map to add them here.</p>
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
                    <p id="vendor-stall-modal-help" class="hint">This stall cannot be selected. Review its status and the explanation below.</p>
                    <dl class="vendor-stall-modal__details">
                        <div><dt>Stall code</dt><dd id="vendor-stall-modal-code">—</dd></div>
                        <div><dt>Category</dt><dd id="vendor-stall-modal-category">—</dd></div>
                        <div><dt>Floor / location</dt><dd id="vendor-stall-modal-location">—</dd></div>
                        <div><dt>Monthly rental price</dt><dd id="vendor-stall-modal-price">—</dd></div>
                        <div><dt>Current stall status</dt><dd id="vendor-stall-modal-current-status">—</dd></div>
                    </dl>
                    <p id="vendor-stall-modal-message" class="vendor-stall-modal__message" role="status" aria-live="polite"></p>
                    <footer class="vendor-stall-modal__actions">
                        <button id="vendor-stall-modal-cancel" class="btn btn-outline" type="button" autofocus>Close</button>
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
            const mapStallSelector = '[id^="GF-BLOCK-"][id*="-STALL-"]';
            const mapElements = () => map
                ? [...map.querySelectorAll(mapStallSelector)]
                : [];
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
            const currency = new Intl.NumberFormat('en-PH', {
                style: 'currency',
                currency: 'PHP',
            });
            const stallCatalog = @json($stallCatalog);
            const mapIdPattern = /^GF-BLOCK-\d+-STALL-\d+$/;
            const isValidStallId = (stall) => Number.isSafeInteger(Number(stall?.stall_id))
                && Number(stall.stall_id) > 0;
            const mapIdCounts = new Map();

            stallCatalog.forEach((stall) => {
                const mapId = String(stall.map_id || '');

                if (!isValidStallId(stall) || !mapIdPattern.test(mapId)) {
                    return;
                }

                mapIdCounts.set(mapId, (mapIdCounts.get(mapId) || 0) + 1);
            });

            const catalogById = new Map(
                stallCatalog
                    .filter(isValidStallId)
                    .map((stall) => [String(stall.stall_id), stall])
            );
            const catalogByMapId = new Map(
                stallCatalog
                    .filter((stall) => {
                        const mapId = String(stall.map_id || '');

                        return isValidStallId(stall)
                            && mapIdPattern.test(mapId)
                            && mapIdCounts.get(mapId) === 1;
                    })
                    .map((stall) => [String(stall.map_id), stall])
            );
            const isMappableStall = (stall) => {
                if (!isValidStallId(stall)) {
                    return false;
                }

                const mapId = String(stall.map_id || '');
                const catalogStall = catalogByMapId.get(mapId);

                return Boolean(
                    mapIdPattern.test(mapId)
                    && catalogStall
                    && String(catalogStall.stall_id) === String(stall.stall_id)
                );
            };
            const mappedStalls = (stalls) => Array.isArray(stalls)
                ? stalls.filter(isMappableStall)
                : [];
            const selector = new window.StallSpaceVendorStallSelector(
                mappedStalls(@json($initialStalls)),
                @json(array_map('strval', (array) old('stall_ids', []))),
                @json(array_map('strval', $committedStallIds))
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
                const hasDatabaseMapping = Boolean(stall && pendingStallId);
                const isAvailable = Boolean(
                    hasDatabaseMapping && selector.isAvailable(pendingStallId)
                );
                const isSelected = Boolean(
                    hasDatabaseMapping && selector.isSelected(pendingStallId)
                );
                const canAdd = hasDatabaseMapping && selector.canAdd(pendingStallId);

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
                modalCurrentStatus.textContent = currentStatus
                    || (hasDatabaseMapping ? 'Not recorded' : 'No valid database mapping');
                modalAvailability.textContent = !hasDatabaseMapping
                    ? 'No database mapping'
                    : isAvailable
                        ? 'Available for selected dates'
                        : 'Unavailable for selected dates';
                modalAvailability.classList.toggle('is-available', isAvailable);
                modalAvailability.classList.toggle('is-unavailable', !isAvailable);

                if (!hasDatabaseMapping) {
                    setModalMessage('This map stall is not linked to exactly one valid StallSpace database record and cannot be selected.', true);
                } else if (stall.is_archived || stall.stall_status === 'Archived') {
                    setModalMessage('Archived stalls cannot be requested.', true);
                } else if (stall.stall_status === 'Under Maintenance') {
                    setModalMessage('Stalls under maintenance cannot be requested.', true);
                } else if (!validateDates()) {
                    setModalMessage('Choose valid rental dates before selecting a stall.', true);
                } else if (isSelected) {
                    setModalMessage('This stall is already selected. Click it again or use Remove to deselect it.', true);
                } else if (!isAvailable) {
                    setModalMessage('This stall is unavailable for the selected dates or does not meet current availability requirements.', true);
                } else if (!canAdd) {
                    setModalMessage('You have reached the two-stall limit. Deselect a stall before choosing another. A previously committed stall may be selected again if available.', true);
                } else {
                    setModalMessage('Click this stall on the map to add it to your request.');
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
                mapElements().forEach((element) => {
                    const stall = catalogByMapId.get(element.id);
                    const isAvailable = Boolean(stall && selector.isAvailable(stall.stall_id));
                    const isSelected = Boolean(stall && selector.isSelected(stall.stall_id));
                    const isSelectionLocked = Boolean(
                        stall && !isSelected && !selector.canAdd(stall.stall_id)
                    );
                    const numberLabel = element.nextElementSibling;

                    if (numberLabel?.tagName.toLowerCase() === 'path') {
                        numberLabel.classList.add('vendor-stall-number');
                        numberLabel.classList.toggle('is-unavailable', !isAvailable);
                    }

                    element.classList.toggle('is-available', isAvailable);
                    element.classList.toggle('is-unavailable', !isAvailable);
                    element.classList.toggle('is-selected', Boolean(isSelected));
                    element.classList.toggle('is-selection-locked', isSelectionLocked);
                    element.setAttribute('role', 'button');
                    element.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                    element.setAttribute(
                        'aria-disabled',
                        isSelected || (isAvailable && !isSelectionLocked) ? 'false' : 'true'
                    );
                    element.setAttribute('tabindex', '0');
                    element.setAttribute(
                        'aria-label',
                        !stall
                            ? 'This map stall is not linked to a valid database record'
                            : isSelected
                                ? `Stall ${stall.stall_number} is selected; activate to deselect`
                                : isAvailable && !isSelectionLocked
                                    ? `Select stall ${stall.stall_number}, available for selected dates`
                                    : `Stall ${stall.stall_number} is unavailable${isSelectionLocked ? '; the two-stall limit has been reached' : ''}; activate for details`
                    );
                });
            };

            if (map && window.MutationObserver) {
                new window.MutationObserver(updateMap).observe(map, {
                    childList: true,
                    subtree: true,
                });
            }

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
                selectionCount.textContent = `${selector.getAdditionalSelectedCount()} additional stall${selector.getAdditionalSelectedCount() === 1 ? '' : 's'} selected; ${selector.getCommitmentCount()} of 2 distinct stalls after selection`;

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
                    status.textContent = 'Selected for this request';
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

                return mappedStalls(payload.stalls || []);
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

            const selectStallFromMap = async (stall, element) => {
                const stallId = String(stall.stall_id);
                if (!validateDates()) {
                    openStallModal(stall, element);
                    setModalMessage('Choose valid rental dates before selecting a stall.', true);
                    return;
                }
                if (!selector.isAvailable(stallId)) {
                    openStallModal(stall, element);
                    return;
                }
                if (!selector.canAdd(stallId)) {
                    openStallModal(stall, element);
                    return;
                }

                const sequence = ++requestSequence;
                availabilityMessage.textContent = 'Rechecking stall availability…';
                try {
                    const availableStalls = await fetchAvailableStalls();
                    if (sequence !== requestSequence) return;

                    selector.setAvailableStalls(availableStalls);
                    availabilityMessage.textContent = selector.stalls.length
                        ? 'Stall availability is a snapshot and will be checked again when submitted.'
                        : 'No eligible stalls are available for the selected dates.';
                    renderSelectionState();

                    if (!selector.isAvailable(stallId)) {
                        openStallModal(stall, element);
                        return;
                    }

                    if (!selector.canAdd(stallId)) {
                        openStallModal(stall, element);
                        return;
                    }

                    const availableStall = selector.getStall(stallId);
                    if (!selector.toggle(stallId)) {
                        openStallModal(stall, element);
                        setModalMessage('This stall could not be added. Review its availability and your selection limit.', true);
                        return;
                    }

                    showSelectionMessage(`Stall ${availableStall.stall_number} added to Your Selected Stalls.`, true);
                    renderSelectionState();
                } catch (error) {
                    if (sequence !== requestSequence) return;

                    selector.setAvailableStalls([]);
                    availabilityMessage.textContent = error.message || 'Unable to verify stall availability.';
                    renderSelectionState();
                    openStallModal(stall, element);
                    setModalMessage(error.message || 'Unable to verify stall availability. Please try again.', true);
                }
            };

            const activateMapStall = async (element) => {
                const stall = catalogByMapId.get(element.id) || null;

                if (!stall) {
                    openStallModal(null, element);
                    return;
                }

                const stallId = String(stall.stall_id);

                if (selector.isSelected(stallId)) {
                    selector.toggle(stallId);
                    showSelectionMessage(`Stall ${stall.stall_number} removed from your selection.`, true);
                    renderSelectionState();
                    return;
                }

                if (!validateDates() || !selector.isAvailable(stallId)) {
                    openStallModal(stall, element);
                    return;
                }

                if (!selector.canAdd(stallId)) {
                    openStallModal(stall, element);
                    return;
                }

                await selectStallFromMap(stall, element);
            };

            window.StallSpaceBindVendorStallMap(map, activateMapStall);

            modalCancelButton.addEventListener('click', closeStallModal);
            modalCloseButton.addEventListener('click', closeStallModal);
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
                    requestSequence++;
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
