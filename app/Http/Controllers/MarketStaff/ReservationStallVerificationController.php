<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationStall;
use App\Services\RentalSummaryReviewService;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReservationStallVerificationController extends Controller
{
    public function index(Request $request): View
    {
        $staff = $this->marketStaff($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(ReservationStall::VERIFICATION_STATUSES)],
        ]);

        $query = $this->assignedVerifications($staff)
            ->with([
                'stall',
                'reservation.vendor',
            ]);

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery->whereHas('stall', function (Builder $stallQuery) use ($search): void {
                    $stallQuery->where('stall_number', 'like', "%{$search}%")
                        ->orWhere('map_id', 'like', "%{$search}%");
                })->orWhereHas('reservation.vendor', function (Builder $vendorQuery) use ($search): void {
                    $vendorQuery->where('first_name', 'like', "%{$search}%")
                        ->orWhere('middle_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('business_name', 'like', "%{$search}%");
                });

                if (ctype_digit($search)) {
                    $searchQuery->orWhere('reservation_id', (int) $search);
                }
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('staff_verification_status', $filters['status']);
        }

        $verifications = $query
            ->orderByRaw("CASE staff_verification_status WHEN 'Rejected' THEN 0 WHEN 'Pending' THEN 1 ELSE 2 END")
            ->orderByDesc('reservation_id')
            ->orderBy('stall_id')
            ->paginate(12)
            ->withQueryString();

        return view('market-staff.stall-verifications.index', [
            'marketStaff' => $staff,
            'verifications' => $verifications,
            'filters' => $filters,
        ]);
    }

    public function show(Request $request, int $reservationId, int $stallId): View
    {
        $staff = $this->marketStaff($request);
        $verification = $this->assignedVerifications($staff)
            ->with([
                'stall',
                'responsibleStaff',
                'reservation.vendor',
            ])
            ->where('reservation_id', $reservationId)
            ->where('stall_id', $stallId)
            ->firstOrFail();

        return view('market-staff.stall-verifications.show', [
            'marketStaff' => $staff,
            'verification' => $verification,
            'canVerify' => $this->canVerify($verification),
        ]);
    }

    public function summary(
        Request $request,
        int $reservationId,
        RentalSummaryReviewService $rentalSummaryReview
    ): View {
        $staff = $this->marketStaff($request);
        $stallResponsibilities = $this->assignedVerifications($staff)
            ->where('reservation_id', $reservationId)
            ->with(['stall', 'responsibleStaff'])
            ->orderBy('stall_id')
            ->get();

        abort_if($stallResponsibilities->isEmpty(), 404);

        $assignedStallIds = $stallResponsibilities
            ->pluck('stall_id')
            ->map(fn ($stallId): int => (int) $stallId)
            ->all();
        $reservation = Reservation::query()->findOrFail($reservationId);
        $reservation->load([
            'vendor',
            'stalls' => fn ($query) => $query
                ->wherePivot('responsible_staff_id', $staff->staff_id)
                ->orderBy('stall_number'),
            'payments' => fn ($query) => $query
                ->select([
                    'payment_id',
                    'reservation_id',
                    'staff_id',
                    'admin_id',
                    'processed_by_staff_id',
                    'payment_date',
                    'payment_type',
                    'amount',
                    'payment_status',
                    'official_receipt_no',
                ])
                ->orderBy('payment_date')
                ->orderBy('payment_id'),
            'payments.staff:staff_id,first_name,last_name',
            'payments.admin:admin_id,first_name,last_name',
            'payments.processedByStaff:staff_id,first_name,last_name',
            'installmentSchedule.items',
            'additionalRentalCharges' => fn ($query) => $query
                ->whereIn('stall_id', $assignedStallIds),
            'additionalRentalCharges.stall',
            'additionalRentalCharges.payments.admin',
        ]);

        $additionalCharges = $reservation->additionalRentalCharges;
        $additionalStallIds = $additionalCharges
            ->pluck('stall_id')
            ->map(fn ($stallId): int => (int) $stallId);
        $baseStalls = $reservation->stalls
            ->reject(fn ($stall): bool => $additionalStallIds->contains(
                (int) $stall->stall_id
            ))
            ->sortBy('stall_number')
            ->values();

        return view('market-staff.stall-verifications.rental-summary', [
            'marketStaff' => $staff,
            'reservation' => $reservation,
            'baseStalls' => $baseStalls,
            'stallResponsibilities' => $stallResponsibilities,
            'additionalCharges' => $additionalCharges,
            'staffPortal' => true,
            'rentalSummaryReview' => $rentalSummaryReview
                ->state($reservation, (int) $staff->staff_id),
        ]);
    }

    public function endorseSummary(
        Request $request,
        int $reservationId,
        RentalSummaryReviewService $rentalSummaryReview
    ): RedirectResponse {
        $staff = $this->marketStaff($request);
        $data = $request->validate([
            'remarks' => ['required', 'string', 'max:2000'],
        ]);

        $reservation = Reservation::query()->findOrFail($reservationId);
        $rentalSummaryReview->endorse(
            $request,
            $reservation,
            $staff,
            $data['remarks']
        );

        return redirect()
            ->route('market-staff.stall-verifications.summary', $reservationId)
            ->with('success', 'Your assigned stall details have been endorsed.');
    }

    public function update(
        Request $request,
        int $reservationId,
        int $stallId
    ): RedirectResponse {
        $staff = $this->marketStaff($request);
        $data = $request->validate([
            'status' => [
                'required',
                Rule::in(ReservationStall::SUBMITTABLE_VERIFICATION_STATUSES),
            ],
            'remarks' => [
                'nullable',
                'string',
                'max:2000',
                'required_if:status,'.ReservationStall::VERIFICATION_REJECTED,
            ],
        ]);
        $remarks = trim((string) ($data['remarks'] ?? ''));

        if (
            $data['status'] === ReservationStall::VERIFICATION_REJECTED
            && $remarks === ''
        ) {
            throw ValidationException::withMessages([
                'remarks' => 'Remarks are required when rejecting a stall verification.',
            ]);
        }

        DB::transaction(function () use ($request, $staff, $reservationId, $stallId, $data, $remarks): void {
            $reservation = Reservation::query()
                ->whereKey($reservationId)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $reservation->reservation_status !== 'Confirmed'
                || $reservation->contract_finalization_status === null
                || $reservation->contract_finalization_status === Reservation::CONTRACT_FINALIZED
            ) {
                throw ValidationException::withMessages([
                    'verification' => 'Only confirmed reservations in contract finalization can be verified.',
                ]);
            }

            $verification = ReservationStall::query()
                ->where('reservation_id', $reservationId)
                ->where('stall_id', $stallId)
                ->where('responsible_staff_id', $staff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($verification->isVerified()) {
                throw ValidationException::withMessages([
                    'verification' => 'This stall has already been verified.',
                ]);
            }

            $previousStatus = $verification->staff_verification_status
                ?: ReservationStall::VERIFICATION_PENDING;
            $previousRemarks = trim((string) $verification->staff_verification_remarks);
            $newStatus = $data['status'];
            $newRemarks = $remarks !== '' ? $remarks : null;

            DB::table('reservation_stall')
                ->where('reservation_id', $reservationId)
                ->where('stall_id', $stallId)
                ->where('responsible_staff_id', $staff->staff_id)
                ->update([
                    'staff_verification_status' => $newStatus,
                    'staff_verified_by_id' => $staff->staff_id,
                    'staff_verified_by_name' => $staff->full_name,
                    'staff_verified_at' => now(),
                    'staff_verification_remarks' => $newRemarks,
                ]);

            $request->attributes->set('audit_actor_type', 'market_staff');
            AuditLogger::record(
                $request,
                'reservation_stall_verification_updated',
                'Rental Stall Verification',
                "Reservation #{$reservationId}, stall #{$stallId}: status changed from "
                    ."{$previousStatus} to {$newStatus}. Previous remarks: "
                    .($previousRemarks !== '' ? $previousRemarks : 'None')
                    .'. New remarks: '.($newRemarks ?? 'None').'.',
                $reservationId
            );
        });

        return redirect()
            ->route('market-staff.stall-verifications.show', [$reservationId, $stallId])
            ->with('success', $data['status'] === ReservationStall::VERIFICATION_REJECTED
                ? 'Stall verification was rejected and the reason was recorded.'
                : 'Stall verification was submitted successfully.');
    }

    private function assignedVerifications(MarketStaff $staff): Builder
    {
        return ReservationStall::query()
            ->where('responsible_staff_id', $staff->staff_id)
            ->whereHas('reservation', function (Builder $reservationQuery): void {
                $reservationQuery
                    ->where('reservation_status', 'Confirmed')
                    ->whereNotNull('contract_finalization_status');
            });
    }

    private function canVerify(ReservationStall $verification): bool
    {
        return $verification->reservation?->reservation_status === 'Confirmed'
            && $verification->reservation?->contract_finalization_status !== null
            && $verification->reservation?->contract_finalization_status !== Reservation::CONTRACT_FINALIZED
            && ! $verification->isVerified();
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $staff = $request->attributes->get('market_staff');
        abort_unless($staff instanceof MarketStaff, 403);

        return $staff;
    }
}
