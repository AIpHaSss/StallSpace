@extends('market-staff.layouts.app')

@section('title', 'Dashboard')
@section('section', 'My workspace')
@section('heading', 'Dashboard')
@section('subheading', 'A current snapshot of the records assigned to your staff account.')

@section('content')
    <x-portal-welcome-banner
        workspace="MARKET STAFF WORKSPACE"
        :name="$marketStaff->full_name"
        description="Manage assigned vendors, stalls, reservations, and rental records."
        mark="S"
    />

    <section aria-labelledby="vendor-summary-heading">
        <div class="staff-section-heading">
            <div>
                <h2 id="vendor-summary-heading">Assigned vendors</h2>
                <p>Vendor counts are based on your current staff assignment.</p>
            </div>
        </div>
        <div class="staff-stat-grid">
            <article class="staff-stat">
                <span>Total assigned vendors</span>
                <strong>{{ (int) $vendorStats->total }}</strong>
                <small>Assigned to your staff account</small>
            </article>
            <article class="staff-stat">
                <span>Active vendors</span>
                <strong>{{ (int) $vendorStats->active }}</strong>
                <small>Current status: Active</small>
            </article>
            <article class="staff-stat">
                <span>Pending vendors</span>
                <strong>{{ (int) $vendorStats->pending }}</strong>
                <small>Current status: Pending</small>
            </article>
        </div>
    </section>

    <section aria-labelledby="stall-summary-heading">
        <div class="staff-section-heading">
            <div>
                <h2 id="stall-summary-heading">Assigned stalls</h2>
                <p>Stall counts use the current <code>staff_id</code> assignment.</p>
            </div>
        </div>
        <div class="staff-stat-grid staff-stat-grid-four">
            <article class="staff-stat">
                <span>Total assigned stalls</span>
                <strong>{{ (int) $stallStats->total }}</strong>
                <small>All statuses</small>
            </article>
            <article class="staff-stat">
                <span>Available</span>
                <strong>{{ (int) $stallStats->available }}</strong>
                <small>Ready for assignment</small>
            </article>
            <article class="staff-stat">
                <span>Reserved</span>
                <strong>{{ (int) $stallStats->reserved }}</strong>
                <small>Current status: Reserved</small>
            </article>
            <article class="staff-stat">
                <span>Occupied</span>
                <strong>{{ (int) $stallStats->occupied }}</strong>
                <small>Current status: Occupied</small>
            </article>
        </div>
    </section>

    <div class="staff-summary-row">
        <article class="staff-stat staff-stat-feature">
            <span>Pending reservations</span>
            <strong>{{ $pendingReservations }}</strong>
            <small>Reservations associated with your staff ID</small>
        </article>
        <article class="staff-stat staff-stat-feature">
            <span>Payments on reservations assigned to you</span>
            <strong>{{ (int) $paymentStats->count }}</strong>
            <small>
                ₱{{ number_format((float) $paymentStats->paid_total, 2) }} in shared base-rental payments (Paid or Recorded)
            </small>
        </article>
    </div>

    <section class="staff-panel" aria-labelledby="rental-monitoring-heading">
        <div class="staff-section-heading">
            <div>
                <h2 id="rental-monitoring-heading">Monthly rental monitoring</h2>
                <p>Outstanding installment balances for reservations with stalls assigned to you. Payment history is shared at the reservation level.</p>
            </div>
            <a class="staff-button staff-button-secondary" href="{{ route('market-staff.payments.reservations') }}">Manage rental payments</a>
        </div>
        <div class="staff-stat-grid staff-stat-grid-four">
            <article class="staff-stat">
                <span>Outstanding balance</span>
                <strong>₱{{ number_format($installmentSummary['outstanding'], 2) }}</strong>
                <small>Across all matching installments</small>
            </article>
            <article class="staff-stat">
                <span>Overdue</span>
                <strong>{{ $installmentSummary['overdue'] }}</strong>
                <small>Unpaid past the due date</small>
            </article>
            <article class="staff-stat">
                <span>Due today</span>
                <strong>{{ $installmentSummary['due'] }}</strong>
                <small>Unpaid and due today</small>
            </article>
            <article class="staff-stat">
                <span>Partially paid</span>
                <strong>{{ $installmentSummary['partially_paid'] }}</strong>
                <small>Remaining balance stays due</small>
            </article>
        </div>
        <div class="staff-table-wrap staff-actions-spaced">
            <p class="staff-muted">Showing up to 20 installments.</p>
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Vendor / business</th>
                        <th scope="col">Stall / map ID</th>
                        <th scope="col">Due date</th>
                        <th scope="col">Monthly amount</th>
                        <th scope="col">Paid</th>
                        <th scope="col">Outstanding</th>
                        <th scope="col">Status</th>
                        <th scope="col">Payment records</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($installmentItems as $item)
                        @php
                            $reservation = $item->schedule->reservation;
                            $stalls = $reservation->stalls;
                            $stallNumbers = $stalls->pluck('stall_number')->filter()->unique()->implode(', ');
                            $mapIds = $stalls->pluck('map_id')->filter()->unique()->implode(', ');
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }}</strong>
                                <br><small>{{ $reservation->vendor?->business_name ?? 'Business not recorded' }}</small>
                            </td>
                            <td>{{ $stallNumbers ?: 'Not recorded' }}<br><small>Map: {{ $mapIds ?: 'Not recorded' }}</small></td>
                            <td>{{ $item->due_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                            <td>₱{{ number_format((float) $item->amount_due, 2) }}</td>
                            <td>₱{{ number_format((float) $item->amount_paid, 2) }}</td>
                            <td>₱{{ number_format($item->outstanding_balance, 2) }}</td>
                            <td>
                                <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($item->installment_status) }}">
                                    {{ $item->installment_status }}
                                </span>
                            </td>
                            <td>
                                <a class="staff-button staff-button-secondary" href="{{ route('market-staff.payments.index', ['q' => $reservation->code]) }}">View records</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="staff-empty-cell">No outstanding monthly rental installments are recorded for your assigned vendors.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($assignedBlocks->isNotEmpty())
        <section class="staff-panel" aria-labelledby="block-responsibilities-heading">
            <div class="staff-section-heading">
                <div>
                    <h2 id="block-responsibilities-heading">Block responsibilities</h2>
                    <p>These are the block assignments associated with your staff account.</p>
                </div>
            </div>
            <div class="staff-block-list">
                @foreach ($assignedBlocks as $blockNumber)
                    <span class="staff-block-chip">Block {{ $blockNumber }}</span>
                @endforeach
            </div>
        </section>
    @endif

    <div class="staff-dashboard-columns">
        <section class="staff-panel" aria-labelledby="recent-reservations-heading">
            <div class="staff-section-heading">
                <div>
                    <h2 id="recent-reservations-heading">Recent reservation activity</h2>
                    <p>Latest reservations containing stalls assigned to your staff account. Only your stall details are shown.</p>
                </div>
            </div>
            <div class="staff-table-wrap">
                <table class="staff-table">
                    <thead>
                        <tr>
                            <th scope="col">Reservation</th>
                            <th scope="col">Vendor</th>
                            <th scope="col">Stalls</th>
                            <th scope="col">Date</th>
                            <th scope="col">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentReservations as $reservation)
                            <tr>
                                <td class="staff-table-strong">{{ $reservation->code }}</td>
                                <td>{{ $reservation->vendor?->full_name ?? 'Vendor unavailable' }}</td>
                                <td>
                                    @forelse ($reservation->stalls as $stall)
                                        {{ $stall->stall_number }}@if (! $loop->last), @endif
                                    @empty
                                        <span class="staff-muted">No stall linked</span>
                                    @endforelse
                                </td>
                                <td>{{ $reservation->reservation_date?->format('M d, Y') ?? 'Not available' }}</td>
                                <td>
                                    <span class="staff-status staff-status-{{ \Illuminate\Support\Str::slug($reservation->reservation_status) }}">
                                        {{ $reservation->reservation_status }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="staff-empty-cell">
                                    No reservation activity is associated with your account yet.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="staff-panel" aria-labelledby="recent-activity-heading">
            <div class="staff-section-heading">
                <div>
                    <h2 id="recent-activity-heading">Your recent activity</h2>
                    <p>Activity is shown only when audit records identify your staff account.</p>
                </div>
            </div>
            @forelse ($recentActivity as $activity)
                <article class="staff-activity-item">
                    <div class="staff-activity-mark" aria-hidden="true"></div>
                    <div>
                        <strong>{{ $activity->action }}</strong>
                        <p>{{ $activity->description }}</p>
                        <small>{{ $activity->module }} · {{ $activity->created_at?->format('M d, Y g:i A') ?? 'Time unavailable' }}</small>
                    </div>
                </article>
            @empty
                <div class="staff-empty">
                    <strong>No recorded activity yet</strong>
                    <p>Staff activity will appear here when an audit record is associated with your account.</p>
                </div>
            @endforelse
        </section>
    </div>
@endsection
