@extends('layouts.admin')

@section('title', 'Market Staff Details')
@section('section', 'Market Staff Management')
@section('heading', $staffMember->full_name)
@section('subheading', 'View staff information and manage assigned responsibilities.')

@section('back')
<a class="back-link" href="{{ route('admin.market-staff.index') }}">
    ← Market Staff &nbsp;›&nbsp; Staff details
</a>
@endsection

@section('actions')
<a class="btn btn-outline"
   href="{{ route('admin.market-staff.edit', $staffMember) }}">
    @include('partials.icon', ['name' => 'edit'])
    Edit staff
</a>
@endsection

@section('content')

@php
    $activationToken = $staffMember->activation_required
        ? $staffMember->activationToken
        : null;
    $activationLeaseActive = in_array($activationToken?->delivery_status, ['processing', 'sending'], true)
        && filled($activationToken?->delivery_lease_owner)
        && $activationToken?->token_hash === $activationToken?->delivery_lease_token_hash
        && $activationToken?->delivery_lease_recipient === $staffMember->email
        && $activationToken?->delivery_lease_expires_at?->isFuture();
    $activationQueueFresh = $activationToken?->delivery_status === 'queued'
        && $activationToken?->last_attempted_at?->greaterThan(now()->subMinutes(5));
    $activationStatus = $activationToken?->delivery_status;
    if (
        $activationToken
        && ! $activationToken->consumed_at
        && $activationToken->expires_at?->isPast()
        && in_array($activationStatus, ['queued', 'processing', 'sending', 'sent', 'failed'], true)
    ) {
        $activationStatus = 'expired';
    } elseif ($activationStatus === 'sending' && ! $activationLeaseActive) {
        $activationStatus = 'delivery_unconfirmed';
    } elseif ($activationStatus === 'processing' && ! $activationLeaseActive) {
        $activationStatus = 'queue_unconfirmed';
    } elseif ($activationStatus === 'queued' && ! $activationQueueFresh) {
        $activationStatus = 'queue_unconfirmed';
    }
    $activationQueued = $activationStatus === 'queued' && $activationQueueFresh;
    $activationProcessing = in_array($activationStatus, ['processing', 'sending'], true)
        && $activationLeaseActive;
    $activationStatusLabel = [
        'queued' => 'Queued',
        'processing' => 'Processing',
        'sending' => 'Sending',
        'sent' => 'Sent',
        'failed' => 'Failed',
        'expired' => 'Expired',
        'invalidated' => 'Invalidated',
        'consumed' => 'Consumed',
        'unconfirmed' => 'Delivery unconfirmed',
        'delivery_unconfirmed' => 'Delivery status unconfirmed',
        'queue_unconfirmed' => 'Queue status stale — delivery unconfirmed',
    ][$activationStatus] ?? 'Not sent — awaiting approval';

    $pillFor = [
        'Active' => 'pill-green',
        'Inactive' => 'pill-gray',
    ];

    $vendorPill = [
        'Active' => 'pill-green',
        'Pending' => 'pill-yellow',
        'Inactive' => 'pill-gray',
    ];

    $canTransferResponsibilities = $staffMember->status === 'Active'
        && $activeStaff->isNotEmpty();
    $canTransferSelectedBlocks = $canTransferResponsibilities
        && $assignedBlocks->isNotEmpty();
    $transferScope = old('transfer_scope', 'full');
    if (
        ! in_array($transferScope, ['full', 'selected'], true)
        || ($transferScope === 'selected' && ! $canTransferSelectedBlocks)
    ) {
        $transferScope = 'full';
    }
    $oldSelectedBlocks = old('selected_blocks', []);
    $oldSelectedBlocks = is_array($oldSelectedBlocks)
        ? array_map('strval', $oldSelectedBlocks)
        : [];
@endphp

