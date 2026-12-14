<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        $mode = $request->input('period') === 'daily' ? 'daily' : 'monthly';
        $date = Carbon::parse($request->input('date', now()->toDateString()));

        if ($mode === 'daily') {
            $from = $date->copy()->startOfDay();
            $to = $date->copy()->endOfDay();
            $label = $date->format('F j, Y');
        } else {
            $from = $date->copy()->startOfMonth();
            $to = $date->copy()->endOfMonth();
            $label = $date->format('F Y');
        }

        $reservations = Reservation::with(['vendor', 'stalls'])
            ->whereBetween('reservation_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('reservation_date')
            ->orderBy('reservation_id')
            ->get();

        return view('admin.reports.index', [
            'mode' => $mode,
            'date' => $date,
            'label' => $label,
            'reservations' => $reservations,

            'confirmed' => $reservations->where('reservation_status', 'Confirmed')->count(),
            'pending' => $reservations->where('reservation_status', 'Pending')->count(),
            'cancelled' => $reservations->where('reservation_status', 'Cancelled')->count(),

            'collected' => Payment::where('payment_status', 'Paid')
                ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
                ->sum('amount'),

            'totalVendors' => Vendor::count(),
            'activeVendors' => Vendor::where('status', 'Active')->count(),
            'pendingVendors' => Vendor::where('status', 'Pending')->count(),
            'inactiveVendors' => Vendor::where('status', 'Inactive')->count(),

            'assignedStalls' => DB::table('reservation_stall')
                ->join('reservation', 'reservation_stall.reservation_id', '=', 'reservation.reservation_id')
                ->join('stall', 'reservation_stall.stall_id', '=', 'stall.stall_id')
                ->where('reservation.reservation_status', 'Confirmed')
                ->where('stall.is_archived', false)
                ->distinct()
                ->count('reservation_stall.stall_id'),

            'vendors' => Vendor::with('currentReservation.stalls')
                ->orderByDesc('vendor_id')
                ->limit(15)
                ->get(),
        ]);
    }
}
