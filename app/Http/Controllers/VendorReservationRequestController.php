<?php

namespace App\Http\Controllers;

use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\Stall;
use App\Models\Vendor;
use App\Models\VendorAccount;
use App\Services\AdminNotificationEmailService;
use App\Services\ReservationAvailability;
use App\Support\AuditLogger;
use App\Support\PortalNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VendorReservationRequestController extends Controller
{
    public function activationRequired(Request $request): View
    {
        $vendor = Vendor::query()
            ->with('account')
            ->findOrFail($request->session()->get('vendor_id'));

        abort_unless(
            $vendor->status === 'Pending'
            && $vendor->canAccessActivatedVendorAccount(),
            404
        );

        return view('vendor.reservations.activation-required', compact('vendor'));
    }

    public function index(Request $request): View
    {
        $vendor = $this->authorizedVendor($request);
        $reservationRequests = ReservationRequest::query()
            ->where('request_source', ReservationRequest::SOURCE_VENDOR)
            ->where('vendor_id', $vendor->vendor_id)
            ->with([
                'stalls:stall_id,stall_number,stall_type',
                'stallResponsibilities.responsibleStaff:staff_id,first_name,last_name,status',
                'reservation:reservation_id,reservation_status,start_date,end_date,total_amount',
            ])
            ->orderByDesc('submitted_at')
            ->orderByDesc('request_id')
            ->paginate(10);

        return view('vendor.reservations.index', compact(
            'vendor',
            'reservationRequests'
        ));
    }

    public function create(Request $request): View
    {
        $vendor = $this->authorizedVendor($request);
        $blockers = $this->submissionBlockers($vendor);
        $stalls = collect();
        $committedStallIds = app(ReservationAvailability::class)
            ->vendorCommittedStallIds((int) $vendor->vendor_id);

        if ($blockers === []) {
            $stalls = $this->availableStalls(
                now()->toDateString(),
                null
            );
        }
        $stallCatalog = $blockers === []
            ? Stall::query()
                ->orderBy('stall_number')
                ->get([
                    'stall_id',
                    'map_id',
                    'stall_number',
                    'stall_type',
                    'stall_location',
                    'stall_status',
                    'rental_price',
                    'is_archived',
                ])
                ->map(fn (Stall $stall): array => [
                    'stall_id' => (int) $stall->stall_id,
                    'map_id' => $stall->map_id,
                    'stall_number' => $stall->stall_number,
                    'stall_type' => $stall->stall_type,
                    'stall_location' => $stall->stall_location,
                    'stall_status' => $stall->is_archived
                        ? 'Archived'
                        : $stall->stall_status,
                    'rental_price' => $stall->rental_price === null
                        ? null
                        : (float) $stall->rental_price,
                    'is_archived' => (bool) $stall->is_archived,
                ])
                ->values()
            : collect();

        return view('vendor.reservations.create', [
            'vendor' => $vendor,
            'blockers' => $blockers,
            'initialStalls' => $stalls,
            'stallCatalog' => $stallCatalog,
            'committedStallIds' => $committedStallIds,
            'minimumDate' => now()->toDateString(),
        ]);
    }

    public function availability(Request $request): JsonResponse
    {
        $vendor = $this->authorizedVendor($request);
        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now()->toDateString()],
            'end_date' => ['required', 'date_format:Y-m-d', 'after:start_date'],
        ]);
        if (! Reservation::meetsMinimumContractDuration($data['start_date'], $data['end_date'])) {
            throw ValidationException::withMessages([
                'end_date' => 'All stall rentals require a minimum contract period of twelve (12) months.',
            ]);
        }

        $blockers = $this->submissionBlockers($vendor);

        if ($blockers !== []) {
            return response()->json([
                'message' => implode(' ', $blockers),
                'stalls' => [],
            ], 422);
        }

        return response()->json([
            'stalls' => $this->availableStalls(
                $data['start_date'],
                $data['end_date']
            )->values(),
        ]);
    }

    public function store(
        Request $request,
        PortalNotificationService $notifications,
        AdminNotificationEmailService $adminEmails
    ): RedirectResponse {
        $vendor = $this->authorizedVendor($request);
        $today = now()->toDateString();
        $data = $request->validate([
            'stall_ids' => ['required', 'array', 'min:1', 'max:2'],
            'stall_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('stall', 'stall_id')->where('is_archived', false),
            ],
            'reservation_date' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.$today,
                'before_or_equal:start_date',
            ],
            'start_date' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.$today,
                'after_or_equal:reservation_date',
            ],
            'end_date' => ['required', 'date_format:Y-m-d', 'after:start_date'],
            'requested_remarks' => ['nullable', 'string', 'max:2000'],
            'terms_accepted' => ['required', 'accepted'],
        ], [
            'reservation_date.after_or_equal' => 'The reservation date cannot be earlier than today.',
            'start_date.after_or_equal' => 'The rental start date must be today or later and cannot be before the reservation date.',
            'reservation_date.before_or_equal' => 'The reservation date must be on or before the rental start date.',
            'end_date.required' => 'A fixed rental end date is required.',
            'end_date.after' => 'The rental end date must be at least twelve (12) calendar months after the rental start date.',
            'stall_ids.max' => 'A request can include no more than two stalls.',
            'terms_accepted.required' => 'You must read and accept the StallSpace rental terms and conditions.',
            'terms_accepted.accepted' => 'You must confirm that you accept the StallSpace rental terms and conditions.',
        ]);

        if (! Reservation::meetsMinimumContractDuration($data['start_date'], $data['end_date'])) {
            throw ValidationException::withMessages([
                'end_date' => 'All stall rentals require a minimum contract period of twelve (12) months. Please select a valid rental start and end date.',
            ]);
        }

        $stallIds = array_map('intval', $data['stall_ids']);
        $preflightStaffIds = Stall::query()
            ->whereIn('stall_id', $stallIds)
            ->orderBy('stall_id')
            ->pluck('staff_id')
            ->filter()
            ->map(fn ($staffId): int => (int) $staffId)
            ->unique()
            ->sort()
            ->values();

        $reservationRequest = DB::transaction(function () use (
            $data,
            $vendor,
            $stallIds,
            $preflightStaffIds
        ): ReservationRequest {
            $lockedStaff = MarketStaff::query()
                ->whereIn('staff_id', $preflightStaffIds)
                ->orderBy('staff_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('staff_id');

            $lockedVendor = Vendor::query()
                ->whereKey($vendor->vendor_id)
                ->lockForUpdate()
                ->firstOrFail();

            $account = VendorAccount::query()
                ->where('vendor_id', $lockedVendor->vendor_id)
                ->lockForUpdate()
                ->first();
            $lockedVendor->setRelation('account', $account);

            if (
                $lockedVendor->status !== 'Active'
                || ! $lockedVendor->canAccessActivatedVendorAccount()
            ) {
                throw ValidationException::withMessages([
                    'vendor' => 'Your account is no longer eligible to submit a reservation request.',
                ]);
            }

            $lockedVendor->setRelation(
                'documents',
                $lockedVendor->documents()->lockForUpdate()->get()
            );
            $missingDocuments = $lockedVendor->missingRequiredDocuments();

            if ($missingDocuments !== []) {
                throw ValidationException::withMessages([
                    'vendor' => 'Required documents must remain verified to request a stall: '
                        .implode(', ', $missingDocuments),
                ]);
            }

            $availability = app(ReservationAvailability::class);
            $selectedStalls = $availability->lockStalls($stallIds);

            if (
                $selectedStalls->count() !== count($stallIds)
                || $selectedStalls->contains(fn (Stall $stall): bool => $stall->is_archived
                    || $stall->stall_status === 'Under Maintenance'
                    || $stall->rental_price === null
                    || (float) $stall->rental_price <= 0)
            ) {
                throw ValidationException::withMessages([
                    'stall_ids' => 'One or more selected stalls are no longer eligible or do not have a valid rental price.',
                ]);
            }

            $responsibleStaffIds = $selectedStalls
                ->pluck('staff_id')
                ->filter()
                ->map(fn ($staffId): int => (int) $staffId)
                ->unique()
                ->sort()
                ->values();
            $responsibleStaff = $lockedStaff->only($responsibleStaffIds->all());

            if (
                $responsibleStaffIds->count() !== $selectedStalls
                    ->pluck('staff_id')
                    ->unique()
                    ->count()
                || $responsibleStaff->count() !== $responsibleStaffIds->count()
                || $responsibleStaffIds->diff($preflightStaffIds)->isNotEmpty()
                || $responsibleStaff->contains(
                    fn (MarketStaff $staff): bool => ! $staff->isEligibleForResponsibilities()
                )
            ) {
                throw ValidationException::withMessages([
                    'stall_ids' => 'Every selected stall must be assigned to an Active Market Staff member who has completed account activation.',
                ]);
            }

            if ($availability->hasConflicts(
                $stallIds,
                $data['start_date'],
                $data['end_date']
            )) {
                throw ValidationException::withMessages([
                    'stall_ids' => 'One or more selected stalls already have an overlapping Pending or Confirmed reservation or Pending request.',
                ]);
            }

            $committedStallIds = $availability->vendorCommittedStallIds(
                (int) $lockedVendor->vendor_id
            );
            $proposedStallIds = array_unique(array_merge($committedStallIds, $stallIds));

            if (count($proposedStallIds) > 2) {
                throw ValidationException::withMessages([
                    'stall_ids' => 'The maximum of two distinct stalls per vendor has been reached across reservation requests and active rentals.',
                ]);
            }

            $firstSelectedStall = $selectedStalls->first(
                fn (Stall $stall): bool => (int) $stall->stall_id === $stallIds[0]
            );

            if (! $firstSelectedStall) {
                throw ValidationException::withMessages([
                    'stall_ids' => 'The first selected stall is no longer available.',
                ]);
            }

            $rentalMonths = (new Reservation([
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
            ]))->rental_months;

            $reservationRequest = ReservationRequest::query()->create([
                'request_source' => ReservationRequest::SOURCE_VENDOR,
                'staff_id' => (int) $firstSelectedStall->staff_id,
                'vendor_id' => $lockedVendor->vendor_id,
                'reservation_date' => $data['reservation_date'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'requested_remarks' => $data['requested_remarks'] ?? null,
                'request_status' => ReservationRequest::STATUS_PENDING,
                'submitted_at' => now(),
            ]);

            $stallPivotData = [];

            foreach ($selectedStalls as $stall) {
                $stallPivotData[$stall->stall_id] = [
                    'responsible_staff_id' => (int) $stall->staff_id,
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'rental_months' => $rentalMonths,
                    'monthly_rental_rate' => round((float) $stall->rental_price, 2),
                    'rental_amount' => round(
                        round((float) $stall->rental_price, 2) * $rentalMonths,
                        2
                    ),
                ];
            }

            $reservationRequest->stalls()->attach($stallPivotData);

            foreach ($selectedStalls as $stall) {
                $stall->refreshStatus();
            }

            return $reservationRequest;
        });

        $reservationRequest->load([
            'stalls:stall_id,stall_number',
        ]);
        $vendorName = trim(implode(' ', array_filter([
            $vendor->first_name,
            $vendor->middle_name,
            $vendor->last_name,
        ])));
        $stallNumbers = $reservationRequest->stalls
            ->pluck('stall_number')
            ->implode(', ');
        $period = $reservationRequest->start_date->toDateString().' through '
            .($reservationRequest->end_date?->toDateString() ?? 'open-ended');

        $notifications->sendToActiveAdministratorsAfterCommit(
            category: 'reservation_request.submitted',
            title: 'New Vendor reservation request',
            message: "{$vendorName} ({$vendor->business_name}) submitted reservation request #{$reservationRequest->request_id} for stall(s) {$stallNumbers}, {$period}; requested reservation date {$reservationRequest->reservation_date->toDateString()}.",
            relatedRecordType: 'reservation_request',
            relatedRecordId: (int) $reservationRequest->request_id,
            destinationRoute: 'admin.reservation-requests.show',
            destinationParameters: ['requestId' => (int) $reservationRequest->request_id],
            displayReference: "Request #{$reservationRequest->request_id} | {$vendor->business_name}",
        );

        AuditLogger::record(
            $request,
            'vendor_reservation_request_submitted',
            'Reservation Requests',
            'Vendor submitted a stall reservation request for Administrator review.',
            $reservationRequest->request_id
        );

        $adminEmails->sendToAdministrators(
            eventType: 'reservation_request.submitted',
            subject: 'New vendor reservation request awaiting review',
            message: "{$vendorName} ({$vendor->business_name}) requested stall(s) {$stallNumbers} "
                ."from {$reservationRequest->start_date->toDateString()} through "
                .($reservationRequest->end_date?->toDateString() ?? 'open-ended').'; '
                .'requested reservation date: '.$reservationRequest->reservation_date->toDateString().'.',
            actionLabel: 'Review reservation requests',
            actionUrl: route('admin.reservation-requests.index'),
        );

        return redirect()
            ->route('vendor.reservations.index')
            ->with('success', 'Your reservation request was submitted for Administrator review.');
    }

    public function show(Request $request, int $requestId): View
    {
        $vendor = $this->authorizedVendor($request);
        $reservationRequest = ReservationRequest::query()
            ->where('request_source', ReservationRequest::SOURCE_VENDOR)
            ->where('vendor_id', $vendor->vendor_id)
            ->where('request_id', $requestId)
            ->with([
                'staff:staff_id,first_name,last_name,status',
                'stalls:stall_id,stall_number,stall_type,stall_location',
                'stallResponsibilities.responsibleStaff:staff_id,first_name,last_name,status',
                'reviewer:admin_id,first_name,last_name',
                'reservation:reservation_id,vendor_id,staff_id,reservation_status,reservation_date,start_date,end_date,rental_months,total_amount',
                'reservation.stalls:stall_id,stall_number,stall_type,stall_location',
            ])
            ->firstOrFail();

        return view('vendor.reservations.show', compact(
            'vendor',
            'reservationRequest'
        ));
    }

    private function authorizedVendor(Request $request): Vendor
    {
        abort_unless(
            $request->session()->get('vendor_auth_method') === 'email',
            403,
            'Reservation requests require an activated email account.'
        );

        $vendor = Vendor::query()
            ->with(['account', 'staff'])
            ->findOrFail($request->session()->get('vendor_id'));

        abort_unless(
            $vendor->canAccessActivatedVendorAccount()
            && $vendor->status === 'Active',
            403,
            'Only Active vendors with an activated email account can access reservation requests.'
        );

        return $vendor;
    }

    private function submissionBlockers(Vendor $vendor): array
    {
        $blockers = [];

        $vendor->loadMissing('documents');
        $missingDocuments = $vendor->missingRequiredDocuments();

        if ($missingDocuments !== []) {
            $blockers[] = 'Admin approval is required for all submitted required documents: '
                .implode(', ', $missingDocuments).'.';
        }

        return $blockers;
    }

    private function availableStalls(
        string $startDate,
        ?string $endDate
    ): Collection {
        $availability = app(ReservationAvailability::class);

        return Stall::query()
            ->where('is_archived', false)
            ->where('stall_status', '!=', 'Under Maintenance')
            ->whereNotNull('rental_price')
            ->where('rental_price', '>', 0)
            ->whereHas('staff', fn ($query) => $query->eligibleForResponsibilities())
            ->orderBy('stall_number')
            ->get([
                'stall_id',
                'map_id',
                'stall_number',
                'stall_type',
                'stall_location',
                'rental_price',
            ])
            ->reject(fn (Stall $stall): bool => $availability->hasConflicts(
                [(int) $stall->stall_id],
                $startDate,
                $endDate
            ))
            ->map(fn (Stall $stall): array => [
                'stall_id' => (int) $stall->stall_id,
                'map_id' => $stall->map_id,
                'stall_number' => $stall->stall_number,
                'stall_type' => $stall->stall_type,
                'stall_location' => $stall->stall_location,
                'rental_price' => (float) $stall->rental_price,
                'availability' => 'Available',
            ])
            ->values();
    }
}
