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

{{-- STAFF INFORMATION AND FULL TRANSFER --}}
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

    {{-- FULL RESPONSIBILITY TRANSFER --}}
    <section class="panel">

        <h3>Transfer responsibilities</h3>

        @if ($staffMember->status === 'Active')

            <p class="muted tiny">
                Transfer vendors, registered stalls, blocks, pending request-stall responsibilities,
                and unfinished reservation-stall responsibilities to another active Market Staff member.
            </p>

            @if ($activeStaff->isNotEmpty())

                <form method="POST"
                      action="{{ route('admin.market-staff.transfer-responsibilities', $staffMember) }}"
                      onsubmit="return confirm('Transfer ALL responsibilities and deactivate {{ $staffMember->full_name }}?')">

                    @csrf
                    @method('PATCH')

                    <div class="field" style="margin-top:18px;">

                        <label for="replacement_staff_id">
                            Replacement Market Staff
                            <span class="req">*</span>
                        </label>

                        <select id="replacement_staff_id"
                                name="replacement_staff_id"
                                required>

                            <option value="">Select replacement staff</option>

                            @foreach ($activeStaff as $member)
                                <option value="{{ $member->staff_id }}">
                                    {{ $member->full_name }}
                                </option>
                            @endforeach

                        </select>

                        @error('replacement_staff_id')
                            <p class="field-error">{{ $message }}</p>
                        @enderror

                    </div>

                    <div class="hint" style="margin-bottom:16px;">
                        Workload to transfer:
                        {{ $staffMember->vendors->count() }} vendor(s),
                        {{ $staffMember->stalls->count() }} registered stall(s),
                        {{ $assignedBlocks->count() }} block(s),
                        {{ $pendingRequestResponsibilityCount }} pending request-stall assignment(s),
                        and {{ $unfinalizedReservationResponsibilityCount }} unfinalized reservation-stall assignment(s).
                        Finalized reservations and all payment records remain unchanged.
                    </div>

                    <button type="submit" class="btn btn-primary">
                        Transfer responsibilities
                    </button>

                </form>

            @else

                <p class="hint" style="margin-top:16px;">
                    No other active Market Staff members are available
                    to receive these responsibilities.
                </p>

            @endif

        @else

            <div style="margin:16px 0;">
                <span class="pill pill-gray">Inactive</span>
            </div>

            <p class="muted tiny">
                This staff member is inactive and cannot receive new assignments.
            </p>

            <p class="hint" style="margin-top:12px;">
                Previous assignment history is retained.
            </p>

        @endif

    </section>

</div>

{{-- SELECTIVE BLOCK TRANSFER --}}
<section class="panel" style="margin-top:22px;">

    <div class="panel-head">
        <div>
            <h3>Transfer selected blocks</h3>
            <p class="muted tiny">
                Transfer only selected blocks, their registered stalls,
                affected vendors, pending request-stall responsibilities, and unfinished reservation-stall responsibilities to another active Market Staff member.
            </p>
        </div>
    </div>

    @if ($staffMember->status === 'Active')

        @if ($activeStaff->isNotEmpty() && $assignedBlocks->isNotEmpty())

            <form method="POST"
                  action="{{ route('admin.market-staff.transfer-selected-blocks', $staffMember) }}"
                  onsubmit="return confirm('Are you sure you want to transfer the selected blocks and their affected assignments? Both staff members will remain Active.')">

                @csrf
                @method('PATCH')

                {{-- DESTINATION STAFF --}}
                <div class="field" style="margin-top:18px;">

                    <label for="selected_replacement_staff_id">
                        Destination Market Staff
                        <span class="req">*</span>
                    </label>

                    <select id="selected_replacement_staff_id"
                            name="replacement_staff_id"
                            required>

                        <option value="">Select destination staff</option>

                        @foreach ($activeStaff as $member)
                            <option value="{{ $member->staff_id }}">
                                {{ $member->full_name }}
                            </option>
                        @endforeach

                    </select>

                    @error('replacement_staff_id')
                        <p class="field-error">{{ $message }}</p>
                    @enderror

                </div>

                {{-- SELECT BLOCKS --}}
                <div class="field" style="margin-top:20px;">

                    <label>
                        Select blocks to transfer
                        <span class="req">*</span>
                    </label>

                    <p class="muted tiny">
                        Only blocks currently assigned to
                        {{ $staffMember->full_name }} are displayed.
                    </p>

                    <div style="
                        display:grid;
                        grid-template-columns:repeat(auto-fill,minmax(130px,1fr));
                        gap:12px;
                        margin-top:14px;
                    ">

                        @foreach ($assignedBlocks as $block)

                            <label style="
                                display:flex;
                                align-items:center;
                                gap:9px;
                                padding:12px;
                                border:1px solid var(--border);
                                border-radius:8px;
                                cursor:pointer;
                            ">

                                <input
                                    type="checkbox"
                                    name="selected_blocks[]"
                                    value="{{ $block }}"
                                    style="width:17px;height:17px;"
                                    {{ in_array((string) $block, old('selected_blocks', []), true) ? 'checked' : '' }}
                                >

                                <span>
                                    Block {{ $block }}
                                </span>

                            </label>

                        @endforeach

                    </div>

                    @error('selected_blocks')
                        <p class="field-error">{{ $message }}</p>
                    @enderror

                    @error('selected_blocks.*')
                        <p class="field-error">{{ $message }}</p>
                    @enderror

                </div>

                {{-- TRANSFER INFORMATION --}}
                <div class="hint" style="margin-top:20px;margin-bottom:16px;">

                    <strong>Important:</strong>

                    <ul style="margin:8px 0 0 18px;">
                        <li>Only selected blocks will be transferred.</li>
                        <li>Registered stalls in those blocks will follow.</li>
                        <li>Affected vendors will also be reassigned.</li>
                        <li>Pending request and unfinished reservation responsibilities for those stalls will move; transferred reservation verifications must be completed again.</li>
                        <li>All stalls associated with an affected vendor must be included in the selected blocks.</li>
                        <li>Both Market Staff members remain Active.</li>
                        <li>Finalized reservation responsibilities and all payment records remain unchanged.</li>
                    </ul>

                </div>

                <button type="submit" class="btn btn-primary">
                    Transfer selected blocks
                </button>

            </form>

        @else

            <p class="hint" style="margin-top:16px;">
                @if ($assignedBlocks->isEmpty())
                    This staff member currently has no assigned blocks to transfer.
                @else
                    No other active Market Staff members are available
                    to receive selected blocks.
                @endif
            </p>

        @endif

    @else

        <p class="hint" style="margin-top:16px;">
            Selective block transfers are available only for Active staff members.
        </p>

    @endif

</section>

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

{{-- HISTORICAL RECORDS NOTE --}}
<p class="muted tiny" style="margin-top:14px;">
    Historical reservations and payment records are retained when
    responsibilities are transferred. Only current vendor and stall
    assignments are changed.
</p>

@endsection
