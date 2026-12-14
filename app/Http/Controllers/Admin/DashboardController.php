<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\InstallmentScheduleItem;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);

        $from = Carbon::parse(
            $request->input('from', now()->startOfMonth()->toDateString())
        )->startOfDay();

        $to = Carbon::parse(
            $request->input('to', now()->endOfMonth()->toDateString())
        )->endOfDay();

        $today = today();
        $next30Days = today()->copy()->addDays(30);

        $period = Reservation::whereBetween('reservation_date', [
            $from->toDateString(),
            $to->toDateString()
        ]);

        $scheduledInstallments = InstallmentScheduleItem::query()
            ->whereHas(
                'schedule.reservation',
                fn ($query) => $query->whereIn(
                    'reservation_status',
                    ['Confirmed', 'Completed']
                )
            );
        $installmentTotals = (clone $scheduledInstallments)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN amount_due > amount_paid THEN amount_due - amount_paid ELSE 0 END), 0) as outstanding, '
                .'COALESCE(SUM(CASE WHEN amount_paid >= amount_due THEN 1 ELSE 0 END), 0) as paid_count, '
                .'COALESCE(SUM(CASE WHEN amount_paid > 0 AND amount_paid < amount_due THEN 1 ELSE 0 END), 0) as partial_count, '
                .'COALESCE(SUM(CASE WHEN amount_paid <= 0 AND amount_due > amount_paid THEN 1 ELSE 0 END), 0) as unpaid_count, '
                .'COALESCE(SUM(CASE WHEN amount_due > amount_paid AND due_date < ? THEN 1 ELSE 0 END), 0) as overdue_count',
                [$today->toDateString()]
            )
            ->first();

        $confirmedReservations = Reservation::where(
            'reservation_status',
            'Confirmed'
        );

        $data = [
            'from' => $from,
            'to' => $to,
            'administratorName' => trim(
                $administrator->first_name.' '.$administrator->last_name
            ),

            // VENDOR STATISTICS
            'totalVendors' => Vendor::count(),
            'activeVendors' => Vendor::where('status', 'Active')->count(),
            'pendingVendors' => Vendor::where('status', 'Pending')->count(),
            'inactiveVendors' => Vendor::where('status', 'Inactive')->count(),

            // STALL STATISTICS
            'assignedStalls' => DB::table('reservation_stall')
                ->join(
                    'reservation',
                    'reservation_stall.reservation_id',
                    '=',
                    'reservation.reservation_id'
                )
                ->join('stall', 'reservation_stall.stall_id', '=', 'stall.stall_id')
                ->where('reservation.reservation_status', 'Confirmed')
                ->where('stall.is_archived', false)
                ->distinct()
                ->count('reservation_stall.stall_id'),

            // RESERVATION STATISTICS
            'pendingReservations' => Reservation::where(
                'reservation_status',
                'Pending'
            )->count(),

            // CONFIRMED RESERVATIONS CURRENTLY WITHIN THEIR RENTAL PERIOD
            'activeReservations' => (clone $confirmedReservations)
                ->whereDate('start_date', '<=', $today)
                ->where(function ($query) use ($today) {
                    $query->whereNull('end_date')
                        ->orWhereDate('end_date', '>=', $today);
                })
                ->count(),

            // CONFIRMED RESERVATIONS ENDING WITHIN THE NEXT 30 DAYS
            'expiringSoonReservations' => (clone $confirmedReservations)
                ->whereDate('end_date', '>', $today)
                ->whereDate('end_date', '<=', $next30Days)
                ->count(),

            // CONFIRMED RESERVATIONS PAST THEIR END DATE
            'awaitingCompletionReservations' => (clone $confirmedReservations)
                ->whereDate('end_date', '<', $today)
                ->count(),

            // RESERVATIONS MANUALLY MARKED AS COMPLETED
            'completedReservations' => Reservation::where(
                'reservation_status',
                'Completed'
            )->count(),

            // EXISTING PERIOD REPORTS
            'periodTotal' => (clone $period)->count(),

            'periodConfirmed' => (clone $period)
                ->where('reservation_status', 'Confirmed')
                ->count(),

            'periodPending' => (clone $period)
                ->where('reservation_status', 'Pending')
                ->count(),

            // Rental payment totals use payment records once; installment balances use schedule items.
            'expectedMonthlyRentalIncome' => (clone $scheduledInstallments)
                ->whereBetween('due_date', [
                    $from->toDateString(),
                    $to->toDateString(),
                ])
                ->sum('amount_due'),
            'collectedRentalPayments' => Payment::query()
                ->whereIn('payment_status', ['Paid', 'Recorded'])
                ->whereBetween('payment_date', [
                    $from->toDateString(),
                    $to->toDateString(),
                ])
                ->sum('amount'),
            'rentalOutstandingBalance' => (float) $installmentTotals->outstanding,
            'paidInstallments' => (int) $installmentTotals->paid_count,
            'partiallyPaidInstallments' => (int) $installmentTotals->partial_count,
            'unpaidInstallments' => (int) $installmentTotals->unpaid_count,
            'overdueInstallments' => (int) $installmentTotals->overdue_count,

            // RECENT RESERVATIONS
            'recent' => (clone $period)
                ->with(['vendor', 'stalls'])
                ->orderByDesc('reservation_id')
                ->limit(5)
                ->get(),
        ];

        return view('admin.dashboard', $data);
    }
}
