@php
    $reviewPanelClass = $staffPortal ? 'staff-panel' : 'panel';
    $reviewHeadingClass = $staffPortal ? 'staff-section-heading' : 'panel-head';
    $reviewTableWrapClass = $staffPortal ? 'staff-table-wrap' : 'table-wrap';
    $reviewTableClass = $staffPortal ? 'staff-table' : 'table';
    $statusClass = match ($review['status']) {
        \App\Models\RentalSummaryReviewCycle::STATUS_APPROVED => 'pill pill-green',
        \App\Models\RentalSummaryReviewCycle::STATUS_PENDING_ADMIN_REVIEW => 'pill pill-blue',
        \App\Models\RentalSummaryReviewCycle::STATUS_RETURNED_FOR_CORRECTION => 'pill pill-yellow',
        default => 'pill pill-gray',
    };
@endphp

<section class="{{ $reviewPanelClass }}">
    <div class="{{ $reviewHeadingClass }}">
        <div>
            @if ($staffPortal)
                <h2>Rental Summary Endorsement</h2>
            @else
                <h3>Rental Summary Review</h3>
            @endif
            <p>Reservation-level review · Cycle {{ $review['cycle_number'] }}</p>
        </div>
        <span class="{{ $statusClass }}">{{ $review['status'] }}</span>
    </div>

    @if ($review['is_read_only'])
        <p class="muted">The rental contract has already been finalized. This Rental Summary is read-only; existing review history remains available.</p>
    @endif

    @if ($staffPortal)
        @forelse ($review['staff_progress'] as $progress)
            <div class="staff-vendor-detail-grid">
                <div class="staff-readonly-field">
                    <span>Your assigned stalls</span>
                    <strong>{{ implode(', ', $progress['stall_numbers']) }}</strong>
                </div>
                <div class="staff-readonly-field">
                    <span>Your endorsement status</span>
                    <strong>{{ $progress['status'] }}</strong>
                </div>
                @if ($progress['submitted_at'])
                    <div class="staff-readonly-field">
                        <span>Latest submission</span>
                        <strong>{{ $progress['submitted_at']->format('M d, Y g:i A') }}</strong>
                    </div>
                @endif
                @if ($progress['remarks'])
                    <div class="staff-readonly-field">
                        <span>Your latest remarks</span>
                        <strong>{{ $progress['remarks'] }}</strong>
                    </div>
                @endif
            </div>
        @empty
            <p>You do not have a current stall assignment in this reservation.</p>
        @endforelse

        @if ($review['can_endorse'])
            <form method="POST" action="{{ route('market-staff.stall-verifications.summary.endorse', $reservation->reservation_id) }}" class="staff-actions-spaced">
                @csrf
                <label for="endorsement-remarks">Endorsement remarks</label>
                <textarea id="endorsement-remarks" name="remarks" rows="3" maxlength="2000" required>{{ old('remarks') }}</textarea>
                @error('remarks')
                    <p class="form-error">{{ $message }}</p>
                @enderror
                @error('endorsement')
                    <p class="form-error">{{ $message }}</p>
                @enderror
                @error('review')
                    <p class="form-error">{{ $message }}</p>
                @enderror
                <p class="muted">Submitting confirms that you reviewed the displayed rental and verification details for your assigned stalls. It does not change rental amounts or approve the overall summary.</p>
                <button class="staff-button staff-button-primary" type="submit">
                    {{ in_array($review['own_status'], ['Requires resubmission', 'Requires re-endorsement'], true) ? 'Submit updated endorsement' : 'Endorse assigned stalls' }}
                </button>
            </form>
        @endif
    @else
        @if ($review['unassigned_stalls'] !== [])
            <p class="form-error">Staff responsibility must be assigned or repaired for: {{ implode(', ', $review['unassigned_stalls']) }}.</p>
        @endif

        <div class="{{ $reviewTableWrapClass }}">
            <table class="{{ $reviewTableClass }}">
                <thead>
                    <tr>
                        <th>Responsible Staff</th>
                        <th>Assigned stalls</th>
                        <th>Endorsement status</th>
                        <th>Submitted</th>
                        <th>Latest remarks</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($review['staff_progress'] as $progress)
                        <tr>
                            <td>{{ $progress['staff_name'] }}</td>
                            <td>{{ implode(', ', $progress['stall_numbers']) }}</td>
                            <td>{{ $progress['status'] }}</td>
                            <td>{{ $progress['submitted_at']?->format('M d, Y g:i A') ?? 'Not submitted' }}</td>
                            <td>{{ $progress['remarks'] ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">No responsible Market Staff members are assigned to this reservation.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($review['can_approve'])
            <p class="muted">All currently responsible Staff members have endorsed their assigned stalls. Approval does not finalize the rental contract.</p>
            <div class="staff-actions-spaced" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;">
                <form method="POST" action="{{ route('admin.reservations.rental-summary.approve', $reservation) }}">
                    @csrf
                    <label for="approval-remarks">Optional Admin remarks</label>
                    <textarea id="approval-remarks" name="remarks" rows="3" maxlength="2000">{{ old('remarks') }}</textarea>
                    <button class="button" type="submit">Approve Rental Summary</button>
                </form>
                <form method="POST" action="{{ route('admin.reservations.rental-summary.return', $reservation) }}">
                    @csrf
                    <label for="return-remarks">Correction instructions for Vendor</label>
                    <textarea id="return-remarks" name="remarks" rows="3" maxlength="2000" required>{{ old('remarks') }}</textarea>
                    @error('remarks')
                        <p class="form-error">{{ $message }}</p>
                    @enderror
                    <button class="button secondary" type="submit">Return for Correction</button>
                </form>
            </div>
        @endif

        @error('review')
            <p class="form-error">{{ $message }}</p>
        @enderror
    @endif

    @if ($review['history'] !== [])
        <div class="staff-actions-spaced">
            @if ($staffPortal)
                <h3>Your Endorsement and Review History</h3>
            @else
                <h4>Endorsement and Admin Review History</h4>
            @endif
            @foreach ($review['history'] as $cycle)
                <div class="staff-actions-spaced">
                    <h4>Cycle {{ $cycle['cycle_number'] }} · {{ $cycle['status'] }}</h4>
                    @if ($cycle['admin_name'])
                        <p>Decision by {{ $cycle['admin_name'] }} · {{ $cycle['decided_at']?->format('M d, Y g:i A') }}</p>
                    @endif
                    @if ($cycle['admin_remarks'])
                        <p>Admin remarks: {{ $cycle['admin_remarks'] }}</p>
                    @endif
                    <div class="{{ $reviewTableWrapClass }}">
                        <table class="{{ $reviewTableClass }}">
                            <thead>
                                <tr>
                                    @unless ($staffPortal)
                                        <th>Market Staff</th>
                                    @endunless
                                    <th>Version</th>
                                    <th>Stalls endorsed</th>
                                    <th>Submitted</th>
                                    <th>Remarks</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($cycle['endorsements'] as $endorsement)
                                    <tr>
                                        @unless ($staffPortal)
                                            <td>{{ $endorsement['staff_name'] }}</td>
                                        @endunless
                                        <td>{{ $endorsement['version'] }}</td>
                                        <td>{{ implode(', ', $endorsement['stall_numbers']) }}</td>
                                        <td>{{ $endorsement['submitted_at']?->format('M d, Y g:i A') }}</td>
                                        <td>{{ $endorsement['remarks'] }}</td>
                                        <td>{{ $endorsement['is_latest'] ? 'Latest' : 'Superseded' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ $staffPortal ? 5 : 6 }}">No endorsement history is available for this cycle.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</section>