{{-- STAFF OVERVIEW --}}
<div class="stat-grid">

    <div class="stat">
        <div class="stat-top">
            <span>Assigned vendors</span>
            @include('partials.icon', ['name' => 'users'])
        </div>
        <strong>{{ $staffMember->vendors->count() }}</strong>
        <small>Currently assigned</small>
    </div>

    <div class="stat">
        <div class="stat-top">
            <span>Assigned stalls</span>
            @include('partials.icon', ['name' => 'store'])
        </div>
        <strong>{{ $staffMember->stalls->count() }}</strong>
        <small>Currently assigned</small>
    </div>

    <div class="stat">
        <div class="stat-top">
            <span>Reservations</span>
            @include('partials.icon', ['name' => 'calendar'])
        </div>
        <strong>{{ $staffMember->reservations->count() }}</strong>
        <small>Associated reservation records</small>
    </div>

    <div class="stat">
        <div class="stat-top">
            <span>Payments</span>
            @include('partials.icon', ['name' => 'credit-card'])
        </div>
        <strong>{{ $staffMember->payments->count() }}</strong>
        <small>Associated payment records</small>
    </div>

</div>

{{-- RESPONSIBILITY PREVIEW --}}
<section class="panel" style="margin-top:22px;">
    <div class="panel-head">
        <div>
            <h3>Responsibility preview</h3>
            <p class="muted tiny">
                Current operational work, historical attribution, and items that need attention before deactivation.
            </p>
        </div>
    </div>

    @php
        $previewCounts = $responsibilityPreview['counts'];
    @endphp

    <div class="hint">
        {{ $previewCounts['vendors'] }} vendor(s),
        {{ $previewCounts['stalls'] }} registered stall(s),
        {{ $previewCounts['blocks'] }} block(s),
        {{ $previewCounts['pending_request_responsibilities'] }} pending reservation-request stall responsibility(ies),
        {{ $previewCounts['unfinalized_reservation_responsibilities'] }} unfinalized reservation-stall responsibility(ies),
        {{ $previewCounts['pending_vendor_approval_requests'] }} pending vendor approval request(s),
        {{ $previewCounts['rental_summary_reviews'] }} open rental-summary review(s),
        {{ $previewCounts['unresolved_delinquency_cases'] }} unresolved delinquency case(s).
    </div>

    @if ($responsibilityPreview['direct_deactivation_blockers'] !== [])
        <div class="field-error" style="margin-top:14px;">
            <strong>Direct deactivation is blocked.</strong>
            <ul style="margin:8px 0 0 20px;">
                @foreach ($responsibilityPreview['direct_deactivation_blockers'] as $blocker)
                    <li>{{ $blocker['count'] }} {{ $blocker['label'] }}</li>
                @endforeach
            </ul>
        </div>
    @else
        <p class="hint" style="margin-top:14px;">No unresolved operational responsibilities block direct deactivation.</p>
    @endif

    @if ($responsibilityPreview['pending_vendor_approval_requests']->isNotEmpty())
        <details style="margin-top:14px;">
            <summary><strong>Pending vendor approval requests (must be resolved first)</strong></summary>
            <ul style="margin:8px 0 0 20px;">
                @foreach ($responsibilityPreview['pending_vendor_approval_requests'] as $vendorRequest)
                    <li>
                        <a href="{{ route('admin.vendor-requests.show', $vendorRequest->request_id) }}">
                            Request #{{ $vendorRequest->request_id }}
                        </a>
                        — {{ ucfirst($vendorRequest->request_type) }}
                        @if ($vendorRequest->vendor)
                            for {{ $vendorRequest->vendor->business_name }}
                        @endif
                        — still attributed to the original submitter.
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($responsibilityPreview['pending_request_responsibilities']->isNotEmpty())
        <details style="margin-top:12px;">
            <summary><strong>Pending reservation-request responsibilities</strong></summary>
            <ul style="margin:8px 0 0 20px;">
                @foreach ($responsibilityPreview['pending_request_responsibilities'] as $row)
                    <li>
                        Request #{{ $row->request_id }}, stall #{{ $row->stall_id }}
                        @if ($row->responsible_staff_id === null || ! $row->stall || (int) $row->stall->staff_id !== (int) $staffMember->staff_id)
                            — {{ $responsibilityPreview['conflicts']->firstWhere('record_id', (int) $row->request_id)['reason'] ?? 'assignment requires review' }}
                        @else
                            — transferable with its stall allocation.
                        @endif
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($responsibilityPreview['unfinalized_reservation_responsibilities']->isNotEmpty())
        <details style="margin-top:12px;">
            <summary><strong>Unfinalized reservation responsibilities</strong></summary>
            <ul style="margin:8px 0 0 20px;">
                @foreach ($responsibilityPreview['unfinalized_reservation_responsibilities'] as $row)
                    <li>
                        Reservation #{{ $row->reservation_id }}, stall #{{ $row->stall_id }}
                        — verification {{ $row->staff_verification_status ?? 'Pending' }};
                        replacement verification is required after transfer.
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($responsibilityPreview['rental_summary_reviews']->isNotEmpty())
        <details style="margin-top:12px;">
            <summary><strong>Rental-summary review requirements</strong></summary>
            <ul style="margin:8px 0 0 20px;">
                @foreach ($responsibilityPreview['rental_summary_reviews'] as $review)
                    <li>
                        Reservation #{{ $review['reservation_id'] }},
                        cycle {{ $review['cycle_number'] ?? '—' }}:
                        {{ $review['status'] ?? 'Review state unavailable' }}.
                        Existing endorsements remain attributed to their original staff;
                        replacement endorsements are required for the replacement's current stall scope.
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($responsibilityPreview['unresolved_delinquency_cases']->isNotEmpty())
        <details style="margin-top:12px;">
            <summary><strong>Unresolved delinquency cases</strong></summary>
            <ul style="margin:8px 0 0 20px;">
                @foreach ($responsibilityPreview['unresolved_delinquency_cases'] as $case)
                    <li>
                        {{ $case->code }} — {{ $case->case_status }},
                        {{ $case->vendor?->full_name ?? 'vendor unavailable' }}.
                        The operational assignee will be set separately; finalized reservation responsibility and Market Admin assignment remain unchanged.
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($responsibilityPreview['conflicts']->isNotEmpty())
        <details open style="margin-top:12px;">
            <summary><strong>Conflicting or unassigned records</strong></summary>
            <ul style="margin:8px 0 0 20px;">
                @foreach ($responsibilityPreview['conflicts'] as $conflict)
                    <li>{{ $conflict['reason'] }} Record #{{ $conflict['record_id'] }}, stall #{{ $conflict['stall_id'] }}.</li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($responsibilityPreview['historical_reservation_responsibilities']->isNotEmpty())
        <p class="muted tiny" style="margin-top:14px;">
            {{ $responsibilityPreview['counts']['historical_reservation_responsibilities'] }}
            finalized reservation-stall record(s) remain attributed to this staff member. Historical verification and payment attribution are not transferred.
        </p>
    @endif
