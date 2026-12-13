<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use App\Models\Payment;
use App\Models\Reservation;
use App\Services\DelinquencyCaseService;
use App\Services\RentalInstallmentScheduleService;
use App\Services\RentalPaymentNotificationService;
use App\Services\RentalPaymentRecordingService;
use App\Support\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PaymentController extends Controller
{
    private const PAYMENT_STATUSES = ['Paid', 'Recorded'];

    public function index(Request $request): View
    {
        $marketStaff = $this->marketStaff($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::PAYMENT_STATUSES)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $query = $this->scopedPaymentsQuery((int) $marketStaff->staff_id)
            ->with([
                'staff:staff_id,first_name,last_name',
                'admin:admin_id,first_name,last_name',
                'processedByStaff:staff_id,first_name,last_name',
                'reservation:reservation_id,vendor_id,reservation_date,start_date,end_date,total_amount,reservation_status',
                'reservation.vendor:vendor_id,staff_id,first_name,middle_name,last_name,business_name,status',
                'reservation.stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $marketStaff->staff_id)
                    ->select(['stall.stall_id', 'stall.stall_number', 'stall.stall_type']),
            ]);

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $searchQuery) use ($search, $marketStaff): void {
                $searchQuery->where('official_receipt_no', 'like', "%{$search}%")
                    ->orWhereHas('reservation.vendor', function (Builder $vendorQuery) use ($search): void {
                        $vendorQuery->where(function (Builder $nameQuery) use ($search): void {
                            $nameQuery->where('first_name', 'like', "%{$search}%")
                                ->orWhere('middle_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('business_name', 'like', "%{$search}%");
                        });
                    })
                    ->orWhereHas('reservation.stallResponsibilities', function (Builder $responsibilities) use (
                        $search,
                        $marketStaff
                    ): void {
                        $responsibilities
                            ->where('responsible_staff_id', $marketStaff->staff_id)
                            ->whereHas('stall', function (Builder $stallQuery) use ($search): void {
                                $stallQuery->where('stall.stall_number', 'like', "%{$search}%");

                                if (ctype_digit($search)) {
                                    $stallQuery->orWhere('stall.stall_id', (int) $search);
                                }
                            });
                    });

                $reservationId = $this->reservationIdFromReference($search);

                if ($reservationId !== null) {
                    $searchQuery->orWhereHas(
                        'reservation',
                        fn (Builder $reservationQuery) => $reservationQuery
                            ->where('reservation.reservation_id', $reservationId)
                    );
                } elseif (ctype_digit($search)) {
                    $searchQuery->orWhereHas(
                        'reservation',
                        fn (Builder $reservationQuery) => $reservationQuery
                            ->where('reservation.reservation_id', 'like', "%{$search}%")
                    );
                }
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('payment_status', $filters['status']);
        }

        if (filled($filters['date_from'] ?? null)) {
            $query->whereDate('payment_date', '>=', $filters['date_from']);
        }

        if (filled($filters['date_to'] ?? null)) {
            $query->whereDate('payment_date', '<=', $filters['date_to']);
        }

        $payments = $query
            ->orderByDesc('payment_date')
            ->orderByDesc('payment_id')
            ->paginate(15)
            ->withQueryString();

        return view('market-staff.payments.index', compact(
            'marketStaff',
            'payments',
            'filters'
        ));
    }

    public function reservations(Request $request): View
    {
        $marketStaff = $this->marketStaff($request);
        $staffId = (int) $marketStaff->staff_id;

        $reservations = $this->scopedReservationsQuery($staffId)
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $staffId)
                    ->select(['stall.stall_id', 'stall.stall_number', 'stall.stall_type']),
            ])
            ->withSum([
                'payments as qualifying_paid_total' => fn (Builder $payments) => $payments
                    ->whereIn('payment_status', ['Paid', 'Recorded']),
            ], 'amount')
            ->orderByDesc('reservation_date')
            ->orderByDesc('reservation_id')
            ->paginate(15);

        return view('market-staff.payments.reservations', compact(
            'marketStaff',
            'reservations'
        ));
    }

    public function reservation(Request $request, int $reservationId): View
    {
        $marketStaff = $this->marketStaff($request);
        $staffId = (int) $marketStaff->staff_id;

        $reservation = $this->scopedReservationsQuery($staffId)
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name,status',
                'staff:staff_id,first_name,last_name',
                'stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $staffId)
                    ->select([
                        'stall.stall_id',
                        'stall.stall_number',
                        'stall.stall_type',
                        'stall.stall_location',
                        'stall.map_id',
                    ]),
                'payments' => fn ($payments) => $payments
                    ->orderByDesc('payment_date')
                    ->orderByDesc('payment_id'),
                'payments.staff:staff_id,first_name,last_name',
                'payments.admin:admin_id,first_name,last_name',
                'payments.processedByStaff:staff_id,first_name,last_name',
                'installmentSchedule.items',
            ])
            ->where('reservation.reservation_id', $reservationId)
            ->firstOrFail();

        $reservation->installmentSchedule?->items
            ->each(fn ($item) => $item->refreshStatus());

        return view('market-staff.payments.reservation', [
            'marketStaff' => $marketStaff,
            'reservation' => $reservation,
            'paidTotal' => $reservation->paid_total,
            'balance' => $reservation->balance,
        ]);
    }

    public function store(
        Request $request,
        int $reservationId,
        RentalPaymentRecordingService $paymentRecorder,
        RentalInstallmentScheduleService $installmentSchedules,
        RentalPaymentNotificationService $rentalNotifications,
        DelinquencyCaseService $delinquencyCases
    ) {
        $marketStaff = $this->marketStaff($request);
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
            'payment_date' => ['required', 'date'],
            'submission_token' => ['required', 'uuid'],
            'staff_id' => ['prohibited'],
            'admin_id' => ['prohibited'],
            'processed_by_staff_id' => ['prohibited'],
        ]);

        $reservation = $this->scopedReservationsQuery((int) $marketStaff->staff_id)
            ->where('reservation.reservation_id', $reservationId)
            ->firstOrFail();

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
                null,
                (int) $marketStaff->staff_id
            );
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (\Exception $exception) {
            return back()
                ->withInput()
                ->withErrors([
                    'payment' => $exception->getMessage(),
                ]);
        }

        if ($result['duplicate']) {
            return redirect()
                ->route('market-staff.payments.reservation', $reservationId)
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
            ->route('market-staff.payments.reservation', $reservationId)
            ->with(
                'success',
                'Payment recorded successfully. Receipt No: '
                    .$result['payment']->official_receipt_no
            );
    }

    public function show(Request $request, int $paymentId): View
    {
        $marketStaff = $this->marketStaff($request);
        $payment = $this->scopedPaymentsQuery((int) $marketStaff->staff_id)
            ->with([
                'staff:staff_id,first_name,last_name',
                'admin:admin_id,first_name,last_name',
                'processedByStaff:staff_id,first_name,last_name',
                'reservation:reservation_id,vendor_id,reservation_date,start_date,end_date,total_amount,reservation_status',
                'reservation.vendor:vendor_id,staff_id,first_name,middle_name,last_name,business_name,status',
                'reservation.stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $marketStaff->staff_id)
                    ->select([
                        'stall.stall_id',
                        'stall.stall_number',
                        'stall.stall_type',
                        'stall.stall_location',
                        'stall.map_id',
                    ]),
                'reservation.installmentSchedule.items',
            ])
            ->where('payment_id', $paymentId)
            ->firstOrFail();

        $reservation = $payment->reservation;
        $reservation->installmentSchedule?->items
            ->each(fn ($item) => $item->refreshStatus());

        return view('market-staff.payments.show', [
            'marketStaff' => $marketStaff,
            'payment' => $payment,
            'reservation' => $reservation,
            'paidTotal' => $reservation->paid_total,
            'balance' => $reservation->balance,
        ]);
    }

    private function scopedPaymentsQuery(int $staffId): Builder
    {
        return Payment::query()
            ->select([
                'payment_id',
                'reservation_id',
                'staff_id',
                'admin_id',
                'processed_by_staff_id',
                'payment_type',
                'amount',
                'payment_date',
                'payment_status',
                'official_receipt_no',
            ])
            ->whereHas(
                'reservation.stallResponsibilities',
                fn (Builder $responsibilities) => $responsibilities
                    ->where('responsible_staff_id', $staffId)
            );
    }

    private function scopedReservationsQuery(int $staffId): Builder
    {
        return Reservation::query()
            ->whereHas(
                'stallResponsibilities',
                fn (Builder $responsibilities) => $responsibilities
                    ->where('responsible_staff_id', $staffId)
            );
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $marketStaff = $request->attributes->get('market_staff');

        abort_unless($marketStaff instanceof MarketStaff, 403);

        return $marketStaff;
    }

    private function reservationIdFromReference(string $search): ?int
    {
        if (! preg_match('/^RES-(\d+)$/i', $search, $matches)) {
            return null;
        }

        $reservationId = (int) $matches[1] - 1000;

        return $reservationId > 0 ? $reservationId : null;
    }
}
