<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\ReservationRequestStall;
use App\Models\Stall;
use App\Models\Vendor;
use App\Services\RentalContractRequirementService;
use App\Services\ReservationAvailability;
use App\Support\AuditLogger;
use App\Support\MarketStaffAssignmentNotifier;
use App\Support\PortalNotificationService;
use App\Notifications\MarketStaffNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReservationRequestController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(ReservationRequest::STATUSES)],
        ]);

        $query = ReservationRequest::query()
            ->with([
                'staff:staff_id,first_name,last_name,status',
                'vendor:vendor_id,staff_id,first_name,middle_name,last_name,business_name',
                'vendor.staff:staff_id,first_name,last_name,status',
                'stalls:stall_id,staff_id,stall_number,stall_type',
                'stalls.staff:staff_id,first_name,last_name,status,activation_required',
                'stallResponsibilities.responsibleStaff:staff_id,first_name,last_name,status,activation_required',
            ]);

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $this->applySearch($query, $search);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('request_status', $filters['status']);
        }

        $reservationRequests = $query
            ->orderByRaw("CASE WHEN request_status = 'Pending' THEN 0 ELSE 1 END")
            ->orderByDesc('submitted_at')
            ->orderByDesc('request_id')
            ->paginate(12)
            ->withQueryString();

        $reservationRequests->getCollection()->each(
            fn (ReservationRequest $reservationRequest) => $this->setEstimatedTotal($reservationRequest)
        );

        return view('admin.reservation-requests.index', compact(
            'reservationRequests',
            'filters'
        ));
    }

    public function show(int $requestId): View
    {
        $reservationRequest = ReservationRequest::query()
            ->with([
                'staff:staff_id,first_name,last_name,status',
                'vendor:vendor_id,staff_id,first_name,middle_name,last_name,business_name,business_type,contact_number,email,address,status',
                'vendor.staff:staff_id,first_name,last_name,status',
                'stalls:stall_id,staff_id,stall_number,map_id,stall_type,stall_location',
                'stalls.staff:staff_id,first_name,last_name,status,activation_required',
                'stallResponsibilities.responsibleStaff:staff_id,first_name,last_name,status,activation_required',
                'reviewer:admin_id,first_name,last_name',
                'reservation:reservation_id,reservation_status,reservation_date,start_date,end_date,total_amount',
            ])
            ->where('request_id', $requestId)
            ->firstOrFail();

        $this->setEstimatedTotal($reservationRequest);
        $eligibleResponsibilityStaff = MarketStaff::query()
            ->eligibleForResponsibilities()
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        return view('admin.reservation-requests.show', compact(
            'reservationRequest',
            'eligibleResponsibilityStaff'
        ));
    }

    public function repairStallResponsibility(
        Request $request,
        int $requestId,
        int $stallId,
        MarketStaffAssignmentNotifier $assignmentNotifier
    ): RedirectResponse {
        $data = $request->validate([
            'responsible_staff_id' => [
                'required',
                'integer',
                Rule::exists('market_staff', 'staff_id'),
            ],
        ]);
        $replacementStaffId = (int) $data['responsible_staff_id'];
        $preflightResponsibility = ReservationRequestStall::query()
            ->where('request_id', $requestId)
            ->where('stall_id', $stallId)
            ->firstOrFail();
        $previousStaffId = $preflightResponsibility->responsible_staff_id === null
            ? null
            : (int) $preflightResponsibility->responsible_staff_id;
        $staffIdsToLock = collect([$previousStaffId, $replacementStaffId])
            ->filter(fn ($staffId): bool => $staffId !== null)
            ->map(fn ($staffId): int => (int) $staffId)
            ->unique()
            ->sort()
            ->values();

        DB::transaction(function () use (
            $request,
            $requestId,
            $stallId,
            $replacementStaffId,
            $previousStaffId,
            $staffIdsToLock,
            $assignmentNotifier
        ): void {
            $staffRecords = MarketStaff::query()
                ->whereIn('staff_id', $staffIdsToLock)
                ->orderBy('staff_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('staff_id');
            $replacementStaff = $staffRecords->get($replacementStaffId);

            if (! $replacementStaff?->isEligibleForResponsibilities()) {
                throw ValidationException::withMessages([
                    'responsible_staff_id' => 'The replacement must be Active and have completed account activation.',
                ]);
            }

            $reservationRequest = ReservationRequest::query()
                ->whereKey($requestId)
                ->lockForUpdate()
                ->firstOrFail();
            $this->ensurePending($reservationRequest);

            $responsibility = ReservationRequestStall::query()
                ->where('request_id', $requestId)
                ->where('stall_id', $stallId)
                ->lockForUpdate()
                ->firstOrFail();
            $actualPreviousStaffId = $responsibility->responsible_staff_id === null
                ? null
                : (int) $responsibility->responsible_staff_id;

            if ($actualPreviousStaffId !== $previousStaffId) {
                throw ValidationException::withMessages([
                    'responsible_staff_id' => 'The responsibility changed while this page was open. Refresh and try again.',
                ]);
            }

            $stall = Stall::query()
                ->whereKey($stallId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $stall->staff_id !== $replacementStaffId) {
                throw ValidationException::withMessages([
                    'responsible_staff_id' => 'Select the eligible Staff member currently assigned to this stall.',
                ]);
            }

            if ($actualPreviousStaffId === $replacementStaffId) {
                throw ValidationException::withMessages([
                    'responsible_staff_id' => 'This Staff member is already assigned to the request stall.',
                ]);
            }

            $updated = DB::table('reservation_request_stall')
                ->where('request_id', $requestId)
                ->where('stall_id', $stallId)
                ->when(
                    $actualPreviousStaffId === null,
                    fn ($query) => $query->whereNull('responsible_staff_id'),
                    fn ($query) => $query->where('responsible_staff_id', $actualPreviousStaffId)
                )
                ->update(['responsible_staff_id' => $replacementStaffId]);

            if ($updated !== 1) {
                throw ValidationException::withMessages([
                    'responsible_staff_id' => 'The responsibility changed before it could be saved. Refresh and try again.',
                ]);
            }

            $previousStaff = $previousStaffId === null
                ? null
                : $staffRecords->get($previousStaffId);
            $previousLabel = $previousStaff?->full_name
                ?? ($previousStaffId === null
                    ? 'Unassigned'
                    : "Staff ID #{$previousStaffId} (record unavailable)");
            $coordinatorId = $reservationRequest->staff_id === null
                ? 'not recorded'
                : "Staff ID #{$reservationRequest->staff_id}";
            $assignedAt = now();

            AuditLogger::record(
                $request,
                'reservation_request_stall_responsibility_repaired',
                'Reservation Requests',
                "Pending request #{$requestId}, stall #{$stallId} ({$stall->stall_number}): previous responsible Staff was {$previousLabel}; new responsible Staff is {$replacementStaff->full_name} (ID #{$replacementStaffId}). Original request coordinator remains {$coordinatorId}. Repaired at {$assignedAt->format('Y-m-d H:i:s')}.",
                $requestId
            );

            $assignmentNotifier->afterCommit([
                [
                    'staff_id' => $replacementStaffId,
                    'notification' => new MarketStaffNotification(
                        eventType: 'reservation_request.responsibility_assigned',
                        title: 'Reservation request stall assigned',
                        message: "You are now responsible for stall {$stall->stall_number} on pending reservation request #{$requestId}.",
                        relatedRecordType: 'reservation_request',
                        relatedRecordId: $requestId,
                        destinationRoute: 'market-staff.reservations.show',
                        destinationParameters: ['requestId' => $requestId],
                        displayReference: "Request #{$requestId} | Stall {$stall->stall_number}",
                    ),
                ],
            ]);
        }, 3);

        return redirect()
            ->route('admin.reservation-requests.show', $requestId)
            ->with('success', 'The pending request stall responsibility was repaired.');
    }

    public function approve(
        Request $request,
        int $requestId,
        PortalNotificationService $notifications
    ): RedirectResponse {
        $data = $request->validate([
            'review_remarks' => ['nullable', 'string', 'max:1000'],
        ]);
        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);
        $preflightRequest = ReservationRequest::query()
            ->whereKey($requestId)
            ->firstOrFail();
        $preflightStaffIdsToLock = DB::table('reservation_request_stall')
            ->where('request_id', $requestId)
            ->whereNotNull('responsible_staff_id')
            ->pluck('responsible_staff_id')
            ->map(fn ($staffId): int => (int) $staffId)
            ->merge(
                $preflightRequest->staff_id === null
                    ? []
                    : [(int) $preflightRequest->staff_id]
            )
            ->unique()
            ->sort()
            ->values();

        $reservationRequest = DB::transaction(function () use (
            $request,
            $requestId,
            $data,
            $administrator,
            $notifications,
            $preflightRequest,
            $preflightStaffIdsToLock
        ): ReservationRequest {
            $staffRecords = MarketStaff::query()
                ->whereIn('staff_id', $preflightStaffIdsToLock)
                ->orderBy('staff_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('staff_id');

            $reservationRequest = ReservationRequest::query()
                ->where('request_id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensurePending($reservationRequest);
            if (
                ($reservationRequest->staff_id === null
                    ? null
                    : (int) $reservationRequest->staff_id)
                !== ($preflightRequest->staff_id === null
                    ? null
                    : (int) $preflightRequest->staff_id)
            ) {
                $this->rejectApproval('The original request coordinator changed while approval was being prepared. Refresh and retry.');
            }
            $dates = $this->validatedRequestDates($reservationRequest);

            $requestSource = $reservationRequest->request_source
                ?: ReservationRequest::SOURCE_STAFF;

            if (! in_array($requestSource, ReservationRequest::SOURCES, true)) {
                $this->rejectApproval('This request has an unsupported submitter source.');
            }

            $coordinatorId = $reservationRequest->staff_id === null
                ? null
                : (int) $reservationRequest->staff_id;
            if ($coordinatorId === null) {
                $this->rejectApproval(
                    'The original request coordinator is not recorded. Leave this request pending for manual review.'
                );
            }

            $vendor = Vendor::query()
                ->where('vendor_id', $reservationRequest->vendor_id)
                ->lockForUpdate()
                ->first();

            if (! $vendor || $vendor->status !== 'Active') {
                $this->rejectApproval('The vendor is no longer active and eligible for reservations.');
            }

            $vendor->setRelation(
                'documents',
                $vendor->documents()->lockForUpdate()->get()
            );
            $missingDocuments = $vendor->missingRequiredDocuments();

            if ($missingDocuments !== []) {
                $this->rejectApproval(
                    'The vendor is not eligible because required documents are missing or unverified: '
                    .implode(', ', $missingDocuments)
                );
            }

            $requestedStalls = DB::table('reservation_request_stall')
                ->where('request_id', $reservationRequest->request_id)
                ->orderBy('stall_id')
                ->lockForUpdate()
                ->get();
            $stallIds = $requestedStalls->pluck('stall_id')
                ->map(fn ($stallId): int => (int) $stallId)
                ->all();

            if ($stallIds === [] || count($stallIds) > 2 || count(array_unique($stallIds)) !== count($stallIds)) {
                $this->rejectApproval('The request must contain one or two distinct stalls.');
            }

            if ($requestedStalls->contains(fn ($row): bool => $row->responsible_staff_id === null)) {
                $this->rejectApproval(
                    'One or more requested stalls have no saved responsible Market Staff member. Leave this request pending for manual review.'
                );
            }

            $responsibleStaffIds = $requestedStalls
                ->pluck('responsible_staff_id')
                ->map(fn ($staffId): int => (int) $staffId)
                ->unique()
                ->sort()
                ->values();
            $staffIdsToLock = $responsibleStaffIds
                ->merge([$coordinatorId])
                ->unique()
                ->sort()
                ->values();
            if ($staffIdsToLock->all() !== $preflightStaffIdsToLock->all()) {
                $this->rejectApproval(
                    'Request responsibilities changed while approval was being prepared. Refresh and retry.'
                );
            }

            if ($staffRecords->count() !== $staffIdsToLock->count()) {
                $this->rejectApproval(
                    'The original coordinator or one or more responsible Market Staff members no longer exist. Leave this request pending for manual review.'
                );
            }

            $responsibleStaff = $staffRecords->only($responsibleStaffIds->all());

            foreach ($responsibleStaff as $staffMember) {
                if (! $staffMember->isEligibleForResponsibilities()) {
                    $this->rejectApproval(
                        'One or more saved responsible Market Staff members are inactive or have not completed account activation. Leave this request pending for manual review.'
                    );
                }
            }

            $originalCoordinator = $staffRecords->get($coordinatorId);
            if ($coordinatorId !== null && ! $originalCoordinator) {
                $this->rejectApproval(
                    'The original request coordinator no longer exists. Leave this request pending for manual review.'
                );
            }

            $availability = app(ReservationAvailability::class);
            $stalls = $availability->lockStalls($stallIds)->keyBy('stall_id');

            if ($stalls->count() !== count($stallIds)) {
                $this->rejectApproval('One or more requested stalls are no longer available.');
            }

            $pivotData = [];
            $totalAmount = 0.0;

            foreach ($requestedStalls as $requestedStall) {
                $stallId = (int) $requestedStall->stall_id;
                $stall = $stalls->get($stallId);
                $responsibleStaffId = (int) $requestedStall->responsible_staff_id;

                if (
                    (int) $stall->staff_id !== $responsibleStaffId
                    || $stall->is_archived
                    || $stall->stall_status === 'Under Maintenance'
                    || $stall->rental_price === null
                    || (float) $stall->rental_price <= 0
                ) {
                    $this->rejectApproval(
                        "Stall {$stall->stall_number} has changed staff assignment or is no longer eligible. Leave this request pending for manual review."
                    );
                }

                $period = $this->validatedStallPeriod($requestedStall, $dates);

                if ($availability->hasConflicts(
                    [$stallId],
                    $period['start_date'],
                    $period['end_date'],
                    exceptRequestId: (int) $reservationRequest->request_id
                )) {
                    $this->rejectApproval(
                        "Stall {$stall->stall_number} has an overlapping reservation or another pending request."
                    );
                }

                $rentalMonths = (new Reservation([
                    'start_date' => $period['start_date'],
                    'end_date' => $period['end_date'],
                ]))->rental_months;
                $monthlyRentalRate = $requestedStall->monthly_rental_rate === null
                    ? null
                    : round((float) $requestedStall->monthly_rental_rate, 2);

                if ($monthlyRentalRate !== null && $monthlyRentalRate <= 0) {
                    $this->rejectApproval(
                        "Stall {$stall->stall_number} has an invalid saved monthly rental rate."
                    );
                }

                $rentalAmount = $monthlyRentalRate === null
                    ? round((float) $requestedStall->rental_amount, 2)
                    : round($monthlyRentalRate * $rentalMonths, 2);
                $totalAmount += $rentalAmount;

                $pivotData[$stallId] = [
                    'responsible_staff_id' => $responsibleStaffId,
                    'start_date' => $period['start_date'],
                    'end_date' => $period['end_date'],
                    'rental_months' => $rentalMonths,
                    'monthly_rental_rate' => $monthlyRentalRate,
                    'rental_amount' => $rentalAmount,
                ];
            }

            $existingVendorStallCount = $availability->countOverlappingVendorStalls(
                (int) $vendor->vendor_id,
                $dates['start_date'],
                $dates['end_date'],
                exceptRequestId: (int) $reservationRequest->request_id
            );

            if ($existingVendorStallCount + count($stallIds) > 2) {
                $this->rejectApproval(
                    'This vendor may have a maximum of two stalls during overlapping rental periods.'
                );
            }

            $parentRentalMonths = (new Reservation([
                'start_date' => $dates['start_date'],
                'end_date' => $dates['end_date'],
            ]))->rental_months;

            $reservation = Reservation::create([
                'vendor_id' => $vendor->vendor_id,
                'staff_id' => $coordinatorId,
                'admin_id' => (int) $administrator->admin_id,
                'reservation_date' => $dates['reservation_date'],
                'start_date' => $dates['start_date'],
                'end_date' => $dates['end_date'],
                'rental_months' => $parentRentalMonths,
                'total_amount' => round($totalAmount, 2),
                'reservation_status' => 'Confirmed',
                'remarks' => $reservationRequest->requested_remarks,
            ]);

            $reservation->stalls()->attach($pivotData);

            app(RentalContractRequirementService::class)
                ->initializeForReservation($reservation, $vendor);

            foreach ($stalls as $stall) {
                $stall->refreshStatus();
            }

            $reservationRequest->forceFill([
                'request_status' => ReservationRequest::STATUS_APPROVED,
                'reviewer_admin_id' => (int) $administrator->admin_id,
                'review_remarks' => $data['review_remarks'] ?? null,
                'reviewed_at' => now(),
                'reservation_id' => $reservation->reservation_id,
            ]);

            $reservationRequest->save();

            $request->attributes->set('audit_actor_type', 'admin');
            AuditLogger::record(
                $request,
                'reservation_request_approved',
                'Reservation Requests',
                "Administrator approved request #{$reservationRequest->request_id} and created confirmed reservation #{$reservation->reservation_id}.",
                $reservationRequest->request_id
            );

            $this->scheduleDecisionNotifications(
                $notifications,
                $reservationRequest,
                $requestSource,
                $vendor,
                $originalCoordinator,
                $stalls->pluck('stall_number')->all(),
                $reservation,
                $responsibleStaff->values(),
            );

            return $reservationRequest;
        }, 3);

        return redirect()
            ->route('admin.reservation-requests.show', $reservationRequest->request_id)
            ->with('success', 'Reservation request approved and confirmed.');
    }

    public function reject(
        Request $request,
        int $requestId,
        PortalNotificationService $notifications
    ): RedirectResponse {
        $data = $request->validate([
            'review_remarks' => ['required', 'string', 'max:1000'],
        ]);
        $remarks = trim($data['review_remarks']);

        if ($remarks === '') {
            throw ValidationException::withMessages([
                'review_remarks' => 'Rejection remarks are required.',
            ]);
        }

        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);

        $reservationRequest = DB::transaction(function () use ($request, $requestId, $remarks, $administrator, $notifications): ReservationRequest {
            $reservationRequest = ReservationRequest::query()
                ->where('request_id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensurePending($reservationRequest);
            $requestStalls = DB::table('reservation_request_stall')
                ->where('request_id', $reservationRequest->request_id)
                ->orderBy('stall_id')
                ->lockForUpdate()
                ->get(['stall_id', 'responsible_staff_id']);
            $stallIds = $requestStalls
                ->pluck('stall_id')
                ->map(fn ($stallId): int => (int) $stallId)
                ->all();
            $stalls = app(ReservationAvailability::class)->lockStalls($stallIds);
            $currentResponsibleStaff = MarketStaff::query()
                ->whereIn(
                    'staff_id',
                    $requestStalls->pluck('responsible_staff_id')
                        ->filter()
                        ->unique()
                        ->values()
                )
                ->eligibleForResponsibilities()
                ->orderBy('staff_id')
                ->get();

            $reservationRequest->forceFill([
                'request_status' => ReservationRequest::STATUS_REJECTED,
                'reviewer_admin_id' => (int) $administrator->admin_id,
                'review_remarks' => $remarks,
                'reviewed_at' => now(),
            ]);

            $reservationRequest->save();

            foreach ($stalls as $stall) {
                $stall->refreshStatus();
            }

            $request->attributes->set('audit_actor_type', 'admin');
            AuditLogger::record(
                $request,
                'reservation_request_rejected',
                'Reservation Requests',
                "Administrator rejected reservation request #{$reservationRequest->request_id}.",
                $reservationRequest->request_id
            );

            $requestSource = $reservationRequest->request_source
                ?: ReservationRequest::SOURCE_STAFF;
            $vendor = Vendor::query()->find($reservationRequest->vendor_id);
            $staff = $requestSource === ReservationRequest::SOURCE_STAFF
                ? MarketStaff::query()->find($reservationRequest->staff_id)
                : null;

            $this->scheduleDecisionNotifications(
                $notifications,
                $reservationRequest,
                $requestSource,
                $vendor,
                $staff,
                $stalls->pluck('stall_number')->all(),
                currentResponsibleStaff: $currentResponsibleStaff,
            );

            return $reservationRequest;
        }, 3);

        return redirect()
            ->route('admin.reservation-requests.show', $reservationRequest->request_id)
            ->with('success', 'Reservation request rejected.');
    }

    private function scheduleDecisionNotifications(
        PortalNotificationService $notifications,
        ReservationRequest $reservationRequest,
        string $requestSource,
        ?Vendor $vendor,
        ?MarketStaff $staff,
        array $stallNumbers,
        ?Reservation $reservation = null,
        ?Collection $currentResponsibleStaff = null
    ): void {
        $requestId = (int) $reservationRequest->request_id;
        $isApproved = $reservation !== null;
        $eventType = $isApproved
            ? 'reservation_request.approved'
            : 'reservation_request.rejected';
        $title = $isApproved
            ? 'Reservation request approved'
            : 'Reservation request rejected';
        $reservationDetails = $this->reservationDetails($reservationRequest, $stallNumbers);
        $reservationId = $reservation?->reservation_id;
        $vendorId = (int) $reservationRequest->vendor_id;
        $reference = $isApproved
            ? "Request #{$requestId} | Reservation #{$reservationId}"
            : "Request #{$requestId} | Vendor #{$vendorId}";
        $remarks = trim((string) $reservationRequest->review_remarks);
        $decisionMessage = $isApproved
            ? "Your reservation request #{$requestId} for vendor #{$vendorId} {$reservationDetails} was approved. Confirmed reservation #{$reservationId} was created. Please visit the Market Admin office to finalize your rental contract and submit your physical requirements. Approval does not mean contract finalization is complete."
            : "Your reservation request #{$requestId} for vendor #{$vendorId} {$reservationDetails} was rejected.";

        if (! $isApproved && $remarks !== '') {
            $decisionMessage .= ' Review remarks: '.$remarks;
        }

        if ($vendor?->status === 'Active' && ($isApproved || $requestSource === ReservationRequest::SOURCE_VENDOR)) {
            $notifications->sendAfterCommit(
                $vendor,
                category: $eventType,
                title: $title,
                message: $decisionMessage,
                relatedRecordType: 'reservation_request',
                relatedRecordId: $requestId,
                destinationRoute: $isApproved
                    ? 'vendor.payments.index'
                    : 'vendor.reservations.show',
                destinationParameters: $isApproved
                    ? []
                    : ['requestId' => $requestId],
                displayReference: $reference,
            );
        }

        $notifiedStaffIds = collect();
        if (
            $requestSource === ReservationRequest::SOURCE_STAFF
            && $staff?->isEligibleForResponsibilities()
        ) {
            $notifications->sendAfterCommit(
                $staff,
                category: $eventType,
                title: $title,
                message: $decisionMessage,
                relatedRecordType: 'reservation_request',
                relatedRecordId: $requestId,
                destinationRoute: 'market-staff.reservations.show',
                destinationParameters: ['requestId' => $requestId],
                displayReference: $reference,
            );
            $notifiedStaffIds->push((int) $staff->staff_id);
        }

        $staffMessage = $isApproved
            ? "Reservation request #{$requestId} for vendor #{$vendorId} {$reservationDetails} was approved and assigned to your Market Staff account. Confirmed reservation #{$reservationId} was created."
            : $decisionMessage;

        foreach ($currentResponsibleStaff ?? collect() as $assignedStaff) {
            if (
                ! $assignedStaff->isEligibleForResponsibilities()
                || $notifiedStaffIds->contains((int) $assignedStaff->staff_id)
            ) {
                continue;
            }

            $notifications->sendAfterCommit(
                $assignedStaff,
                category: $eventType,
                title: $title,
                message: $staffMessage,
                relatedRecordType: 'reservation_request',
                relatedRecordId: $requestId,
                displayReference: $reference,
            );
            $notifiedStaffIds->push((int) $assignedStaff->staff_id);
        }
    }

    private function reservationDetails(
        ReservationRequest $reservationRequest,
        array $stallNumbers
    ): string {
        $stalls = $stallNumbers === []
            ? 'the requested stalls'
            : 'stall(s) '.implode(', ', $stallNumbers);
        $startDate = $reservationRequest->start_date?->toDateString()
            ?? 'the requested date';
        $endDate = $reservationRequest->end_date?->toDateString()
            ?? 'open-ended';

        return "{$stalls} from {$startDate} through {$endDate}";
    }

    private function applySearch(Builder $query, string $search): void
    {
        $terms = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $query->where(function (Builder $matches) use ($search, $terms): void {
            if (ctype_digit($search)) {
                $matches->where('request_id', (int) $search);
            }

            $matches->orWhereHas('vendor', function (Builder $vendorQuery) use ($terms): void {
                foreach ($terms as $term) {
                    $pattern = '%'.$term.'%';
                    $vendorQuery->where(function (Builder $nameQuery) use ($pattern): void {
                        $nameQuery->where('first_name', 'like', $pattern)
                            ->orWhere('middle_name', 'like', $pattern)
                            ->orWhere('last_name', 'like', $pattern)
                            ->orWhere('business_name', 'like', $pattern);
                    });
                }
            });

            $matches->orWhereHas('staff', function (Builder $staffQuery) use ($terms): void {
                foreach ($terms as $term) {
                    $pattern = '%'.$term.'%';
                    $staffQuery->where(function (Builder $nameQuery) use ($pattern): void {
                        $nameQuery->where('first_name', 'like', $pattern)
                            ->orWhere('last_name', 'like', $pattern);
                    });
                }
            });

            $matches->orWhereHas('stalls', function (Builder $stallQuery) use ($search): void {
                $stallQuery->where('stall.stall_number', 'like', '%'.$search.'%');
            });
        });
    }

    private function setEstimatedTotal(ReservationRequest $reservationRequest): void
    {
        $total = $reservationRequest->stalls->sum(
            fn (Stall $stall): float => (float) $stall->pivot->rental_amount
        );

        $reservationRequest->setAttribute('estimated_total', (float) $total);
    }

    private function ensurePending(ReservationRequest $reservationRequest): void
    {
        if (
            $reservationRequest->request_status !== ReservationRequest::STATUS_PENDING
            || $reservationRequest->reservation_id !== null
        ) {
            throw ValidationException::withMessages([
                'request' => 'This request has already been reviewed and cannot be processed again.',
            ]);
        }
    }

    private function validatedRequestDates(ReservationRequest $reservationRequest): array
    {
        $dates = Validator::make([
            'reservation_date' => $reservationRequest->reservation_date?->toDateString(),
            'start_date' => $reservationRequest->start_date?->toDateString(),
            'end_date' => $reservationRequest->end_date?->toDateString(),
        ], [
            'reservation_date' => ['required', 'date', 'before_or_equal:start_date'],
            'start_date' => ['required', 'date', 'after_or_equal:reservation_date'],
            'end_date' => ['required', 'date', 'after:start_date'],
        ], [
            'reservation_date.before_or_equal' => 'The reservation date must be on or before the rental start date.',
            'start_date.after_or_equal' => 'The start date must be on or after the reservation date.',
            'end_date.required' => 'A fixed rental end date is required before this request can be approved.',
            'end_date.after' => 'The end date must be at least twelve (12) calendar months after the start date.',
        ])->validate();

        if (! Reservation::meetsMinimumContractDuration($dates['start_date'], $dates['end_date'])) {
            $this->rejectApproval(
                'All stall rentals require a minimum contract period of twelve (12) months.'
            );
        }

        return $dates;
    }

    private function validatedStallPeriod(object $requestedStall, array $requestDates): array
    {
        $period = [
            'reservation_date' => $requestDates['reservation_date'],
            'start_date' => $requestedStall->start_date ?: $requestDates['start_date'],
            'end_date' => $requestedStall->end_date ?? $requestDates['end_date'],
        ];

        $period = Validator::make($period, [
            'reservation_date' => ['required', 'date', 'before_or_equal:start_date'],
            'start_date' => ['required', 'date', 'after_or_equal:reservation_date'],
            'end_date' => ['required', 'date', 'after:start_date'],
        ])->validate();

        if (! Reservation::meetsMinimumContractDuration($period['start_date'], $period['end_date'])) {
            $this->rejectApproval(
                'Each requested stall must have a rental period of at least twelve (12) calendar months.'
            );
        }

        return $period;
    }

    private function rejectApproval(string $message): never
    {
        throw ValidationException::withMessages([
            'request' => $message,
        ]);
    }
}