</section>

{{-- STAFF INFORMATION AND RESPONSIBILITY TRANSFER --}}
<div class="two-col" style="margin-top:22px;">

    {{-- STAFF INFORMATION --}}
    <section class="panel">

        <h3>Staff information</h3>

        <div class="kv">
            <span>Staff ID</span>
            <b>STAFF-{{ str_pad($staffMember->staff_id, 4, '0', STR_PAD_LEFT) }}</b>
        </div>

        <div class="kv">
            <span>Full name</span>
            <b>{{ $staffMember->full_name }}</b>
        </div>

        <div class="kv">
            <span>Email address</span>
            <b>{{ $staffMember->email ?: 'Not provided' }}</b>
        </div>

        <div class="kv">
            <span>Contact number</span>
            <b>{{ $staffMember->contact_number ?: 'Not provided' }}</b>
        </div>

        <div class="kv">
            <span>Employment status</span>
            <b>
                <span class="pill {{ $pillFor[$staffMember->status] ?? 'pill-gray' }}">
                    {{ $staffMember->status }}
                </span>
            </b>
        </div>

        <div class="kv">
            <span>Login credentials</span>
            <b>
                @if ($staffMember->activation_required)
                    Activation pending
                @else
                    {{ $staffMember->hasLoginCredentials() ? 'Configured' : 'Not configured' }}
                @endif
            </b>
        </div>

        @if ($staffMember->hasLoginCredentials() && ! $staffMember->activation_required)
            <div class="kv">
                <span>Login username</span>
                <b>{{ $staffMember->username }}</b>
            </div>
        @endif

        @if ($staffMember->activation_required)
            @error('activation')
                <p class="field-error">{{ $message }}</p>
            @enderror

            <div class="kv">
                <span>Generated login username</span>
                <b>{{ $staffMember->username }}</b>
            </div>

            <div class="kv">
                <span>Activation email</span>
                <b>{{ $activationStatusLabel }}</b>
            </div>

            @if ($activationStatus === 'sent')
                <p class="hint">
                    Sent means the configured mail transport accepted the message; it does not confirm delivery to the recipient's inbox.
                </p>
            @endif

            @if ($activationToken?->last_delivery_error)
                <p class="field-error">{{ $activationToken->last_delivery_error }}</p>
            @endif

            @if ($activationQueued)
                <p class="hint" style="margin-top:12px">
                    The activation email is queued and awaiting processing.
                </p>
            @elseif ($activationProcessing)
                <p class="hint" style="margin-top:12px">
                    The activation email is being processed. Delivery failures will be available for retry here.
                </p>
            @elseif (in_array($activationStatus, ['delivery_unconfirmed', 'unconfirmed'], true))
                <p class="hint" style="margin-top:12px">
                    The mail outcome could not be confirmed. Resending creates a fresh link; an earlier message may still arrive.
                </p>
            @elseif ($activationStatus === 'queue_unconfirmed')
                <p class="hint" style="margin-top:12px">
                    The queued job has not updated its status. Delivery is unconfirmed; retrying may replace the old link.
                </p>
            @endif

            @if (! $activationQueued && ! $activationProcessing && $staffMember->status === 'Active')
                <form method="POST"
                      action="{{ route('admin.market-staff.activation.resend', $staffMember) }}"
                      style="margin-top:16px">
                    @csrf
                    <button type="submit" class="btn btn-outline">
                        {{ $activationStatus === 'sent'
                            ? 'Resend activation email'
                            : 'Retry activation email' }}
                    </button>
                </form>
            @elseif (! $activationQueued && ! $activationProcessing)
                <p class="hint" style="margin-top:12px">
                    The activation email will be sent when this staff account is approved and marked Active.
                </p>
            @endif
        @elseif ($staffMember->hasLoginCredentials())
            <div class="kv">
                <span>First-login password change</span>
                <b>{{ $staffMember->must_change_password ? 'Required' : 'Not required' }}</b>
            </div>
        @endif

        <div class="kv">
            <span>Date registered</span>
            <b>{{ $staffMember->created_at?->format('d M Y') ?? '—' }}</b>
        </div>

    </section>

    {{-- RESPONSIBILITY TRANSFER --}}
    <section class="panel" data-responsibility-transfer>
        <h3>Transfer Responsibilities</h3>

        @if ($staffMember->status !== 'Active')
            <div style="margin:16px 0;">
                <span class="pill pill-gray">Inactive</span>
            </div>
            <p class="muted tiny">
                This staff member is inactive and cannot transfer or receive responsibilities.
                Previous assignment history is retained.
            </p>
        @elseif (! $activeStaff->isNotEmpty())
            <p class="hint" style="margin-top:16px;">
                No other active Market Staff members are available to receive responsibilities.
            </p>
        @else
            <div class="field" style="margin-top:18px;">
                <label for="transfer_scope">Transfer scope</label>
                <select id="transfer_scope"
                        data-transfer-scope
                        disabled>
                    <option value="full" @selected($transferScope === 'full')>
                        Option A: Transfer All Responsibilities and Deactivate
                    </option>
                    <option value="selected"
                            @selected($transferScope === 'selected')
                            @disabled(! $canTransferSelectedBlocks)>
                        Option B: Transfer Selected Blocks
                    </option>
                </select>
                @if (! $canTransferSelectedBlocks)
                    <p class="muted tiny">
                        Selected-block transfer is unavailable because this staff member has no assigned blocks.
                    </p>
                @endif
            </div>

            <div data-transfer-mode-panel="full" @if ($transferScope !== 'full') hidden @endif>
                <div class="hint" style="margin-bottom:16px;">
                    All eligible responsibilities will be transferred. The outgoing Market Staff account
                    will be deactivated only after the transfer succeeds. Pending vendor approval requests
                    must be resolved first. Finalized reservation history and payment attribution remain unchanged.
                </div>

                <form method="POST"
                      action="{{ route('admin.market-staff.transfer-responsibilities', $staffMember) }}"
                      data-transfer-form="full"
                      data-confirm-message="Transfer all responsibilities from {{ $staffMember->full_name }} and deactivate that account only after the transfer succeeds?">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="transfer_scope" value="full">

                    <div class="field">
                        <label for="full_replacement_staff_id">
                            Default replacement Market Staff <span class="req">*</span>
                        </label>
                        <select id="full_replacement_staff_id"
                                name="replacement_staff_id"
                                required>
                            <option value="">Select replacement staff</option>
                            @foreach ($activeStaff as $member)
                                <option value="{{ $member->staff_id }}"
                                    @selected($transferScope === 'full' && old('replacement_staff_id') == $member->staff_id)>
                                    {{ $member->full_name }}
                                </option>
                            @endforeach
                        </select>
                        @error('replacement_staff_id')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                        <p class="muted tiny">
                            This replacement receives stalls without a recognized block assignment and any block left on “Use default”.
                        </p>
                    </div>

                    @if ($assignedBlocks->isNotEmpty())
                        <details style="margin:14px 0;">
                            <summary><strong>Distribute blocks among replacements</strong></summary>
                            <div style="display:grid;gap:12px;margin-top:12px;">
                                @foreach ($assignedBlocks as $block)
                                    <div class="field">
                                        <label for="full_transfer_block_{{ $block }}">Block {{ $block }}</label>
                                        <select id="full_transfer_block_{{ $block }}"
                                                name="block_replacements[{{ $block }}]">
                                            <option value="">Use default replacement</option>
                                            @foreach ($activeStaff as $member)
                                                <option value="{{ $member->staff_id }}"
                                                    @selected(old('block_replacements.'.$block) == $member->staff_id)>
                                                    {{ $member->full_name }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif

                    @if ($responsibilityPreview['unresolved_delinquency_cases']->isNotEmpty())
                        <details style="margin:14px 0;">
                            <summary><strong>Assign unresolved delinquency cases</strong></summary>
                            <p class="muted tiny">
                                Each case has one operational staff assignee. If its related stalls map to different replacements, select one here.
                            </p>
                            <div style="display:grid;gap:12px;margin-top:12px;">
                                @foreach ($responsibilityPreview['unresolved_delinquency_cases'] as $case)
                                    <div class="field">
                                        <label for="full_transfer_case_{{ $case->case_id }}">
                                            {{ $case->code }} — {{ $case->vendor?->full_name ?? 'Vendor unavailable' }}
                                        </label>
                                        <select id="full_transfer_case_{{ $case->case_id }}"
                                                name="delinquency_replacements[{{ $case->case_id }}]">
                                            <option value="">Match its stall allocation automatically</option>
                                            @foreach ($activeStaff as $member)
                                                <option value="{{ $member->staff_id }}"
                                                    @selected(old('delinquency_replacements.'.$case->case_id) == $member->staff_id)>
                                                    {{ $member->full_name }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif

                    <p class="muted tiny" style="margin-bottom:16px;">
                        Review the responsibility preview above before continuing. Full transfer retains the existing
                        pending vendor approval blockers and offboarding checks.
                    </p>
                    <button type="submit" class="btn btn-primary">Transfer all and deactivate</button>
                </form>
            </div>

            <div data-transfer-mode-panel="selected" @if ($transferScope !== 'selected') hidden @endif>
                <div class="hint" style="margin-bottom:16px;">
                    Only selected blocks and their associated responsibilities will be transferred. Both the outgoing
                    and destination staff accounts remain Active. Finalized reservation history and payment attribution
                    remain unchanged.
                </div>

                @if ($canTransferSelectedBlocks)
                    <form method="POST"
                          action="{{ route('admin.market-staff.transfer-selected-blocks', $staffMember) }}"
                          data-transfer-form="selected"
                          data-confirm-message="Transfer only the selected blocks and their related assignments? Both staff accounts will remain Active.">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="transfer_scope" value="selected">

                        <div class="field">
                            <label for="selected_replacement_staff_id">
                                Destination Market Staff <span class="req">*</span>
                            </label>
                            <select id="selected_replacement_staff_id"
                                    name="replacement_staff_id"
                                    required>
                                <option value="">Select destination staff</option>
                                @foreach ($activeStaff as $member)
                                    <option value="{{ $member->staff_id }}"
                                        @selected($transferScope === 'selected' && old('replacement_staff_id') == $member->staff_id)>
                                        {{ $member->full_name }}
                                    </option>
                                @endforeach
                            </select>
                            @error('replacement_staff_id')
                                <p class="field-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="field" style="margin-top:20px;">
                            <label>Select blocks to transfer <span class="req">*</span></label>
                            <p class="muted tiny">
                                Only blocks currently assigned to {{ $staffMember->full_name }} are available.
                                Associated vendors move only when their reservation-associated stalls are all included.
                            </p>

                            <div style="
                                display:grid;
                                grid-template-columns:repeat(auto-fill,minmax(220px,1fr));
                                gap:12px;
                                margin-top:14px;
                            ">
                                @foreach ($assignedBlocks as $block)
                                    @php
                                        $blockStallIds = $responsibilityPreview['stalls']
                                            ->filter(fn ($stall): bool => $stall->block_number === (int) $block)
                                            ->pluck('stall_id')
                                            ->map(fn ($stallId): int => (int) $stallId);
                                        $blockPendingCount = $responsibilityPreview['pending_request_responsibilities']
                                            ->filter(fn ($row): bool => $blockStallIds->contains((int) $row->stall_id))
                                            ->count();
                                        $blockUnfinalizedCount = $responsibilityPreview['unfinalized_reservation_responsibilities']
                                            ->filter(fn ($row): bool => $blockStallIds->contains((int) $row->stall_id))
                                            ->count();
                                    @endphp
                                    <label style="
                                        display:flex;
                                        align-items:flex-start;
                                        gap:10px;
                                        padding:12px;
                                        border:1px solid var(--border);
                                        border-radius:8px;
                                        cursor:pointer;
                                        margin:0;
                                    ">
                                        <input
                                            type="checkbox"
                                            name="selected_blocks[]"
                                            value="{{ $block }}"
                                            data-selected-block
                                            data-stall-count="{{ $blockStallIds->count() }}"
                                            data-pending-count="{{ $blockPendingCount }}"
                                            data-unfinalized-count="{{ $blockUnfinalizedCount }}"
                                            style="width:17px;height:17px;flex:none;margin-top:2px;"
                                            {{ in_array((string) $block, $oldSelectedBlocks, true) ? 'checked' : '' }}
                                        >
                                        <span>
                                            <strong>Block {{ $block }}</strong>
                                            <small class="muted tiny" style="display:block;font-weight:400;">
                                                {{ $blockStallIds->count() }} stall(s),
                                                {{ $blockPendingCount }} pending request responsibility(ies),
                                                {{ $blockUnfinalizedCount }} unfinished reservation responsibility(ies)
                                            </small>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            <p class="muted tiny" data-selected-block-summary aria-live="polite" style="margin-top:10px;">
                                Select one or more blocks to see the responsibility totals for this transfer.
                            </p>
                            <p class="field-error" data-selected-block-error hidden>
                                Select at least one block to transfer.
                            </p>
                            @error('selected_blocks')
                                <p class="field-error">{{ $message }}</p>
                            @enderror
                            @error('selected_blocks.*')
                                <p class="field-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="hint" style="margin-top:20px;margin-bottom:16px;">
                            <strong>Selected-block rules:</strong>
                            <ul style="margin:8px 0 0 18px;">
                                <li>Pending request and unfinished reservation-stall responsibilities for selected stalls move with the block.</li>
                                <li>Only unresolved delinquency cases explicitly assigned to this staff member and wholly within the selected responsibilities move. Cross-block cases block the transfer; legacy unassigned cases remain unchanged.</li>
                                <li>All stalls associated with a transferred vendor must be included; otherwise that vendor assignment remains with the outgoing staff member.</li>
                                <li>Both staff members remain Active.</li>
                            </ul>
                        </div>
                        <button type="submit" class="btn btn-primary">Transfer selected blocks</button>
                    </form>
                @else
                    <p class="hint">This staff member currently has no assigned blocks to transfer.</p>
                @endif
            </div>
        @endif
    </section>

</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const section = document.querySelector('[data-responsibility-transfer]');
        const scope = section?.querySelector('[data-transfer-scope]');

        if (!section || !scope) {
            return;
        }

        scope.disabled = false;

        const panels = [...section.querySelectorAll('[data-transfer-mode-panel]')];
        const updateScope = () => {
            panels.forEach((panel) => {
                panel.hidden = panel.dataset.transferModePanel !== scope.value;
            });
        };

        scope.addEventListener('change', updateScope);
        updateScope();

        const fullForm = section.querySelector('[data-transfer-form="full"]');
        fullForm?.addEventListener('submit', (event) => {
            if (scope.value !== 'full') {
                event.preventDefault();
                updateScope();
                return;
            }

            if (!window.confirm(fullForm.dataset.confirmMessage)) {
                event.preventDefault();
            }
        });

        const selectedForm = section.querySelector('[data-transfer-form="selected"]');
        if (selectedForm) {
            const blockInputs = [...selectedForm.querySelectorAll('[data-selected-block]')];
            const selectedSummary = selectedForm.querySelector('[data-selected-block-summary]');
            const selectedBlockError = selectedForm.querySelector('[data-selected-block-error]');

            const updateSelectedSummary = () => {
                const selectedBlocks = blockInputs.filter((input) => input.checked);

                if (!selectedSummary) {
                    return;
                }

                if (selectedBlocks.length === 0) {
                    selectedSummary.textContent = 'Select one or more blocks to see the responsibility totals for this transfer.';
                    return;
                }

                const totals = selectedBlocks.reduce((result, input) => ({
                    stalls: result.stalls + Number(input.dataset.stallCount),
                    pending: result.pending + Number(input.dataset.pendingCount),
                    unfinalized: result.unfinalized + Number(input.dataset.unfinalizedCount),
                }), { stalls: 0, pending: 0, unfinalized: 0 });

                selectedSummary.textContent =
                    `${selectedBlocks.length} block(s) selected: ${totals.stalls} stall(s), `
                    + `${totals.pending} pending request responsibility(ies), `
                    + `${totals.unfinalized} unfinished reservation responsibility(ies).`;
            };

            blockInputs.forEach((input) => input.addEventListener('change', () => {
                if (selectedBlockError) {
                    selectedBlockError.hidden = true;
                }
                updateSelectedSummary();
            }));
            updateSelectedSummary();

            selectedForm.addEventListener('submit', (event) => {
                if (scope.value !== 'selected') {
                    event.preventDefault();
                    updateScope();
                    return;
                }

                if (blockInputs.length > 0 && !blockInputs.some((input) => input.checked)) {
                    event.preventDefault();
                    if (selectedBlockError) {
                        selectedBlockError.hidden = false;
                    }
                    blockInputs[0].focus();
                    return;
                }

                if (!window.confirm(selectedForm.dataset.confirmMessage)) {
                    event.preventDefault();
                }
            });
        }
    });
