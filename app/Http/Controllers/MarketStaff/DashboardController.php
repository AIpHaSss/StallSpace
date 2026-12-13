<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\InstallmentScheduleItem;
use App\Models\MarketStaff;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $marketStaff = $this->marketStaff($request);
        $staffId = (int) $marketStaff->staff_id;

        $vendorStats = $marketStaff->vendors()
            ->selectRaw(
                'COUNT(*) as total, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as active, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending',
                ['Active', 'Pending']
            )
            ->first();

        $stallStats = $marketStaff->stalls()
            ->selectRaw(
                'COUNT(*) as total, '
                .'SUM(CASE WHEN stall_status = ? THEN 1 ELSE 0 END) as available, '
                .'SUM(CASE WHEN stall_status = ? THEN 1 ELSE 0 END) as reserved, '
                .'SUM(CASE WHEN stall_status = ? THEN 1 ELSE 0 END) as occupied',
                ['Available', 'Reserved', 'Occupied']
            )
            ->first();

        $pendingReservations = Reservation::query()
            ->whereHas(
                'stallResponsibilities',
                fn ($responsibilities) => $responsibilities
                    ->where('responsible_staff_id', $staffId)
            )
            ->where('reservation_status', 'Pending')
            ->count();

        $paymentStats = Payment::query()
            ->whereIn('payment_status', ['Paid', 'Recorded'])
            ->whereHas(
                'reservation.stallResponsibilities',
                fn ($responsibilities) => $responsibilities
                    ->where('responsible_staff_id', $staffId)
            )
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(amount), 0) as paid_total')
            ->first();

        $installmentQuery = InstallmentScheduleItem::query()
            ->whereColumn('amount_paid', '<', 'amount_due')
            ->whereHas(
                'schedule.reservation.stallResponsibilities',
                fn ($responsibilities) => $responsibilities
                    ->where('responsible_staff_id', $staffId)
            )
            ->whereHas(
                'schedule.reservation',
                fn ($query) => $query->whereIn(
                    'reservation_status',
                    ['Confirmed', 'Completed']
                )
            );
        $today = today()->toDateString();
        $installmentStats = (clone $installmentQuery)
            ->selectRaw(
                'COALESCE(SUM(amount_due - amount_paid), 0) as outstanding, '
                .'COALESCE(SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END), 0) as overdue, '
                .'COALESCE(SUM(CASE WHEN due_date = ? AND amount_paid = 0 THEN 1 ELSE 0 END), 0) as due, '
                .'COALESCE(SUM(CASE WHEN (due_date IS NULL OR due_date >= ?) AND amount_paid > 0 THEN 1 ELSE 0 END), 0) as partially_paid, '
                .'COALESCE(SUM(CASE WHEN (due_date IS NULL OR due_date > ?) AND amount_paid = 0 THEN 1 ELSE 0 END), 0) as upcoming',
                [$today, $today, $today, $today]
            )
            ->first();

        $installmentItems = (clone $installmentQuery)
            ->with([
                'schedule.reservation.vendor:vendor_id,staff_id,first_name,middle_name,last_name,business_name',
                'schedule.reservation.stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $staffId)
                    ->select(['stall.stall_id', 'stall.stall_number', 'stall.map_id']),
            ])
            ->orderBy('due_date')
            ->orderBy('installment_number')
            ->limit(20)
            ->get();

        $installmentItems->each(fn ($item) => $item->refreshStatus());
        $installmentSummary = [
            'outstanding' => round((float) $installmentStats->outstanding, 2),
            'overdue' => (int) $installmentStats->overdue,
            'due' => (int) $installmentStats->due,
            'partially_paid' => (int) $installmentStats->partially_paid,
            'upcoming' => (int) $installmentStats->upcoming,
        ];

        $recentReservations = Reservation::query()
            ->whereHas(
                'stallResponsibilities',
                fn ($responsibilities) => $responsibilities
                    ->where('responsible_staff_id', $staffId)
            )
            ->with([
                'vendor:vendor_id,first_name,last_name',
                'stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $staffId)
                    ->select(['stall.stall_id', 'stall.stall_number']),
            ])
            ->orderByDesc('reservation_date')
            ->orderByDesc('reservation_id')
            ->limit(5)
            ->get([
                'reservation_id',
                'vendor_id',
                'reservation_date',
                'reservation_status',
            ]);

        $recentActivity = AuditLog::query()
            ->where('actor_type', 'market_staff')
            ->where('actor_id', $staffId)
            ->orderByDesc('created_at')
            ->orderByDesc('audit_id')
            ->limit(5)
            ->get([
                'audit_id',
                'action',
                'module',
                'description',
                'created_at',
            ]);

        $assignedBlocks = DB::table('market_staff_blocks')
            ->where('staff_id', $staffId)
            ->orderBy('block_number')
            ->pluck('block_number');

        return view('market-staff.dashboard', compact(
            'marketStaff',
            'vendorStats',
            'stallStats',
            'pendingReservations',
            'paymentStats',
            'installmentItems',
            'installmentSummary',
            'recentReservations',
            'recentActivity',
            'assignedBlocks'
        ));
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $marketStaff = $request->attributes->get('market_staff');

        abort_unless($marketStaff instanceof MarketStaff, 403);

        return $marketStaff;
    }
}
