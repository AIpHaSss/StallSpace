<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\Stall;
use App\Services\ReservationAvailability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StallController extends Controller
{
    public function index(Request $request): View
    {
        $marketStaff = $this->marketStaff($request);
        $assignedBlocks = DB::table('market_staff_blocks')
            ->where('staff_id', $marketStaff->staff_id)
            ->orderBy('block_number')
            ->pluck('block_number')
            ->map(fn ($blockNumber): int => (int) $blockNumber);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Stall::STATUSES)],
            'block' => ['nullable', 'integer', Rule::in($assignedBlocks->all())],
        ]);

        $query = $marketStaff->stalls()
            ->where('is_archived', false);

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery->where('stall_number', 'like', "%{$search}%")
                    ->orWhere('stall_location', 'like', "%{$search}%")
                    ->orWhere('map_id', 'like', "%{$search}%");
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('stall_status', $filters['status']);
        }

        if (filled($filters['block'] ?? null)) {
            $blockNumber = (int) $filters['block'];
            $blockPrefixes = array_unique([
                'GF-BLOCK-'.$blockNumber.'-STALL-',
                'GF-BLOCK-'.str_pad((string) $blockNumber, 2, '0', STR_PAD_LEFT).'-STALL-',
            ]);

            $query->where(function (Builder $blockQuery) use ($blockPrefixes): void {
                foreach ($blockPrefixes as $prefix) {
                    $blockQuery->orWhere('map_id', 'like', $prefix.'%');
                }
            });
        }

        $stalls = $query
            ->orderBy('stall_number')
            ->orderBy('stall_id')
            ->paginate(12)
            ->withQueryString();

        $stalls->getCollection()->each(
            fn (Stall $stall) => $stall->setAttribute(
                'block_number',
                $stall->block_number
            )
        );

        return view('market-staff.stalls.index', compact(
            'marketStaff',
            'stalls',
            'filters',
            'assignedBlocks'
        ));
    }

    public function show(
        Request $request,
        int $stallId,
        ReservationAvailability $availability
    ): View {
        $marketStaff = $this->marketStaff($request);
        $stall = $marketStaff->stalls()
            ->where('is_archived', false)
            ->where('stall_id', $stallId)
            ->firstOrFail();

        $staffId = (int) $marketStaff->staff_id;
        $today = now()->toDateString();

        $currentReservations = $stall->reservations()
            ->wherePivot('responsible_staff_id', $staffId)
            ->where('reservation.reservation_status', 'Confirmed')
            ->whereRaw(
                'COALESCE(reservation_stall.start_date, reservation.start_date) <= ?',
                [$today]
            )
            ->whereRaw(
                '(COALESCE(reservation_stall.end_date, reservation.end_date) IS NULL'
                    .' OR COALESCE(reservation_stall.end_date, reservation.end_date) >= ?)',
                [$today]
            )
            ->with([
                'vendor:vendor_id,staff_id,first_name,last_name,business_name,status',
            ])
            ->orderByDesc('reservation.reservation_id')
            ->get();

        $currentVendors = $currentReservations
            ->pluck('vendor')
            ->filter()
            ->unique('vendor_id')
            ->values();

        $reservations = $stall->reservations()
            ->wherePivot('responsible_staff_id', $staffId)
            ->with([
                'vendor:vendor_id,staff_id,first_name,last_name,business_name,status',
            ])
            ->orderByDesc('reservation.reservation_id')
            ->paginate(10)
            ->withQueryString();

        $reservations->getCollection()->each(
            fn (Reservation $reservation) => $this->setStallRentalDates($reservation)
        );

        $stall->setAttribute('block_number', $stall->block_number);

        return view('market-staff.stalls.show', [
            'marketStaff' => $marketStaff,
            'stall' => $stall,
            'currentVendors' => $currentVendors,
            'reservations' => $reservations,
            'hasAllocationConflictToday' => $availability->hasConflicts(
                [(int) $stall->stall_id],
                $today,
                $today
            ),
        ]);
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $marketStaff = $request->attributes->get('market_staff');

        abort_unless($marketStaff instanceof MarketStaff, 403);

        return $marketStaff;
    }

    private function setStallRentalDates(Reservation $reservation): void
    {
        $startDate = $reservation->pivot?->start_date ?: $reservation->start_date?->toDateString();
        $endDate = $reservation->pivot?->end_date ?: $reservation->end_date?->toDateString();

        $reservation->setAttribute(
            'stall_start_date',
            $startDate ? Carbon::parse($startDate) : null
        );
        $reservation->setAttribute(
            'stall_end_date',
            $endDate ? Carbon::parse($endDate) : null
        );
    }
}