</script>

{{-- ASSIGNED VENDORS --}}
<section class="panel" style="margin-top:22px;">

    <div class="panel-head">
        <div>
            <h3>Assigned vendors</h3>
            <p class="muted tiny">
                Vendors currently assigned to this Market Staff member.
                Use the transfer options above to move assignments.
            </p>
        </div>
    </div>

    <div class="table-wrap">

        <table class="table">

            <thead>
                <tr>
                    <th>Vendor</th>
                    <th>Business name</th>
                    <th>Contact number</th>
                    <th>Vendor status</th>
                </tr>
            </thead>

            <tbody>

            @forelse ($staffMember->vendors as $vendor)

                <tr>

                    <td>
                        <span class="strong">
                            {{ $vendor->full_name }}
                        </span>
                        <small>{{ $vendor->code }}</small>
                    </td>

                    <td>{{ $vendor->business_name }}</td>

                    <td>{{ $vendor->contact_number }}</td>

                    <td>
                        <span class="pill {{ $vendorPill[$vendor->status] ?? 'pill-gray' }}">
                            {{ $vendor->status }}
                        </span>
                    </td>

                </tr>

            @empty

                <tr>
                    <td colspan="4" class="empty">
                        No vendors are currently assigned to this staff member.
                    </td>
                </tr>

            @endforelse

            </tbody>

        </table>

    </div>

