@extends('layouts.vendor')

@section('title', 'Vendor Dashboard')
@section('heading', 'Vendor Dashboard')

@section('content')
    @php
        $statusClasses = [
            'Active' => 'pill-green',
            'Pending' => 'pill-yellow',
            'Inactive' => 'pill-gray',
            'Up-to-Date' => 'pill-green',
            'Partial' => 'pill-yellow',
            'Unpaid' => 'pill-red',
        ];
        $allCurrentAndUpcoming = $currentReservations->concat($upcomingReservations);
        $paymentStatusFor = static function ($reservation): string {
            $paid = (float) $reservation->payments
                ->whereIn('payment_status', ['Paid', 'Recorded'])
                ->sum('amount');
            $total = (float) $reservation->total_amount;

            if ($total <= 0 || $paid >= $total) {
                return 'Up-to-Date';
            }

            return $paid > 0 ? 'Partial' : 'Unpaid';
        };
        $paymentStatusCounts = $allCurrentAndUpcoming->countBy($paymentStatusFor);
        $paymentStatuses = [
            'Up-to-Date' => $paymentStatusCounts->get('Up-to-Date', 0),
            'Partial' => $paymentStatusCounts->get('Partial', 0),
            'Unpaid' => $paymentStatusCounts->get('Unpaid', 0),
        ];
    @endphp

    <div class="vendor-dashboard">
        <x-portal-welcome-banner
            workspace="VENDOR WORKSPACE"
            :name="$vendor->full_name"
            description="Review your market account, reservation requests, required documents, and rental payments."
            mark="V"
        >
            <x-slot:meta>{{ $vendor->business_name }} · Vendor {{ $vendor->code }}</x-slot:meta>
            <x-slot:aside>
                @if ($vendor->staff)
                    <div class="vendor-support">
                        <span>Assigned Market Staff</span>
                        <strong>{{ $vendor->staff->full_name }}</strong>
                    </div>
                @endif
            </x-slot:aside>
        </x-portal-welcome-banner>

        <div class="vendor-overview-grid">
            <section class="vendor-summary-card">
                <div class="vendor-card-heading">
                    <h2>Account overview</h2>
                    <span class="pill {{ $statusClasses[$vendor->status] ?? 'pill-gray' }}">{{ $vendor->status }}</span>
                </div>
                <p class="vendor-summary-primary">{{ $vendor->full_name }}</p>
                <p class="vendor-summary-muted">
                    @if ($vendor->account?->email_verified_at)
                        Registered email verified
                    @elseif ($vendor->account)
                        Email sign-in enabled
                    @else
                        Contact the Market Administrator to update your sign-in email
                    @endif
                </p>
                <a class="vendor-card-link" href="{{ route('vendor.account') }}">View account details</a>
            </section>

            <section class="vendor-summary-card">
                <div class="vendor-card-heading">
                    <h2>Required documents</h2>
                    <span class="vendor-card-count">{{ $documentOverview['verified'] }}/{{ $documentOverview['total'] }}</span>
                </div>
                <p class="vendor-summary-primary">
                    {{ $documentOverview['verified'] }} of {{ $documentOverview['total'] }} documents verified
                </p>
                <div
                    class="vendor-dashboard-progress-track"
                    role="progressbar"
                    aria-label="Required documents verified"
                    aria-valuemin="0"
                    aria-valuemax="{{ $documentOverview['total'] }}"
                    aria-valuenow="{{ $documentOverview['verified'] }}"
                    aria-valuetext="{{ $documentOverview['verified'] }} of {{ $documentOverview['total'] }} verified"
                >
                    <span style="width: {{ $documentOverview['total'] > 0 ? round($documentOverview['verified'] / $documentOverview['total'] * 100) : 0 }}%"></span>
                </div>
                <p class="vendor-summary-muted">
                    {{ $documentOverview['total'] }} required documents
                </p>
                <ul class="vendor-status-list">
                    <li><span>Not submitted or incomplete</span><strong>{{ $documentOverview['missing'] }}</strong></li>
                    <li><span>Pending verification</span><strong>{{ $documentOverview['pending'] }}</strong></li>
                    <li><span>Rejected</span><strong>{{ $documentOverview['rejected'] }}</strong></li>
                </ul>
                @if ($documentOverview['missing_types'] !== [])
                    <p class="vendor-summary-muted">Still needed: {{ implode(', ', $documentOverview['missing_types']) }}</p>
                @endif
                <a class="vendor-card-link" href="{{ route('vendor.documents.index') }}">Review documents</a>
            </section>

            <section class="vendor-summary-card">
                <div class="vendor-card-heading">
                    <h2>Reservation requests</h2>
                    <span class="vendor-card-count">{{ array_sum($reservationRequestCounts) }}</span>
                </div>
                <ul class="vendor-status-list">
                    @foreach (\App\Models\ReservationRequest::STATUSES as $status)
                        <li>
                            <span>{{ $status }}</span>
                            <strong>{{ $reservationRequestCounts[$status] ?? 0 }}</strong>
                        </li>
                    @endforeach
                </ul>
                <a class="vendor-card-link" href="{{ route('vendor.reservations.index') }}">View request history</a>
            </section>

            <section class="vendor-summary-card">
                <div class="vendor-card-heading">
                    <h2>Payment overview</h2>
                    <span class="vendor-card-count">{{ $allCurrentAndUpcoming->count() }}</span>
                </div>
                <ul class="vendor-status-list">
                    @foreach ($paymentStatuses as $status => $count)
                        <li>
                            <span class="pill {{ $statusClasses[$status] }}">{{ $status }}</span>
                            <strong>{{ $count }}</strong>
                        </li>
                    @endforeach
                </ul>
                <ul class="vendor-status-list">
                    <li><span>Scheduled balance</span><strong>₱{{ number_format($installmentSummary['outstanding'], 2) }}</strong></li>
                    <li><span>Overdue installments</span><strong>{{ $installmentSummary['overdue'] }}</strong></li>
                    <li><span>Due today</span><strong>{{ $installmentSummary['due'] }}</strong></li>
                    <li><span>Partially paid installments</span><strong>{{ $installmentSummary['partially_paid'] }}</strong></li>
                </ul>
                <p class="vendor-summary-muted">Payments are settled face-to-face with authorized Market Staff.</p>
                <a class="vendor-card-link" href="{{ route('vendor.payments.index') }}">View rental and payment history</a>
            </section>
        </div>

        <section class="vendor-rental-section" aria-labelledby="current-rentals-heading">
            <div class="vendor-section-heading">
                <div>
                    <h2 id="current-rentals-heading">Current confirmed rentals</h2>
                    <p>Rentals that have started and have not ended.</p>
                </div>
                <span class="vendor-card-count">{{ $currentReservations->count() }}</span>
            </div>

            @forelse ($currentReservations as $reservation)
                @php
                    $paidTotal = (float) $reservation->payments
                        ->whereIn('payment_status', ['Paid', 'Recorded'])
                        ->sum('amount');
                    $baseBalance = max(0, (float) $reservation->total_amount - $paidTotal);
                @endphp
                <article class="vendor-rental-card">
                    <div class="vendor-rental-heading">
                        <h3>{{ $reservation->code }}</h3>
                        <span class="pill pill-green">Confirmed · Current</span>
                    </div>
                    <div class="vendor-rental-details">
                        <div>
                            <span>Stalls</span>
                            <strong>{{ $reservation->stalls->pluck('stall_number')->join(', ') ?: 'No stall details' }}</strong>
                        </div>
                        <div>
                            <span>Rental period</span>
                            <strong>{{ $reservation->start_date?->format('M d, Y') }} to {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}</strong>
                        </div>
                        <div>
                            <span>Confirmed rental amount</span>
                            <strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong>
                        </div>
                        <div>
                            <span>Base reservation balance</span>
                            <strong>₱{{ number_format($baseBalance, 2) }}</strong>
                        </div>
                    </div>
                </article>
            @empty
                <div class="vendor-empty-state">
                    <strong>No current confirmed rentals</strong>
                    <p>Upcoming reservations and request decisions are shown separately below.</p>
                </div>
            @endforelse
        </section>

        <section class="vendor-rental-section" aria-labelledby="upcoming-rentals-heading">
            <div class="vendor-section-heading">
                <div>
                    <h2 id="upcoming-rentals-heading">Upcoming confirmed rentals</h2>
                    <p>Confirmed rentals that have not started yet.</p>
                </div>
                <span class="vendor-card-count">{{ $upcomingReservations->count() }}</span>
            </div>

            @forelse ($upcomingReservations as $reservation)
                @php
                    $paidTotal = (float) $reservation->payments
                        ->whereIn('payment_status', ['Paid', 'Recorded'])
                        ->sum('amount');
                    $baseBalance = max(0, (float) $reservation->total_amount - $paidTotal);
                @endphp
                <article class="vendor-rental-card">
                    <div class="vendor-rental-heading">
                        <h3>{{ $reservation->code }}</h3>
                        <span class="pill pill-info">Confirmed · Upcoming</span>
                    </div>
                    <div class="vendor-rental-details">
                        <div>
                            <span>Stalls</span>
                            <strong>{{ $reservation->stalls->pluck('stall_number')->join(', ') ?: 'No stall details' }}</strong>
                        </div>
                        <div>
                            <span>Rental period</span>
                            <strong>{{ $reservation->start_date?->format('M d, Y') }} to {{ $reservation->end_date?->format('M d, Y') ?? 'Open-ended' }}</strong>
                        </div>
                        <div>
                            <span>Confirmed rental amount</span>
                            <strong>₱{{ number_format((float) $reservation->total_amount, 2) }}</strong>
                        </div>
                        <div>
                            <span>Base reservation balance</span>
                            <strong>₱{{ number_format($baseBalance, 2) }}</strong>
                        </div>
                    </div>
                </article>
            @empty
                <div class="vendor-empty-state">
                    <strong>No upcoming confirmed rentals</strong>
                    <p>Approved rental requests will appear here once they are confirmed.</p>
                </div>
            @endforelse
        </section>

        <p class="vendor-finance-note">
            Reservation balances shown here cover the base reservation only. Any additional rental charges are itemized separately in rental and payment history.
        </p>
    </div>
@endsection
