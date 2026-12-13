<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdditionalRentalCharge;
use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\ReservationRequestStall;
use App\Models\ReservationStall;
use App\Models\Stall;
use App\Models\Vendor;
use App\Notifications\MarketStaffNotification;
use App\Services\DelinquencyCaseService;
use App\Services\RentalContractRequirementService;
use App\Services\RentalInstallmentScheduleService;
use App\Services\RentalPaymentNotificationService;
use App\Services\RentalPaymentRecordingService;
use App\Services\RentalSummaryReviewService;
use App\Services\ReservationAvailability;
use App\Support\AuditLogger;
use App\Support\MarketStaffAssignmentNotifier;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReservationController extends Controller
{
    public function index(Request $request)
    {
        $query = Reservation::with([
            'vendor',
            'stalls',
            'payments',
        ]);

        if ($status = $request->input('status')) {
            $query->where('reservation_status', $status);
        }

        if ($search = trim((string) $request->input('q'))) {
            $query->where(function ($w) use ($search) {
                $w->whereHas('vendor', function ($v) use ($search) {
                    $v->where(function ($x) use ($search) {
                        $x->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('business_name', 'like', "%{$search}%");
                    });
                })
                    ->orWhereHas('stalls', function ($s) use ($search) {
                        $s->where('stall.stall_number', 'like', "%{$search}%");
                    });
            });
        }

        return view('admin.reservations.index', [
            'reservations' => $query
                ->orderByDesc('reservation_id')
                ->paginate(10)
                ->withQueryString(),

            'counts' => Reservation::selectRaw(
                'reservation_status, count(*) as total'
            )
                ->groupBy('reservation_status')
                ->pluck('total', 'reservation_status'),
        ]);
    }

    public function show(
        Reservation $reservation,
        RentalInstallmentScheduleService $installmentSchedules
    ) {
        $reservation->load([
            'vendor',
            'stalls.staff',
            'stallResponsibilities.stall.staff',
            'stallResponsibilities.responsibleStaff',
            'staff',
            'admin',
            'payments.staff',
            'payments.admin',
            'payments.processedByStaff',
            'installmentSchedule.items',
            'contractRequirements.vendorDocument',
            'additionalRentalCharges.stall',
            'additionalRentalCharges.payments.admin',
        ]);
        $stallVerifications = $reservation->stallResponsibilities
            ->sortBy('stall_id')
            ->values();
        $verifiedStallCount = $stallVerifications
            ->filter(fn ($verification): bool => $verification->isVerified())
            ->count();
        $allRequiredStallsVerified = $stallVerifications->isNotEmpty()
            && $verifiedStallCount === $stallVerifications->count()
            && $stallVerifications->every(
                fn (ReservationStall $verification): bool => $verification->responsibleStaff
                    ?->isEligibleForResponsibilities() ?? false
            );
        $approvedRequests = ReservationRequest::query()
            ->where('reservation_id', $reservation->reservation_id)
            ->where('request_status', ReservationRequest::STATUS_APPROVED)
            ->with('stallResponsibilities.stall')
            ->orderBy('request_id')
            ->get();
        $missingLegacyStalls = collect();
        $manualInvestigationStalls = collect();

        if ($approvedRequests->count() === 1) {
            $knownStallIds = $stallVerifications
                ->pluck('stall_id')
                ->map(fn ($stallId): int => (int) $stallId);

            foreach ($approvedRequests->first()->stallResponsibilities as $sourceResponsibility) {
                if (! $knownStallIds->contains((int) $sourceResponsibility->stall_id)) {
                    $missingLegacyStalls->push([
                        'stall' => $sourceResponsibility->stall,
                        'source_request_id' => (int) $approvedRequests->first()->request_id,
                    ]);
                }
            }
        } elseif ($approvedRequests->count() > 1) {
            $knownStallIds = $stallVerifications
                ->pluck('stall_id')
                ->map(fn ($stallId): int => (int) $stallId);
            $expectedStallIds = $approvedRequests
                ->flatMap(fn (ReservationRequest $approvedRequest) => $approvedRequest->stallResponsibilities
                    ->pluck('stall_id'))
                ->map(fn ($stallId): int => (int) $stallId)
                ->unique()
                ->reject(fn (int $stallId): bool => $knownStallIds->contains($stallId))
                ->values();
            $stallsById = Stall::query()
                ->whereIn('stall_id', $expectedStallIds)
                ->get()
                ->keyBy('stall_id');
            $manualInvestigationStalls = $expectedStallIds
                ->map(fn (int $stallId): array => [
                    'stall_id' => $stallId,
                    'stall' => $stallsById->get($stallId),
                ]);
        } elseif (
            $approvedRequests->isEmpty()
            && $stallVerifications->isEmpty()
            && Schema::hasColumn('reservation', 'stall_id')
        ) {
            $legacyStallId = $reservation->getAttribute('stall_id');
            $legacyStall = $legacyStallId === null
                ? null
                : Stall::query()->find((int) $legacyStallId);

            if ($legacyStall) {
                $missingLegacyStalls->push([
                    'stall' => $legacyStall,
                    'source_request_id' => null,
                ]);
            }
        }

        // Automatically refresh installment statuses.
        if ($reservation->installmentSchedule) {

            foreach ($reservation->installmentSchedule->items as $item) {
                $item->refreshStatus();
            }

            // Reload the updated installment records.
            $reservation->load('installmentSchedule.items');
        }

        return view('admin.reservations.show', [
            'reservation' => $reservation,
            'stallVerifications' => $stallVerifications,
            'missingLegacyStalls' => $missingLegacyStalls,
            'manualInvestigationStalls' => $manualInvestigationStalls,
            'verifiedStallCount' => $verifiedStallCount,
            'allRequiredStallsVerified' => $allRequiredStallsVerified,
            'staff' => MarketStaff::orderBy('first_name')->get(),
            'eligibleResponsibilityStaff' => MarketStaff::query()
                ->eligibleForResponsibilities()
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(),
            'monthlyRentalAmount' => $reservation->installmentSchedule
                ? (float) $reservation->installmentSchedule->monthly_amount
                : $installmentSchedules->monthlyRentalAmount($reservation),
        ]);
    }

    public function rentalSummary(
        Reservation $reservation,
        RentalSummaryReviewService $rentalSummaryReview
    ) {
        $reservation->load([
            'vendor',
            'stalls',
            'stallResponsibilities.stall',
            'stallResponsibilities.responsibleStaff',
            'installmentSchedule.items',
            'payments.staff',
            'payments.admin',
            'payments.processedByStaff',
            'additionalRentalCharges.stall',
            'additionalRentalCharges.payments.admin',
        ]);

        $additionalCharges = $reservation->additionalRentalCharges;
        $additionalStallIds = $additionalCharges
            ->pluck('stall_id')
            ->map(fn ($stallId): int => (int) $stallId);
        $baseStalls = $reservation->stalls
            ->reject(fn (Stall $stall): bool => $additionalStallIds->contains(
                (int) $stall->stall_id
            ))
            ->sortBy('stall_number')
            ->values();

        return view('admin.reservations.rental-summary', [
            'reservation' => $reservation,
            'baseStalls' => $baseStalls,
            'stallResponsibilities' => $reservation->stallResponsibilities
                ->sortBy('stall_id')
                ->values(),
            'additionalCharges' => $additionalCharges,
            'staffPortal' => false,
            'rentalSummaryReview' => $rentalSummaryReview->state($reservation),
        ]);
    }

    public function approveRentalSummary(
        Request $request,
        Reservation $reservation,
        RentalSummaryReviewService $rentalSummaryReview
    ) {
        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);

        $data = $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $rentalSummaryReview->decide(
            $request,
            $reservation,
            $administrator,
            'approve',
            $data['remarks'] ?? null
        );

        return redirect()
            ->route('admin.reservations.rental-summary', $reservation)
            ->with('success', 'The Rental Summary has been approved.');
    }

    public function returnRentalSummary(
        Request $request,
        Reservation $reservation,
        RentalSummaryReviewService $rentalSummaryReview
    ) {
        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);

        $data = $request->validate([
            'remarks' => ['required', 'string', 'max:2000'],
        ]);

        $rentalSummaryReview->decide(
            $request,
            $reservation,
            $administrator,
            'return',
            $data['remarks']
        );

        return redirect()
            ->route('admin.reservations.rental-summary', $reservation)
            ->with('success', 'The Rental Summary has been returned for correction.');
    }

    public function assignStallResponsibility(
        Request $request,
        Reservation $reservation,
        int $stallId,
        MarketStaffAssignmentNotifier $assignmentNotifier
    ) {
        $data = $request->validate([
            'responsible_staff_id' => [
                'required',
                'integer',
                Rule::exists('market_staff', 'staff_id'),
            ],
        ]);
        $replacementStaffId = (int) $data['responsible_staff_id'];
        $preflightResponsibility = DB::table('reservation_stall')
            ->where('reservation_id', $reservation->reservation_id)
            ->where('stall_id', $stallId)
            ->first();
        $preflightPreviousStaffId = $preflightResponsibility?->responsible_staff_id === null
            ? null
            : (int) $preflightResponsibility->responsible_staff_id;
        $approvedRequestIds = DB::table('reservation_requests')
            ->where('reservation_id', $reservation->reservation_id)
            ->where('request_status', ReservationRequest::STATUS_APPROVED)
            ->orderBy('request_id')
            ->pluck('request_id')
            ->map(fn ($requestId): int => (int) $requestId)
            ->all();
        $sourceRequestId = count($approvedRequestIds) === 1
            ? $approvedRequestIds[0]
            : null;
        $sourceRequestStaffIds = $sourceRequestId === null
            ? collect()
            : DB::table('reservation_request_stall')
                ->where('request_id', $sourceRequestId)
                ->whereNotNull('responsible_staff_id')
                ->pluck('responsible_staff_id')
                ->map(fn ($staffId): int => (int) $staffId);
        $sourceResponsibilityStaffId = $sourceRequestId === null
            ? null
            : DB::table('reservation_request_stall')
                ->where('request_id', $sourceRequestId)
                ->where('stall_id', $stallId)
                ->value('responsible_staff_id');
        $legacyStallId = Schema::hasColumn('reservation', 'stall_id')
            ? DB::table('reservation')
                ->where('reservation_id', $reservation->reservation_id)
                ->value('stall_id')
            : null;
        $staffIdsToLock = collect([
            $preflightPreviousStaffId,
            $replacementStaffId,
        ])
            ->merge($sourceRequestStaffIds)
            ->filter(fn ($staffId): bool => $staffId !== null)
            ->map(fn ($staffId): int => (int) $staffId)
            ->unique()
            ->sort()
            ->values();

        DB::transaction(function () use (
            $request,
            $reservation,
            $stallId,
            $replacementStaffId,
            $preflightResponsibility,
            $preflightPreviousStaffId,
            $approvedRequestIds,
            $sourceRequestId,
            $sourceResponsibilityStaffId,
            $legacyStallId,
            $staffIdsToLock,
            $assignmentNotifier
        ): void {
            $lockedStaff = MarketStaff::query()
                ->whereIn('staff_id', $staffIdsToLock)
                ->orderBy('staff_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('staff_id');
            $staff = $lockedStaff->get($replacementStaffId);

            if (! $staff?->isEligibleForResponsibilities()) {
                throw ValidationException::withMessages([
                    'responsible_staff_id' => 'The replacement must be Active and have completed account activation.',
                ]);
            }

            $sourceRequest = null;
            $sourceRequestStalls = collect();
            if ($sourceRequestId !== null) {
                $sourceRequest = ReservationRequest::query()
                    ->whereKey($sourceRequestId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    (int) $sourceRequest->reservation_id !== (int) $reservation->reservation_id
                    || $sourceRequest->request_status !== ReservationRequest::STATUS_APPROVED
                ) {
                    throw ValidationException::withMessages([
                        'responsible_staff_id' => 'The linked approved request changed. Refresh and retry; if the reservation stall list remains unclear, request manual Admin investigation.',
                    ]);
                }

                $sourceRequestStalls = ReservationRequestStall::query()
                    ->where('request_id', $sourceRequestId)
                    ->orderBy('stall_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('stall_id');

                $currentSourceStaffId = $sourceRequestStalls
                    ->get($stallId)
                    ?->responsible_staff_id;
                if (
                    ($currentSourceStaffId === null
                        ? null
                        : (int) $currentSourceStaffId)
                    !== ($sourceResponsibilityStaffId === null
                        ? null
                        : (int) $sourceResponsibilityStaffId)
                ) {
                    throw ValidationException::withMessages([
                        'responsible_staff_id' => 'The approved request responsibility changed. Refresh and try again.',
                    ]);
                }
            }

            $lockedReservation = Reservation::query()
                ->whereKey($reservation->reservation_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedReservation->contract_finalization_status
                === Reservation::CONTRACT_FINALIZED
            ) {
                throw ValidationException::withMessages([
                    'responsible_staff_id' => 'A finalized rental contract cannot have its stall responsibility changed.',
                ]);
            }

            $responsibilities = ReservationStall::query()
                ->where('reservation_id', $lockedReservation->reservation_id)
                ->orderBy('stall_id')
                ->lockForUpdate()
                ->get();
            $responsibility = $responsibilities->firstWhere('stall_id', $stallId);
            $actualPreviousStaffId = $responsibility?->responsible_staff_id === null
                ? null
                : (int) $responsibility->responsible_staff_id;

            $stall = Stall::query()
                ->whereKey($stallId)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                ! $staff->isEligibleForResponsibilities()
                || (int) $stall->staff_id !== (int) $staff->staff_id
            ) {
                throw ValidationException::withMessages([
                    'responsible_staff_id' => 'Select the eligible, activated Market Staff member currently assigned to this stall.',
                ]);
            }

            if ($preflightResponsibility === null) {
                if ($responsibility !== null) {
                    throw ValidationException::withMessages([
                        'responsible_staff_id' => 'A responsibility row was created while this page was open. Refresh and try again.',
                    ]);
                }

                $sourceDetails = null;
                if ($sourceRequestId !== null) {
                    $requestStall = $sourceRequestStalls->get($stallId);
                    $requestStallIds = $sourceRequestStalls
                        ->pluck('stall_id')
                        ->map(fn ($id): int => (int) $id);
                    $additionalStallIds = DB::table('additional_rental_charges')
                        ->where('reservation_id', $lockedReservation->reservation_id)
                        ->whereNotNull('stall_id')
                        ->pluck('stall_id')
                        ->map(fn ($id): int => (int) $id);
                    $allReservationStallsAreExplained = $responsibilities->every(
                        fn (ReservationStall $existing): bool => $requestStallIds->contains((int) $existing->stall_id)
                            || $additionalStallIds->contains((int) $existing->stall_id)
                    );
                    $requestBaseTotal = round(
                        (float) $sourceRequestStalls->sum(
                            fn (ReservationRequestStall $item): float => (float) $item->rental_amount
                        ),
                        2
                    );
                    $requestDetailsAreComplete = $sourceRequestStalls->isNotEmpty()
                        && $sourceRequestStalls->every(
                            fn (ReservationRequestStall $item): bool => $item->start_date !== null
                                && $item->end_date !== null
                                && $item->rental_months !== null
                                && $item->rental_amount !== null
                        );
                    $existingBaseRowsMatchRequest = $responsibilities
                        ->filter(fn (ReservationStall $item): bool => $requestStallIds->contains((int) $item->stall_id))
                        ->every(function (ReservationStall $existing) use ($sourceRequestStalls): bool {
                            $source = $sourceRequestStalls->get($existing->stall_id);

                            return $source !== null
                                && $existing->start_date?->toDateString() === $source->start_date?->toDateString()
                                && $existing->end_date?->toDateString() === $source->end_date?->toDateString()
                                && (int) $existing->rental_months === (int) $source->rental_months
                                && round((float) $existing->rental_amount, 2) === round((float) $source->rental_amount, 2)
                                && (
                                    $existing->monthly_rental_rate === null
                                        ? $source->monthly_rental_rate === null
                                        : round((float) $existing->monthly_rental_rate, 2)
                                            === round((float) $source->monthly_rental_rate, 2)
                                );
                        });

                    if (
                        ! $requestStall
                        || ! $requestDetailsAreComplete
                        || ! $allReservationStallsAreExplained
                        || ! $existingBaseRowsMatchRequest
                        || round((float) $lockedReservation->total_amount, 2) !== $requestBaseTotal
                        || $additionalStallIds->contains($stallId)
                        || $sourceRequestStalls->contains(
                            fn (ReservationRequestStall $item): bool => $item->responsible_staff_id !== null
                                && ! $lockedStaff->has((int) $item->responsible_staff_id)
                        )
                    ) {
                        throw ValidationException::withMessages([
                            'responsible_staff_id' => 'The missing stall responsibility cannot be reconstructed reliably from the linked approved request. Stop and ask an Admin to investigate this reservation manually.',
                        ]);
                    }

                    $sourceDetails = [
                        'start_date' => $requestStall->start_date->toDateString(),
                        'end_date' => $requestStall->end_date->toDateString(),
                        'rental_months' => $requestStall->rental_months,
                        'monthly_rental_rate' => $requestStall->monthly_rental_rate,
                        'rental_amount' => $requestStall->rental_amount,
                    ];
                } elseif (
                    $approvedRequestIds !== []
                    || ! Schema::hasColumn('reservation', 'stall_id')
                    || (int) $legacyStallId !== $stallId
                    || $responsibilities->isNotEmpty()
                    || $lockedReservation->additionalRentalCharges()->exists()
                    || ! $lockedReservation->start_date
                    || ! $lockedReservation->end_date
                ) {
                    throw ValidationException::withMessages([
                        'responsible_staff_id' => 'The missing reservation-stall row cannot be tied to a reliable legacy stall record. Stop and ask an Admin to investigate this reservation manually.',
                    ]);
                } else {
                    $sourceDetails = [
                        'start_date' => $lockedReservation->start_date->toDateString(),
                        'end_date' => $lockedReservation->end_date->toDateString(),
                        'rental_months' => $lockedReservation->rental_months,
                        'monthly_rental_rate' => null,
                        'rental_amount' => $lockedReservation->total_amount,
                    ];
                }

                DB::table('reservation_stall')->insert([
                    'reservation_id' => $lockedReservation->reservation_id,
                    'stall_id' => $stallId,
                    'responsible_staff_id' => $staff->staff_id,
                    ...$sourceDetails,
                    'staff_verification_status' => ReservationStall::VERIFICATION_PENDING,
                    'staff_verified_by_id' => null,
                    'staff_verified_by_name' => null,
                    'staff_verified_at' => null,
                    'staff_verification_remarks' => null,
                ]);
                $stall->refreshStatus(true);
                $previousLabel = 'Missing reservation-stall row';
                $previousVerification = null;
                $auditAction = 'reservation_stall_responsibility_repaired';
            } else {
                if ($actualPreviousStaffId !== $preflightPreviousStaffId) {
                    throw ValidationException::withMessages([
                        'responsible_staff_id' => 'The reservation responsibility changed while this page was open. Refresh and try again.',
                    ]);
                }

                if (
                    $actualPreviousStaffId !== null
                    && $actualPreviousStaffId === (int) $staff->staff_id
                ) {
                    throw ValidationException::withMessages([
                        'responsible_staff_id' => 'This stall already has the eligible Staff member currently assigned to it.',
                    ]);
                }

                $previousStaff = $actualPreviousStaffId === null
                    ? null
                    : $lockedStaff->get($actualPreviousStaffId);
                $previousLabel = $previousStaff?->full_name
                    ?? ($actualPreviousStaffId === null
                        ? 'Unassigned'
                        : "Staff ID #{$actualPreviousStaffId} (record unavailable)");
                $previousVerification = [
                    'status' => $responsibility->staff_verification_status,
                    'verified_by_id' => $responsibility->staff_verified_by_id,
                    'verified_by_name' => $responsibility->staff_verified_by_name,
                    'verified_at' => $responsibility->staff_verified_at?->toISOString(),
                    'remarks' => $responsibility->staff_verification_remarks,
                ];
                $auditAction = $actualPreviousStaffId === null
                    ? 'reservation_stall_responsibility_assigned'
                    : 'reservation_stall_responsibility_repaired';
                $updated = DB::table('reservation_stall')
                    ->where('reservation_id', $lockedReservation->reservation_id)
                    ->where('stall_id', $stallId)
                    ->when(
                        $actualPreviousStaffId === null,
                        fn ($query) => $query->whereNull('responsible_staff_id'),
                        fn ($query) => $query->where('responsible_staff_id', $actualPreviousStaffId)
                    )
                    ->update([
                        'responsible_staff_id' => $staff->staff_id,
                        'staff_verification_status' => ReservationStall::VERIFICATION_PENDING,
                        'staff_verified_by_id' => null,
                        'staff_verified_by_name' => null,
                        'staff_verified_at' => null,
                        'staff_verification_remarks' => null,
                    ]);

                if ($updated !== 1) {
                    throw ValidationException::withMessages([
                        'responsible_staff_id' => 'The reservation responsibility changed before it could be saved. Refresh and try again.',
                    ]);
                }
            }

            $assignedAt = now();
            $verificationSnapshot = json_encode(
                $previousVerification,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );

            AuditLogger::record(
                $request,
                $auditAction,
                'Rental Stall Responsibility',
                "Reservation #{$lockedReservation->reservation_id}, stall #{$stall->stall_id} ({$stall->stall_number}): previous responsible Staff was {$previousLabel}; new responsible Staff is {$staff->full_name} (ID #{$staff->staff_id}). Previous verification snapshot: {$verificationSnapshot}. Live verification reset to Pending. Repaired at {$assignedAt->format('Y-m-d H:i:s')}.",
                $lockedReservation->reservation_id
            );

            $assignmentNotifier->afterCommit([
                [
                    'staff_id' => (int) $staff->staff_id,
                    'notification' => new MarketStaffNotification(
                        eventType: 'reservation_stall.responsibility_assigned',
                        title: 'Reservation stall responsibility assigned',
                        message: "You are now responsible for stall {$stall->stall_number} on reservation #{$lockedReservation->reservation_id}. Fresh verification and Rental Summary endorsement are required.",
                        relatedRecordType: 'reservation',
                        relatedRecordId: (int) $lockedReservation->reservation_id,
                        destinationRoute: 'market-staff.stall-verifications.index',
                        displayReference: "Reservation #{$lockedReservation->reservation_id} | Stall {$stall->stall_number}",
                    ),
                ],
            ]);
        }, 3);

        return redirect()
            ->route('admin.reservations.show', $reservation)
            ->with('success', 'The reservation stall responsibility was repaired. Fresh verification is required.');
    }

    public function updateStatus(Request $request, Reservation $reservation)
    {
        $data = $request->validate([
            'reservation_status' => [
                'required',
                Rule::in(Reservation::STATUSES),
            ],
        ]);

        $newStatus = $data['reservation_status'];
        $preflightResponsibleStaffIds = $newStatus === 'Confirmed'
            ? DB::table('reservation_stall')
                ->where('reservation_id', $reservation->reservation_id)
                ->pluck('responsible_staff_id')
                ->filter()
                ->map(fn ($staffId): int => (int) $staffId)
                ->unique()
                ->sort()
                ->values()
            : collect();
        $staffIdsToLock = $preflightResponsibleStaffIds;

        try {
            DB::transaction(function () use (
                $reservation,
                $newStatus,
                $preflightResponsibleStaffIds,
                $staffIdsToLock
            ) {
                $lockedStaff = $newStatus === 'Confirmed'
                    ? MarketStaff::query()
                        ->whereIn('staff_id', $staffIdsToLock)
                        ->orderBy('staff_id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('staff_id')
                    : collect();

                // Lock the reservation record.
                $lockedReservation = Reservation::where(
                    'reservation_id',
                    $reservation->reservation_id
                )->lockForUpdate()->firstOrFail();

                $currentStatus = $lockedReservation->reservation_status;

                $allowedTransitions = [
                    'Pending' => ['Pending', 'Confirmed', 'Cancelled'],
                    'Confirmed' => ['Confirmed', 'Cancelled', 'Completed'],
                    'Cancelled' => [],
                    'Completed' => [],
                ];

                if (
                    ! in_array(
                        $newStatus,
                        $allowedTransitions[$currentStatus] ?? [],
                        true
                    )
                ) {
                    if (in_array($currentStatus, ['Cancelled', 'Completed'], true)) {
                        throw new \Exception(
                            'Cancelled or completed reservations cannot be changed.'
                        );
                    }

                    throw new \Exception(
                        "A {$currentStatus} reservation cannot be changed to {$newStatus}."
                    );
                }

                if ($newStatus === 'Cancelled') {
                    $hasRecordedPayments = $lockedReservation->payments()
                        ->whereIn('payment_status', ['Paid', 'Recorded'])
                        ->lockForUpdate()
                        ->exists();

                    if ($hasRecordedPayments) {
                        throw new \Exception(
                            'This reservation cannot be cancelled because it has recorded payments and no refund workflow is available.'
                        );
                    }
                }

                // Prevent cancellation of active or ended confirmed rentals.
                if (
                    $newStatus === 'Cancelled' &&
                    $currentStatus === 'Confirmed'
                ) {
                    if (! $lockedReservation->start_date) {
                        throw new \Exception(
                            'This reservation cannot be cancelled because its rental start date is missing.'
                        );
                    }

                    $startDate = Carbon::parse(
                        $lockedReservation->start_date
                    )->toDateString();

                    $today = now()->toDateString();

                    if ($startDate <= $today) {
                        throw new \Exception(
                            'Active or ended confirmed rentals cannot be cancelled. Please handle this as an early termination if necessary.'
                        );
                    }
                }

                // Only confirmed reservations can be completed.
                if ($newStatus === 'Completed') {

                    if ($currentStatus !== 'Confirmed') {
                        throw new \Exception(
                            'Only confirmed reservations can be completed.'
                        );
                    }

                    if (
                        ! $lockedReservation->end_date ||
                        $lockedReservation->end_date->isFuture()
                    ) {
                        throw new \Exception(
                            'This reservation cannot be completed before its rental end date.'
                        );
                    }
                }

                // Check availability before confirmation.
                if ($newStatus === 'Confirmed') {
                    $vendor = Vendor::query()
                        ->where('vendor_id', $lockedReservation->vendor_id)
                        ->lockForUpdate()
                        ->first();

                    if (! $vendor || $vendor->status !== 'Active') {
                        throw new \Exception(
                            'This reservation cannot be confirmed because the vendor is not Active.'
                        );
                    }

                    $vendor->setRelation(
                        'documents',
                        $vendor->documents()->lockForUpdate()->get()
                    );
                    $missingDocuments = $vendor->missingRequiredDocuments();

                    if (! empty($missingDocuments)) {
                        throw new \Exception(
                            'This reservation cannot be confirmed. Required documents are missing or not verified: '
                            .implode(', ', $missingDocuments)
                        );
                    }

                    $reservationStalls = DB::table('reservation_stall')
                        ->where('reservation_id', $lockedReservation->reservation_id)
                        ->orderBy('stall_id')
                        ->lockForUpdate()
                        ->get();
                    $currentResponsibleStaffIds = $reservationStalls
                        ->pluck('responsible_staff_id')
                        ->filter()
                        ->map(fn ($staffId): int => (int) $staffId)
                        ->unique()
                        ->sort()
                        ->values();
                    if (
                        $reservationStalls->contains(
                            fn ($row): bool => $row->responsible_staff_id === null
                        )
                        || $currentResponsibleStaffIds->all()
                            !== $preflightResponsibleStaffIds->all()
                    ) {
                        throw new \Exception(
                            'One or more reservation-stall responsibilities changed or are unassigned. Refresh and repair them before confirmation.'
                        );
                    }

                    $stallIds = $reservationStalls
                        ->pluck('stall_id')
                        ->map(fn ($stallId): int => (int) $stallId)
                        ->all();
                    $availability = app(ReservationAvailability::class);
                    $stalls = $availability->lockStalls($stallIds)->keyBy('stall_id');

                    if ($stalls->isEmpty() || $stalls->count() !== count($stallIds)) {
                        throw new \Exception(
                            'This reservation has no valid associated stalls.'
                        );
                    }

                    if ($stalls->contains(fn ($stall) => $stall->is_archived)) {
                        throw new \Exception(
                            'This reservation cannot be confirmed because one or more associated stalls have been archived.'
                        );
                    }

                    foreach ($reservationStalls as $reservationStall) {
                        $stall = $stalls->get((int) $reservationStall->stall_id);

                        if ($stall->stall_status === 'Under Maintenance') {
                            throw new \Exception(
                                "Stall {$stall->stall_number} is under maintenance and cannot be confirmed."
                            );
                        }

                        if ($stall->rental_price === null || (float) $stall->rental_price <= 0) {
                            throw new \Exception(
                                "Stall {$stall->stall_number} no longer has a valid rental price."
                            );
                        }

                        $responsibleStaffId = (int) $reservationStall->responsible_staff_id;
                        $responsibleStaff = $lockedStaff->get($responsibleStaffId);

                        if (
                            ! $responsibleStaff
                            || ! $responsibleStaff->isEligibleForResponsibilities()
                            || (int) $stall->staff_id !== $responsibleStaffId
                        ) {
                            throw new \Exception(
                                "Stall {$stall->stall_number} has no eligible responsible Market Staff member currently assigned to it."
                            );
                        }

                        $startDate = $reservationStall->start_date
                            ?: $lockedReservation->start_date->toDateString();
                        $endDate = $reservationStall->end_date
                            ?? $lockedReservation->end_date?->toDateString();

                        if ($availability->hasConflicts(
                            [(int) $stall->stall_id],
                            $startDate,
                            $endDate,
                            exceptReservationId: (int) $lockedReservation->reservation_id
                        )) {
                            throw new \Exception(
                                "Stall {$stall->stall_number} has an overlapping Pending or Confirmed reservation or Pending request."
                            );
                        }
                    }

                    $existingStallCount = $availability->countOverlappingVendorStalls(
                        (int) $vendor->vendor_id,
                        $lockedReservation->start_date->toDateString(),
                        $lockedReservation->end_date?->toDateString(),
                        exceptReservationId: (int) $lockedReservation->reservation_id
                    );

                    // Include the stalls in the current reservation.
                    $totalStallCount = $existingStallCount + count($stallIds);

                    if ($totalStallCount > 2) {
                        throw new \Exception(
                            'This vendor can only rent a maximum of 2 stalls during overlapping rental periods.'
                        );
                    }

                    if ($lockedReservation->contract_finalization_status === null) {
                        app(RentalContractRequirementService::class)
                            ->initializeForReservation($lockedReservation, $vendor);
                    }
                }

                // Update reservation status.
                $lockedReservation->update([
                    'reservation_status' => $newStatus,
                ]);

                // Refresh all associated stall statuses.
                $lockedReservation->load('stalls');

                foreach ($lockedReservation->stalls as $stall) {
                    $stall->refreshStatus($newStatus === 'Confirmed');
                }
            }, 3);

        } catch (\Exception $e) {
            return back()->withErrors([
                'reservation_status' => $e->getMessage(),
            ]);
        }

        AuditLogger::record(
            $request,
            'status_updated',
            'Reservations',
            'Changed reservation status to '.$newStatus.'.',
            $reservation->reservation_id
        );

        return back()->with(
            'success',
            "Reservation marked {$newStatus}."
        );
    }

    public function ongoingRentals()
    {
        $today = now()->toDateString();

        // Refresh non-archived stall statuses.
        Stall::where('is_archived', false)
            ->chunkById(100, function ($stalls) {
                foreach ($stalls as $stall) {
                    $stall->refreshStatus();
                }
            }, 'stall_id');

        // Active rentals.
        $activeRentals = Reservation::with([
            'vendor',
            'stalls',
            'staff',
            'payments',
        ])
            ->where('reservation_status', 'Confirmed')
            ->whereDate('start_date', '<=', $today)
            ->where(function ($query) use ($today) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $today);
            })
            ->orderBy('end_date', 'asc')
            ->paginate(10, ['*'], 'active_page');

        // Upcoming rentals.
        $upcomingRentals = Reservation::with([
            'vendor',
            'stalls',
            'staff',
            'payments',
        ])
            ->where('reservation_status', 'Confirmed')
            ->whereDate('start_date', '>', $today)
            ->orderBy('start_date', 'asc')
            ->paginate(10, ['*'], 'upcoming_page');

        // Available, non-archived stalls for the Add Stall modal.
        $availableStalls = Stall::with('staff')
            ->where('is_archived', false)
            ->where('stall_status', 'Available')
            ->orderBy('stall_number')
            ->get();

        return view('admin.reservations.ongoing-rentals', compact(
            'activeRentals',
            'upcomingRentals',
            'availableStalls'
        ));
    }

    public function storeAdditionalStall(
        Request $request,
        Reservation $reservation,
        MarketStaffAssignmentNotifier $assignmentNotifier
    ) {
        $data = $request->validate([
            'stall_id' => [
                'required',
                'integer',
                Rule::exists('stall', 'stall_id')->where('is_archived', false),
            ],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        if (! Reservation::meetsMinimumContractDuration($data['start_date'], $data['end_date'])) {
            return back()
                ->withInput()
                ->withErrors([
                    'end_date' => 'All stall rentals require a minimum contract period of twelve (12) months.',
                ]);
        }

        $preflightStallStaffId = Stall::query()
            ->whereKey((int) $data['stall_id'])
            ->value('staff_id');

        if ($preflightStallStaffId === null) {
            return back()
                ->withInput()
                ->withErrors([
                    'additional_stall' => 'The selected stall has no current responsible Market Staff member.',
                ]);
        }

        $preflightStallStaffId = (int) $preflightStallStaffId;

        try {
            $assignmentAuditDetails = DB::transaction(function () use (
                $data,
                $reservation,
                $preflightStallStaffId,
                $assignmentNotifier
            ) {
                $staff = MarketStaff::query()
                    ->whereKey($preflightStallStaffId)
                    ->lockForUpdate()
                    ->first();

                // Lock the existing reservation before making changes.
                $lockedReservation = Reservation::where(
                    'reservation_id',
                    $reservation->reservation_id
                )->lockForUpdate()->firstOrFail();

                if ($lockedReservation->reservation_status !== 'Confirmed') {
                    throw new \Exception(
                        'A stall can only be added to a confirmed reservation.'
                    );
                }

                if (
                    $lockedReservation->contract_finalization_status
                    === Reservation::CONTRACT_FINALIZED
                ) {
                    throw new \Exception(
                        'A stall cannot be added after the rental contract has been finalized.'
                    );
                }

                $vendor = Vendor::query()
                    ->where('vendor_id', $lockedReservation->vendor_id)
                    ->lockForUpdate()
                    ->first();

                if (! $vendor || $vendor->status !== 'Active') {
                    throw new \Exception(
                        'The vendor must be Active before another stall can be added.'
                    );
                }

                $vendor->setRelation(
                    'documents',
                    $vendor->documents()->lockForUpdate()->get()
                );
                $missingDocuments = $vendor->missingRequiredDocuments();

                if (! empty($missingDocuments)) {
                    throw new \Exception(
                        'The vendor has missing or unverified required documents: '
                        .implode(', ', $missingDocuments)
                    );
                }

                if (! $staff?->isEligibleForResponsibilities()) {
                    throw new \Exception(
                        'The selected stall owner must be Active and have completed account activation.'
                    );
                }

                $stall = app(ReservationAvailability::class)
                    ->lockStalls([(int) $data['stall_id']])
                    ->first();

                if (! $stall) {
                    throw new \Exception(
                        'The selected stall does not exist or has been archived.'
                    );
                }

                if ($stall->is_archived || $stall->stall_status === 'Under Maintenance') {
                    throw new \Exception(
                        'The selected stall is archived or under maintenance.'
                    );
                }

                if ((int) $stall->staff_id !== $preflightStallStaffId) {
                    throw new \Exception(
                        'The selected stall responsibility changed during the operation. Refresh and retry.'
                    );
                }

                if ($stall->rental_price === null || (float) $stall->rental_price <= 0) {
                    throw new \Exception(
                        'The selected stall does not have a valid rental price.'
                    );
                }

                // Do not attach the same stall to this reservation twice.
                $alreadyAttached = DB::table('reservation_stall')
                    ->where('reservation_id', $lockedReservation->reservation_id)
                    ->where('stall_id', $stall->stall_id)
                    ->exists();

                if ($alreadyAttached) {
                    throw new \Exception(
                        'This stall is already included in this reservation.'
                    );
                }

                $availability = app(ReservationAvailability::class);
                if ($availability->hasConflicts(
                    [(int) $stall->stall_id],
                    $data['start_date'],
                    $data['end_date']
                )) {
                    throw new \Exception(
                        'The selected stall is already reserved or requested during the requested rental period.'
                    );
                }

                $existingStallCount = $availability->countOverlappingVendorStalls(
                    (int) $vendor->vendor_id,
                    $data['start_date'],
                    $data['end_date']
                );

                if ($existingStallCount >= 2) {
                    throw new \Exception(
                        'This vendor can only rent or reserve a maximum of 2 stalls at the same time.'
                    );
                }

                // Every partial rental month counts as a full month.
                $startDate = Carbon::parse($data['start_date'], config('app.timezone'))->startOfDay();
                $endDate = Carbon::parse($data['end_date'], config('app.timezone'))->startOfDay();

                $rentalMonths = (($endDate->year - $startDate->year) * 12)
                    + ($endDate->month - $startDate->month);

                if ($endDate->day > $startDate->day) {
                    $rentalMonths++;
                }

                $rentalMonths = max(1, $rentalMonths);

                $rentalAmount = round(
                    (float) $stall->rental_price * $rentalMonths,
                    2
                );

                // Keep this charge separate from the original reservation's
                // total amount, payment records, and installment schedule.
                AdditionalRentalCharge::create([
                    'reservation_id' => $lockedReservation->reservation_id,
                    'stall_id' => $stall->stall_id,
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'rental_months' => $rentalMonths,
                    'rental_amount' => $rentalAmount,
                    'amount_paid' => 0,
                    'payment_status' => 'Unpaid',
                ]);

                // Attach the stall to the same reservation number with its own dates.
                $lockedReservation->stalls()->attach($stall->stall_id, [
                    'responsible_staff_id' => (int) $staff->staff_id,
                    'staff_verification_status' => 'Pending',
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'rental_months' => $rentalMonths,
                    'rental_amount' => $rentalAmount,
                ]);

                $stall->refreshStatus(true);

                $assignmentNotifier->afterCommit([
                    [
                        'staff_id' => (int) $staff->staff_id,
                        'notification' => new MarketStaffNotification(
                            eventType: 'reservation_stall.additional_responsibility_assigned',
                            title: 'Additional reservation stall assigned',
                            message: "You are now responsible for stall {$stall->stall_number} (Stall ID #{$stall->stall_id}) on reservation #{$lockedReservation->reservation_id}. Fresh verification and Rental Summary endorsement are required.",
                            relatedRecordType: 'reservation',
                            relatedRecordId: (int) $lockedReservation->reservation_id,
                            destinationRoute: 'market-staff.stall-verifications.index',
                            displayReference: "Reservation #{$lockedReservation->reservation_id} | Stall {$stall->stall_number}",
                        ),
                    ],
                ]);

                return [
                    'reservation_id' => (int) $lockedReservation->reservation_id,
                    'stall_id' => (int) $stall->stall_id,
                    'staff_id' => (int) $staff->staff_id,
                    'verification_status' => 'Pending',
                ];
            }, 3);

        } catch (\Exception $e) {
            return back()
                ->withInput()
                ->withErrors([
                    'additional_stall' => $e->getMessage(),
                ]);
        }

        AuditLogger::record(
            $request,
            'stall_added',
            'Reservations',
            "Created additional reservation-stall assignment for reservation #{$assignmentAuditDetails['reservation_id']}: stall #{$assignmentAuditDetails['stall_id']} assigned to Market Staff #{$assignmentAuditDetails['staff_id']}; initial verification status: {$assignmentAuditDetails['verification_status']}.",
            $reservation->reservation_id
        );

        return redirect()
            ->route('admin.ongoing-rentals.index')
            ->with('success', 'Additional stall added to the existing reservation successfully.');
    }

    public function storePayment(
        Request $request,
        Reservation $reservation,
        RentalPaymentRecordingService $paymentRecorder,
        RentalInstallmentScheduleService $installmentSchedules,
        RentalPaymentNotificationService $rentalNotifications,
        DelinquencyCaseService $delinquencyCases
    ) {
        $data = $request->validate([
            'payment_type' => [
                'required',
                Rule::in([
                    'Full Payment',
                    'Installment Payment',
                    'Partial Payment',
                ]),
            ],
            'amount' => [
                'nullable',
                'numeric',
                'gt:0',
                'required_if:payment_type,Partial Payment',
            ],
            'payment_date' => 'required|date',
            'submission_token' => 'required|uuid',
        ]);

        if ($reservation->reservation_status === 'Cancelled') {
            return back()->withErrors([
                'payment' => 'Payments cannot be recorded for cancelled reservations.',
            ]);
        }

        try {
            $result = $paymentRecorder->record(
                $reservation,
                $data,
                $installmentSchedules,
                $request->session()->get('admin_id'),
                null
            );
        } catch (\Exception $e) {
            return back()->withErrors([
                'payment' => $e->getMessage(),
            ]);
        }

        // Handle repeated submissions using the same token.
        if ($result['duplicate']) {
            return redirect()
                ->route(
                    'admin.reservations.show',
                    $reservation->reservation_id
                )
                ->with(
                    'success',
                    'This payment was already recorded. Receipt No: '
                    .$result['payment']->official_receipt_no
                );
        }

        AuditLogger::record(
            $request,
            'payment_recorded',
            'Payments',
            'Recorded a payment for a reservation.',
            $result['payment']->payment_id
        );

        $rentalNotifications->notifyPaymentAfterCommit(
            $result['payment']
        );
        $delinquencyCases->recordPaymentUpdatesAfterCommit(
            $result['allocations'],
            $result['payment'],
            $request
        );

        return redirect()
            ->route(
                'admin.reservations.show',
                $reservation->reservation_id
            )
            ->with(
                'success',
                'Payment recorded successfully. Receipt No: '
                .$result['payment']->official_receipt_no
            );
    }

    public function destroy(Request $request, Reservation $reservation)
    {
        // Protect payment history from accidental deletion.
        if ($reservation->payments()->exists()) {
            return redirect()
                ->route('admin.reservations.index')
                ->with(
                    'error',
                    'This reservation cannot be deleted because it has payment records. Cancel it instead.'
                );
        }

        $reservationCode = $reservation->code;

        DB::transaction(function () use ($reservation) {

            // Keep a copy of the selected stalls before detaching them.
            $stalls = $reservation->stalls()->get();

            // Remove pivot records before deleting the reservation.
            $reservation->stalls()->detach();

            $reservation->delete();

            // Refresh the status of all previously selected stalls.
            foreach ($stalls as $stall) {
                $stall->refreshStatus();
            }
        });

        AuditLogger::record(
            $request,
            'deleted',
            'Reservations',
            'Deleted a reservation without payment records.',
            $reservation->reservation_id
        );

        return redirect()
            ->route('admin.reservations.index')
            ->with(
                'success',
                "Reservation {$reservationCode} deleted successfully."
            );
    }
}
