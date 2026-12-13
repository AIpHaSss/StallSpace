@php
    $panelClass = $staffPortal ? 'staff-panel' : 'panel';
    $headingClass = $staffPortal ? 'staff-section-heading' : 'panel-head';
    $tableWrapClass = $staffPortal ? 'staff-table-wrap' : 'table-wrap';
    $tableClass = $staffPortal ? 'staff-table' : 'table';
@endphp

<section class="{{ $panelClass }}">
    <div class="{{ $headingClass }}">
        <div>
            @if ($staffPortal)
                <h2>Reservation Information</h2>
            @else
                <h3>Reservation Information</h3>
            @endif
            <p>{{ $reservation->code }} · {{ $reservation->reservation_status }}</p>
        </div>
        @if ($staffPortal)
            <span class="staff-status">{{ $reservation->contract_finalization_status ?: 'Contract not started' }}</span>
        @else
            <span class="pill pill-gray">{{ $reservation->contract_finalization_status ?: 'Contract not started' }}</span>
        @endif
    </div>

    <div class="{{ $staffPortal ? 'staff-vendor-detail-grid' : 'account-details' }}">
        @if ($staffPortal)
            <div class="staff-readonly-field"><span>Reservation reference</span><strong>{{ $reservation->code }} · ID {{ $reservation->reservation_id }}</strong></div>
            <div class="staff-readonly-field"><span>Vendor</span><strong>{{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }}</strong></div>
            <div class="staff-readonly-field"><span>Business</span><strong>{{ $reservation->vendor?->business_name ?: 'Not recorded' }}</strong></div>
            <div class="staff-readonly-field"><span>Reservation status</span><strong>{{ $reservation->reservation_status }}</strong></div>
            <div class="staff-readonly-field"><span>Rental period</span><strong>{{ $reservation->start_date?->format('M d, Y') ?? 'Not recorded' }} – {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}</strong></div>
            <div class="staff-readonly-field"><span>Rental duration</span><strong>{{ $reservation->rental_months }} month(s)</strong></div>
            <div class="staff-readonly-field"><span>Contract status</span><strong>{{ $reservation->contract_finalization_status ?: 'Not started' }}</strong></div>
            <div class="staff-readonly-field"><span>Requirements received</span><strong>{{ $reservation->requirements_submitted_at?->format('M d, Y g:i A') ?? 'Not recorded' }}</strong></div>
            <div class="staff-readonly-field"><span>Contract finalized</span><strong>{{ $reservation->contract_finalized_at?->format('M d, Y g:i A') ?? 'Not finalized' }}</strong></div>
            <div class="staff-readonly-field"><span>Finalized by</span><strong>{{ $reservation->contract_finalized_by_name ?: 'Not recorded' }}</strong></div>
        @else
            <div><small>Reservation reference</small><strong>{{ $reservation->code }} · ID {{ $reservation->reservation_id }}</strong></div>
            <div><small>Vendor</small><strong>{{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }}</strong></div>
            <div><small>Business</small><strong>{{ $reservation->vendor?->business_name ?: 'Not recorded' }}</strong></div>
            <div><small>Reservation status</small><strong>{{ $reservation->reservation_status }}</strong></div>
            <div><small>Rental period</small><strong>{{ $reservation->start_date?->format('M d, Y') ?? 'Not recorded' }} – {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}</strong></div>
            <div><small>Rental duration</small><strong>{{ $reservation->rental_months }} month(s)</strong></div>
            <div><small>Contract status</small><strong>{{ $reservation->contract_finalization_status ?: 'Not started' }}</strong></div>
            <div><small>Requirements received</small><strong>{{ $reservation->requirements_submitted_at?->format('M d, Y g:i A') ?? 'Not recorded' }}</strong></div>
            <div><small>Contract finalized</small><strong>{{ $reservation->contract_finalized_at?->format('M d, Y g:i A') ?? 'Not finalized' }}</strong></div>
            <div><small>Finalized by</small><strong>{{ $reservation->contract_finalized_by_name ?: 'Not recorded' }}</strong></div>
        @endif
    </div>
</section>