</section>

{{-- ASSIGNED STALLS --}}
<section class="panel" style="margin-top:22px;">

    <div class="panel-head">
        <div>
            <h3>Assigned stalls</h3>
            <p class="muted tiny">
                Stalls currently under this Market Staff member's responsibility.
            </p>
        </div>
    </div>

    <div class="table-wrap">

        <table class="table">

            <thead>
                <tr>
                    <th>Stall number</th>
                    <th>Stall type</th>
                    <th>Stall status</th>
                </tr>
            </thead>

            <tbody>

            @forelse ($staffMember->stalls as $stall)

                <tr>

                    <td>
                        <span class="strong">
                            {{ $stall->stall_number }}
                        </span>
                    </td>

                    <td>{{ $stall->stall_type }}</td>

                    <td>{{ $stall->status }}</td>

                </tr>

            @empty

                <tr>
                    <td colspan="3" class="empty">
                        No stalls are currently assigned to this staff member.
                    </td>
                </tr>

            @endforelse

            </tbody>

        </table>

    </div>

</section>

{{-- TRANSFER AND STATUS HISTORY --}}
<section class="panel" style="margin-top:22px;">
    <div class="panel-head">
        <div>
            <h3>Transfer and status history</h3>
            <p class="muted tiny">Recent aggregate transfers and Market Staff activation/deactivation events.</p>
        </div>
    </div>

    @forelse ($transferHistory as $historyItem)
        <div class="kv">
            <span>
                {{ $historyItem->created_at?->format('d M Y H:i') ?? '—' }}
                · {{ str_replace('_', ' ', $historyItem->action) }}
            </span>
            <b>{{ $historyItem->actor_name ?? 'Administrator' }}</b>
        </div>
        <p class="muted tiny">{{ $historyItem->description }}</p>
    @empty
        <p class="muted tiny">No transfer or activation/deactivation history is recorded for this staff member.</p>
    @endforelse
</section>

{{-- HISTORICAL RECORDS NOTE --}}
<p class="muted tiny" style="margin-top:14px;">
    Historical reservations and payment records are retained when
    responsibilities are transferred. Only current vendor and stall
    assignments are changed.
</p>

@endsection
