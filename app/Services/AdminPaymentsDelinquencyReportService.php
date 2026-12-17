<?php

namespace App\Services;

use App\Models\AdditionalRentalChargePayment;
use App\Models\DelinquencyCase;
use App\Models\InstallmentScheduleItem;
use App\Models\MarketStaff;
use App\Models\Payment;
use App\Models\RentalNotificationDelivery;
use App\Models\Reservation;
use App\Models\Vendor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class AdminPaymentsDelinquencyReportService
{
    public const COLLECTION_STATUSES = ['Paid', 'Recorded'];

    public function summary(
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $filters = []
    ): array {
        $collectedQuery = $this->paymentQuery($filters, $from, $to)
            ->whereIn('payment_status', self::COLLECTION_STATUSES);

        $collection = (clone $collectedQuery)
            ->selectRaw(
                'COALESCE(SUM(amount), 0) as collected, '
                .'COUNT(*) as transaction_count, '
                .'COALESCE(SUM(CASE WHEN payment_type = ? THEN 1 ELSE 0 END), 0) as full_count, '
                .'COALESCE(SUM(CASE WHEN payment_type = ? THEN 1 ELSE 0 END), 0) as partial_count',
                ['Full Payment', 'Partial Payment']
            )
            ->first();

        $additional = null;
        if (Schema::hasTable('additional_rental_charge_payments')) {
            $additional = AdditionalRentalChargePayment::query()
                ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
                ->selectRaw(
                    'COALESCE(SUM(amount), 0) as collected, COUNT(*) as transaction_count'
                )
                ->first();
        }

        $outstandingInstallments = InstallmentScheduleItem::query()
            ->whereColumn('amount_paid', '<', 'amount_due')
            ->selectRaw(
                'COALESCE(SUM(amount_due - amount_paid), 0) as outstanding'
            )
            ->value('outstanding');

        $outstandingReservations = Reservation::query()
            ->whereIn('reservation_status', ['Confirmed', 'Completed'])
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN total_amount > 0 THEN total_amount ELSE 0 END), 0) as total'
            )
            ->value('total');

        $reservationPaid = Payment::query()
            ->whereIn('payment_status', self::COLLECTION_STATUSES)
            ->selectRaw('COALESCE(SUM(amount), 0) as paid')
            ->value('paid');

        $openDelinquencies = Schema::hasTable('delinquency_cases')
            ? DelinquencyCase::query()->where('case_status', '!=', 'Resolved')
            : null;
        $resolvedDelinquencies = Schema::hasTable('delinquency_cases')
            ? DelinquencyCase::query()->where('case_status', 'Resolved')
            : null;

        $statusCounts = InstallmentScheduleItem::query()
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN installment_status = ? THEN 1 ELSE 0 END), 0) as upcoming, '
                .'COALESCE(SUM(CASE WHEN installment_status = ? THEN 1 ELSE 0 END), 0) as due, '
                .'COALESCE(SUM(CASE WHEN installment_status = ? THEN 1 ELSE 0 END), 0) as partial, '
                .'COALESCE(SUM(CASE WHEN installment_status = ? THEN 1 ELSE 0 END), 0) as paid, '
                .'COALESCE(SUM(CASE WHEN installment_status = ? THEN 1 ELSE 0 END), 0) as overdue',
                ['Upcoming', 'Due', 'Partially Paid', 'Paid', 'Overdue']
            )
            ->first();

        $installmentTotals = InstallmentScheduleItem::query()
            ->selectRaw(
                'COUNT(*) as total, '
                .'COALESCE(SUM(amount_due), 0) as scheduled, '
                .'COALESCE(SUM(amount_paid), 0) as collected, '
                .'COALESCE(SUM(CASE WHEN amount_due > amount_paid '
                .'THEN amount_due - amount_paid ELSE 0 END), 0) as outstanding'
            )
            ->first();

        $pendingCount = Payment::query()
            ->whereNotIn('payment_status', self::COLLECTION_STATUSES)
            ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
            ->count();

        return [
            'metrics' => [
                'recorded_collections' => (float) ($collection->collected ?? 0),
                'full_payments' => (int) ($collection->full_count ?? 0),
                'partial_payments' => (int) ($collection->partial_count ?? 0),
                'payment_transactions' => (int) ($collection->transaction_count ?? 0),
                'outstanding_rental_balances' => max(
                    0,
                    round((float) $outstandingReservations - (float) $reservationPaid, 2)
                ),
                'outstanding_installments' => (float) $outstandingInstallments,
                'payments_awaiting_recording' => $pendingCount,
                'additional_charge_collections' => (float) ($additional->collected ?? 0),
                'additional_charge_transactions' => (int) ($additional->transaction_count ?? 0),
                'delinquency_cases' => Schema::hasTable('delinquency_cases')
                    ? DelinquencyCase::query()->count()
                    : 0,
                'active_delinquency_cases' => $openDelinquencies ? (clone $openDelinquencies)->count() : 0,
                'resolved_delinquency_cases' => $resolvedDelinquencies ? (clone $resolvedDelinquencies)->count() : 0,
                'delinquency_outstanding' => Schema::hasTable('delinquency_cases')
                    ? (float) DelinquencyCase::query()
                        ->where('case_status', '!=', 'Resolved')
                        ->selectRaw('COALESCE(SUM(current_outstanding_balance), 0) as total')
                        ->value('total')
                    : 0.0,
                'scheduled_installments' => (int) ($installmentTotals->total ?? 0),
                'scheduled_amount' => (float) ($installmentTotals->scheduled ?? 0),
                'scheduled_collected' => (float) ($installmentTotals->collected ?? 0),
                'scheduled_outstanding' => (float) ($installmentTotals->outstanding ?? 0),
            ],
            'installment_statuses' => [
                'Upcoming' => (int) ($statusCounts->upcoming ?? 0),
                'Due' => (int) ($statusCounts->due ?? 0),
                'Partially Paid' => (int) ($statusCounts->partial ?? 0),
                'Paid' => (int) ($statusCounts->paid ?? 0),
                'Overdue' => (int) ($statusCounts->overdue ?? 0),
            ],
            'staff' => Schema::hasTable('market_staff')
                ? MarketStaff::query()
                    ->select(['staff_id', 'first_name', 'last_name'])
                    ->orderBy('first_name')
                    ->orderBy('last_name')
                    ->get()
                : collect(),
            'vendors' => Vendor::query()
                ->select(['vendor_id', 'first_name', 'middle_name', 'last_name', 'business_name'])
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(),
            'payment_methods_supported' => false,
            'recording_status_supported' => false,
        ];
    }

    public function paymentDirectoryQuery(
        array $filters,
        CarbonImmutable $from,
        CarbonImmutable $to
    ): Builder {
        $query = $this->paymentQuery($filters, $from, $to)
            ->with([
                'reservation:reservation_id,vendor_id,reservation_status',
                'reservation.vendor:vendor_id,first_name,middle_name,last_name,business_name',
            ]);
        if (Schema::hasColumn('payment', 'processed_by_staff_id')) {
            $query->with('processedByStaff:staff_id,first_name,last_name');
        }
        if (Schema::hasColumn('payment', 'admin_id')) {
            $query->with('admin:admin_id,first_name,last_name');
        }

        $sort = $filters['sort'] ?? 'payment_date';
        $direction = $filters['direction'] ?? 'desc';
        $allowed = [
            'payment_date',
            'payment_id',
            'amount',
            'payment_status',
            'payment_type',
        ];
        if (! in_array($sort, $allowed, true)) {
            $sort = 'payment_date';
        }

        return $query
            ->orderBy($sort, $direction)
            ->when($sort !== 'payment_id', fn (Builder $builder) =>
                $builder->orderByDesc('payment_id')
            );
    }

    public function installmentQuery(): Builder
    {
        return InstallmentScheduleItem::query()
            ->with([
                'schedule.reservation.vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'schedule.reservation:reservation_id,vendor_id,reservation_status,contract_finalization_status',
                'delinquencyCase:case_id,installment_id,case_status,current_outstanding_balance',
            ])
            ->orderBy('due_date')
            ->orderBy('installment_id');
    }

    public function delinquencyQuery(array $filters = []): Builder
    {
        if (! Schema::hasTable('delinquency_cases')) {
            return Payment::query()->whereRaw('1 = 0');
        }
        $query = DelinquencyCase::query()->with([
            'vendor:vendor_id,first_name,middle_name,last_name,business_name',
            'reservation:reservation_id,reservation_status,contract_finalization_status',
            'assignedAdministrator:admin_id,first_name,last_name',
            'installment:installment_id,due_date,amount_due,amount_paid,installment_status',
        ]);

        if (filled($filters['delinquency_status'] ?? null)) {
            $query->where('case_status', $filters['delinquency_status']);
        }

        return $query->orderByDesc('case_id');
    }

    public function reminderQuery(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        if (! Schema::hasTable('rental_notification_deliveries')) {
            return Payment::query()->whereRaw('1 = 0');
        }
        return RentalNotificationDelivery::query()
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'installment:installment_id,due_date',
                'payment:payment_id,reservation_id,official_receipt_no',
            ])
            ->where(function (Builder $query) use ($from, $to): void {
                $query
                    ->whereBetween('in_system_sent_at', [$from, $to])
                    ->orWhereBetween('email_last_attempt_at', [$from, $to])
                    ->orWhereBetween('email_sent_at', [$from, $to]);
            })
            ->orderByDesc('email_last_attempt_at')
            ->orderByDesc('in_system_sent_at');
    }

    public function staffAccountability(
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $filters = []
    ): array {
        if (! Schema::hasColumn('payment', 'processed_by_staff_id')) {
            return [
                'staff' => collect(),
                'unattributed' => [
                    'transactions' => Payment::query()
                        ->whereIn('payment_status', self::COLLECTION_STATUSES)
                        ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
                        ->count(),
                    'collected' => (float) Payment::query()
                        ->whereIn('payment_status', self::COLLECTION_STATUSES)
                        ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
                        ->sum('amount'),
                ],
            ];
        }
        $rows = Payment::query()
            ->whereIn('payment_status', self::COLLECTION_STATUSES)
            ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('processed_by_staff_id')
            ->selectRaw(
                'processed_by_staff_id, COUNT(*) as transaction_count, '
                .'COALESCE(SUM(amount), 0) as collected, '
                .'COALESCE(SUM(CASE WHEN payment_type = ? THEN 1 ELSE 0 END), 0) as full_count, '
                .'COALESCE(SUM(CASE WHEN payment_type = ? THEN 1 ELSE 0 END), 0) as partial_count',
                ['Full Payment', 'Partial Payment']
            )
            ->groupBy('processed_by_staff_id')
            ->get()
            ->keyBy('processed_by_staff_id');

        $staff = MarketStaff::query()
            ->whereIn('staff_id', $rows->keys())
            ->get()
            ->map(function (MarketStaff $member) use ($rows): array {
                $row = $rows->get($member->staff_id);

                return [
                    'staff_id' => (int) $member->staff_id,
                    'name' => $member->full_name,
                    'transactions' => (int) ($row->transaction_count ?? 0),
                    'collected' => (float) ($row->collected ?? 0),
                    'full_payments' => (int) ($row->full_count ?? 0),
                    'partial_payments' => (int) ($row->partial_count ?? 0),
                ];
            })
            ->sortBy('name')
            ->values();

        $unattributed = Payment::query()
            ->whereIn('payment_status', self::COLLECTION_STATUSES)
            ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
            ->whereNull('processed_by_staff_id')
            ->selectRaw(
                'COUNT(*) as transaction_count, COALESCE(SUM(amount), 0) as collected'
            )
            ->first();

        return [
            'staff' => $staff,
            'unattributed' => [
                'transactions' => (int) ($unattributed->transaction_count ?? 0),
                'collected' => (float) ($unattributed->collected ?? 0),
            ],
        ];
    }

    private function paymentQuery(
        array $filters,
        CarbonImmutable $from,
        CarbonImmutable $to
    ): Builder {
        $query = Payment::query()
            ->whereBetween('payment_date', [
                $from->toDateString(),
                $to->toDateString(),
            ]);

        if (filled($filters['payment_status'] ?? null)) {
            $query->where('payment_status', $filters['payment_status']);
        }
        if (filled($filters['payment_type'] ?? null)) {
            $query->where('payment_type', $filters['payment_type']);
        }
        if (
            filled($filters['staff_id'] ?? null)
            && Schema::hasColumn('payment', 'processed_by_staff_id')
        ) {
            $query->where('processed_by_staff_id', (int) $filters['staff_id']);
        }
        if (filled($filters['vendor_id'] ?? null)) {
            $query->whereHas(
                'reservation',
                fn (Builder $reservation) => $reservation
                    ->where('vendor_id', (int) $filters['vendor_id'])
            );
        }
        if (filled($filters['reservation_reference'] ?? null)) {
            $reference = trim((string) $filters['reservation_reference']);
            if (preg_match('/^RES-(\d+)$/i', $reference, $matches)) {
                $query->where('reservation_id', (int) $matches[1] - 1000);
            } elseif (ctype_digit($reference)) {
                $query->where('reservation_id', (int) $reference);
            }
        }
        if (filled($filters['search'] ?? null)) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery
                    ->where('official_receipt_no', 'like', $search)
                    ->orWhereHas('reservation.vendor', function (Builder $vendor) use ($search): void {
                        $vendor
                            ->where('first_name', 'like', $search)
                            ->orWhere('last_name', 'like', $search)
                            ->orWhere('business_name', 'like', $search);
                    });
            });
        }

        return $query;
    }
}