<section class="{{ $panelClass }}">
    <div class="{{ $headingClass }}">
        @if ($staffPortal)
            <h2>Base Rental</h2>
        @else
            <h3>Base Rental</h3>
        @endif
        @if ($staffPortal)
            <p>Only stalls assigned to your Market Staff account are listed; the total is shared by the reservation.</p>
        @else
            <p>Original reservation charges. Additional-stall charges are excluded.</p>
        @endif
    </div>

    <div class="{{ $tableWrapClass }}">
        <table class="{{ $tableClass }}">
            <thead>
                <tr>
                    <th>Stall</th>
                    <th>Map ID</th>
                    <th>Section / block</th>
                    <th>Location</th>
                    <th>Monthly rate</th>
                    <th>Rental period</th>
                    <th>Rental amount</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($baseStalls as $stall)
                    <tr>
                        <td>{{ $stall->stall_number }} · ID {{ $stall->stall_id }}</td>
                        <td>{{ $stall->map_id ?: 'Not recorded' }}</td>
                        <td>{{ $stall->section ?: 'Not recorded' }} · Block {{ $stall->block_number ?? 'Not recorded' }}</td>
                        <td>{{ $stall->stall_location ?: 'Not recorded' }}</td>
                        <td>{{ $stall->pivot?->monthly_rental_rate !== null ? '₱'.number_format((float) $stall->pivot->monthly_rental_rate, 2).'/month' : 'Not recorded' }}</td>
                        <td>
                            {{ filled($stall->pivot?->start_date)
                                ? \Illuminate\Support\Carbon::parse($stall->pivot->start_date)->format('M d, Y')
                                : ($reservation->start_date?->format('M d, Y') ?? 'Not recorded') }}
                            – {{ filled($stall->pivot?->end_date)
                                ? \Illuminate\Support\Carbon::parse($stall->pivot->end_date)->format('M d, Y')
                                : 'Open-ended' }}
                            ({{ $stall->pivot?->rental_months ?? $reservation->rental_months }} month(s))
                        </td>
                        <td>₱{{ number_format((float) ($stall->pivot?->rental_amount ?? 0), 2) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7">{{ $staffPortal ? 'No base-rental stalls assigned to your account.' : 'No base-rental stall details are recorded.' }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="{{ $staffPortal ? 'staff-vendor-detail-grid staff-actions-spaced' : 'mini-stats' }}">
        @if ($staffPortal)
            <div class="staff-readonly-field"><span>Base reservation rental total</span><strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong></div>
        @else
            <div><small>Base reservation rental total</small><strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong></div>
        @endif
    </div>
</section>

<section class="{{ $panelClass }}">
    <div class="{{ $headingClass }}">
        @if ($staffPortal)
            <h2>Additional-Stall Charges</h2>
        @else
            <h3>Additional-Stall Charges</h3>
        @endif
        <p>These charges remain separate from the Base Rental total and installment schedule.</p>
    </div>

    <div class="{{ $tableWrapClass }}">
        <table class="{{ $tableClass }}">
            <thead>
                <tr>
                    <th>Additional stall</th>
                    <th>Map ID / location</th>
                    <th>Rental period</th>
                    <th>Duration</th>
                    <th>Recorded charge</th>
                    <th>Paid</th>
                    <th>Status</th>
                    <th>Outstanding balance</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($additionalCharges as $charge)
                    <tr>
                        <td>{{ $charge->stall?->stall_number ?? 'Stall unavailable' }} · ID {{ $charge->stall_id ?? 'Not recorded' }}</td>
                        <td>
                            {{ $charge->stall?->map_id ?: 'No map ID' }}
                            <small>{{ $charge->stall?->section ?: 'Section not recorded' }} · Block {{ $charge->stall?->block_number ?? 'Not recorded' }}</small>
                            <small>{{ $charge->stall?->stall_location ?: 'Location not recorded' }}</small>
                        </td>
                        <td>{{ $charge->start_date?->format('M d, Y') ?? 'Not recorded' }} – {{ $charge->end_date?->format('M d, Y') ?? 'Open-ended' }}</td>
                        <td>{{ $charge->rental_months ?? 'Not recorded' }} month(s)</td>
                        <td>₱{{ number_format((float) $charge->rental_amount, 2) }}</td>
                        <td>₱{{ number_format((float) $charge->amount_paid, 2) }}</td>
                        <td>{{ $charge->payment_status ?: 'Not recorded' }}</td>
                        <td>₱{{ number_format($charge->balance, 2) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8">No additional-stall charges{{ $staffPortal ? ' for stalls assigned to your account' : '' }} are recorded.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

<section class="{{ $panelClass }}">
    <div class="{{ $headingClass }}">
        @if ($staffPortal)
            <h2>Stall Assignment and Verification</h2>
        @else
            <h3>Stall Assignment and Verification</h3>
        @endif
    </div>

    <div class="{{ $tableWrapClass }}">
        <table class="{{ $tableClass }}">
            <thead>
                <tr>
                    <th>Stall</th>
                    <th>Map ID / section / block</th>
                    <th>Assigned Market Staff</th>
                    <th>Verification status</th>
                    <th>Remarks</th>
                    <th>Verified at</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($stallResponsibilities as $responsibility)
                    <tr>
                        <td>{{ $responsibility->stall?->stall_number ?? 'Stall unavailable' }} · ID {{ $responsibility->stall_id }}</td>
                        <td>
                            {{ $responsibility->stall?->map_id ?: 'No map ID' }}
                            <small>{{ $responsibility->stall?->section ?: 'Section not recorded' }} · Block {{ $responsibility->stall?->block_number ?? 'Not recorded' }}</small>
                        </td>
                        <td>{{ $responsibility->responsibleStaff?->full_name ?? 'Not assigned' }}</td>
                        <td>{{ $responsibility->staff_verification_status ?: \App\Models\ReservationStall::VERIFICATION_PENDING }}</td>
                        <td>{{ $responsibility->staff_verification_remarks ?: 'No remarks recorded' }}</td>
                        <td>
                            {{ $responsibility->staff_verified_at?->format('M d, Y g:i A') ?? 'Not verified' }}
                            @if ($responsibility->staff_verified_by_name)
                                <small>{{ $responsibility->staff_verified_by_name }}</small>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">No stall responsibility records are available in this scope.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

<section class="{{ $panelClass }}">
    <div class="{{ $headingClass }}">
        @if ($staffPortal)
            <h2>Base Rental Payment Overview</h2>
        @else
            <h3>Base Rental Payment Overview</h3>
        @endif
        <p>Shared reservation-level payment history and installment schedule. Additional-stall payments are excluded.</p>
    </div>

    <div class="{{ $staffPortal ? 'staff-vendor-detail-grid' : 'mini-stats' }}">
        @if ($staffPortal)
            <div class="staff-readonly-field"><span>Base reservation total</span><strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong></div>
            <div class="staff-readonly-field"><span>Amount paid</span><strong>₱{{ number_format((float) $reservation->paid_total, 2) }}</strong></div>
            <div class="staff-readonly-field"><span>Remaining balance</span><strong>₱{{ number_format((float) $reservation->balance, 2) }}</strong></div>
            <div class="staff-readonly-field"><span>Payment status</span><strong>{{ $reservation->payment_status_label }}</strong></div>
        @else
            <div><small>Base reservation total</small><strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong></div>
            <div><small>Amount paid</small><strong>₱{{ number_format((float) $reservation->paid_total, 2) }}</strong></div>
            <div><small>Remaining balance</small><strong>₱{{ number_format((float) $reservation->balance, 2) }}</strong></div>
            <div><small>Payment status</small><strong>{{ $reservation->payment_status_label }}</strong></div>
        @endif
    </div>

    @if ($reservation->installmentSchedule)
        <h4 class="staff-actions-spaced">Installment schedule · {{ $reservation->installmentSchedule->schedule_status }}</h4>
        <div class="{{ $tableWrapClass }}">
            <table class="{{ $tableClass }}">
                <thead>
                    <tr><th>Installment</th><th>Due date</th><th>Amount due</th><th>Amount paid</th><th>Remaining</th><th>Status</th></tr>
                </thead>
                <tbody>
                    @foreach ($reservation->installmentSchedule->items as $item)
                        <tr>
                            <td>{{ $item->installment_number }}</td>
                            <td>{{ $item->due_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                            <td>₱{{ number_format((float) $item->amount_due, 2) }}</td>
                            <td>₱{{ number_format((float) $item->amount_paid, 2) }}</td>
                            <td>₱{{ number_format($item->outstanding_balance, 2) }}</td>
                            <td>{{ $item->installment_status ?: 'Not recorded' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="muted">No base installment schedule has been generated.</p>
    @endif

    <h4 class="staff-actions-spaced">Base Rental Payment History</h4>
    <div class="{{ $tableWrapClass }}">
        <table class="{{ $tableClass }}">
            <thead>
                <tr>
                    <th>Date</th><th>Type</th><th>Amount</th><th>Status</th><th>Official receipt</th>
                    <th>Reservation Staff</th><th>Processed by</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($reservation->payments as $payment)
                    <tr>
                        <td>{{ $payment->payment_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                        <td>{{ $payment->payment_type ?: 'Payment' }}</td>
                        <td>₱{{ number_format((float) $payment->amount, 2) }}</td>
                        <td>{{ $payment->payment_status ?: 'Not recorded' }}</td>
                        <td>{{ $payment->official_receipt_no ?: '—' }}</td>
                        <td>{{ $payment->staff?->full_name ?: 'Not recorded' }}</td>
                        <td>{{ $payment->processor_name ?: 'Processor not recorded' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7">No base rental payments recorded.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

<section class="{{ $panelClass }}">
    <div class="{{ $headingClass }}">
        @if ($staffPortal)
            <h2>Additional-Charge Payment Overview</h2>
        @else
            <h3>Additional-Charge Payment Overview</h3>
        @endif
        <p>Displayed separately; these records do not affect base rental balances or installments.</p>
    </div>

    @forelse ($additionalCharges as $charge)
        <h4>
            {{ $charge->stall?->stall_number ?? 'Additional stall' }}
            · Charge ₱{{ number_format((float) $charge->rental_amount, 2) }}
            · Balance ₱{{ number_format($charge->balance, 2) }}
        </h4>
        <div class="{{ $tableWrapClass }}">
            <table class="{{ $tableClass }}">
                <thead>
                    <tr><th>Date</th><th>Amount</th><th>Reference</th><th>Remarks</th><th>Recorded by</th></tr>
                </thead>
                <tbody>
                    @forelse ($charge->payments as $payment)
                        <tr>
                            <td>{{ $payment->payment_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                            <td>₱{{ number_format((float) $payment->amount, 2) }}</td>
                            <td>{{ $payment->reference ?: '—' }}</td>
                            <td>{{ $payment->remarks ?: '—' }}</td>
                            <td>{{ trim(($payment->admin?->first_name ?? '').' '.($payment->admin?->last_name ?? '')) ?: 'Not available' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">No payments recorded for this additional-stall charge.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @empty
        <p>No additional-charge payments are recorded.</p>
    @endforelse
</section>
