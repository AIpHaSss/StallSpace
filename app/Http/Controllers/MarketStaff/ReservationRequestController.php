<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use App\Models\ReservationRequest;
use App\Models\Stall;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ReservationRequestController extends Controller
{
    public function index(Request $request): View
    {
        $marketStaff = $this->marketStaff($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(ReservationRequest::STATUSES)],
        ]);

        $query = $this->scopeRequestsForStaff(
            ReservationRequest::query(),
            $marketStaff
        )
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $marketStaff->staff_id)
                    ->select(['stall.stall_id', 'stall.stall_number', 'stall.stall_type']),
            ]);

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $searchQuery) use ($search, $marketStaff): void {
                $searchQuery->whereHas('vendor', function (Builder $vendorQuery) use ($search): void {
                    $vendorQuery->where(function (Builder $nameQuery) use ($search): void {
                        $nameQuery->where('first_name', 'like', "%{$search}%")
                            ->orWhere('middle_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('business_name', 'like', "%{$search}%");
                    });
                });

                if (ctype_digit($search)) {
                    $searchQuery->orWhere('request_id', $search);
                }

                $searchQuery->orWhereHas('stallResponsibilities', function (Builder $responsibilityQuery) use (
                    $marketStaff,
                    $search
                ): void {
                    $responsibilityQuery
                        ->where('responsible_staff_id', $marketStaff->staff_id)
                        ->whereHas('stall', function (Builder $stallQuery) use ($search): void {
                            $stallQuery->where('stall.stall_number', 'like', "%{$search}%");
                        });
                });
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('request_status', $filters['status']);
        }

        $reservationRequests = $query
            ->orderByDesc('submitted_at')
            ->orderByDesc('request_id')
            ->paginate(12)
            ->withQueryString();

        $reservationRequests->getCollection()->each(
            fn (ReservationRequest $reservationRequest) => $this->setEstimatedTotal($reservationRequest)
        );

        return view('market-staff.reservations.index', compact(
            'marketStaff',
            'reservationRequests',
            'filters'
        ));
    }

    public function show(Request $request, int $requestId): View
    {
        $marketStaff = $this->marketStaff($request);
        $reservationRequest = $this->scopeRequestsForStaff(
            ReservationRequest::query(),
            $marketStaff
        )
            ->where('request_id', $requestId)
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name,business_type,contact_number,email,address,status',
                'stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $marketStaff->staff_id)
                    ->select([
                        'stall.stall_id',
                        'stall.stall_number',
                        'stall.map_id',
                        'stall.stall_type',
                        'stall.stall_location',
                    ]),
                'reviewer:admin_id,first_name,last_name',
                'reservation:reservation_id,vendor_id,reservation_status,total_amount',
                'reservation.vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'reservation.stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $marketStaff->staff_id)
                    ->select([
                        'stall.stall_id',
                        'stall.stall_number',
                        'stall.map_id',
                        'stall.stall_type',
                        'stall.stall_location',
                    ]),
            ])
            ->firstOrFail();

        $this->setEstimatedTotal($reservationRequest);

        return view('market-staff.reservations.show', compact(
            'marketStaff',
            'reservationRequest'
        ));
    }

    private function setEstimatedTotal(ReservationRequest $reservationRequest): void
    {
        $total = $reservationRequest->stalls->sum(
            fn (Stall $stall): float => (float) $stall->pivot->rental_amount
        );

        $reservationRequest->setAttribute('estimated_total', (float) $total);
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $marketStaff = $request->attributes->get('market_staff');

        abort_unless($marketStaff instanceof MarketStaff, 403);

        return $marketStaff;
    }

    private function scopeRequestsForStaff(
        Builder $query,
        MarketStaff $marketStaff
    ): Builder {
        return $query->whereHas(
            'stallResponsibilities',
            fn (Builder $responsibilities) => $responsibilities
                ->where('responsible_staff_id', $marketStaff->staff_id)
        );
    }
}
