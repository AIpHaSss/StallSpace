<?php

namespace App\Services;

use App\Models\MarketStaff;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationStall;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class RentalPaymentRecordingService
{
    public function __construct(
        private readonly RentalPaymentOutboxWriter $outboxWriter,
        private readonly ReservationAvailability $reservationAvailability
    ) {}

    public function record(
        Reservation $reservation,
        array $data,
        RentalInstallmentScheduleService $installmentSchedules,
        ?int $adminId,
        ?int $processedByStaffId
    ): array {
        if (($adminId === null) === ($processedByStaffId === null)) {
            throw new \InvalidArgumentException(
                'A payment must have exactly one authenticated processor.'
            );
        }

        return DB::transaction(function () use (
            $reservation,
            $data,
            $installmentSchedules,
            $adminId,
            $processedByStaffId
        ): array {
            $processor = null;
            if ($processedByStaffId !== null) {
                $processor = MarketStaff::query()
                    ->whereKey($processedByStaffId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $processor
                    || ! $processor->isEligibleForResponsibilities()
                ) {
                    throw new AuthorizationException;
                }
            }

            $stallIds = $this->reservationAvailability->stallIdsForReservation(
                (int) $reservation->reservation_id
            );
            $lockedStalls = $this->reservationAvailability->lockStalls($stallIds);

            if ($lockedStalls->count() !== count($stallIds)) {
                throw new \Exception(
                    'One or more assigned stalls no longer exist. Refresh and retry.'
                );
            }

            $lockedReservation = Reservation::query()
                ->where('reservation_id', $reservation->reservation_id)
                ->lockForUpdate()
                ->firstOrFail();

            $stallResponsibilities = ReservationStall::query()
                ->where('reservation_id', $lockedReservation->reservation_id)
                ->orderBy('stall_id')
                ->lockForUpdate()
                ->get();
            $currentStallIds = $stallResponsibilities
                ->pluck('stall_id')
                ->map(fn ($stallId): int => (int) $stallId)
                ->unique()
                ->sort()
                ->values()
                ->all();

            if ($currentStallIds !== $stallIds) {
                throw new \Exception(
                    'The reservation stall assignments changed during the payment operation. Refresh and retry.'
                );
            }

            if ($lockedStalls->contains(fn ($stall): bool => (bool) $stall->is_archived)) {
                throw new \Exception(
                    'Payments cannot be recorded for a reservation with an archived stall.'
                );
            }

            if (
                $processedByStaffId !== null
                && ! $stallResponsibilities->contains(
                    fn (ReservationStall $responsibility): bool => (int) $responsibility->responsible_staff_id
                        === $processedByStaffId
                )
            ) {
                throw new AuthorizationException;
            }

            $existingPayment = Payment::query()
                ->where('submission_token', $data['submission_token'])
                ->first();

            if ($existingPayment) {
                if (
                    (int) $existingPayment->reservation_id
                    !== (int) $lockedReservation->reservation_id
                ) {
                    throw new \Exception(
                        'This payment submission token has already been used.'
                    );
                }

                return [
                    'payment' => $existingPayment,
                    'duplicate' => true,
                ];
            }

            if ($lockedReservation->reservation_status === 'Cancelled') {
                throw new \Exception(
                    'Payments cannot be recorded for cancelled reservations.'
                );
            }

            if (! $stallResponsibilities->contains(
                fn (ReservationStall $responsibility): bool => $responsibility->responsible_staff_id !== null
            )) {
                throw new \Exception(
                    'This reservation has no current per-stall responsible Market Staff assignment.'
                );
            }

            $lockedReservation->loadMissing([
                'installmentSchedule',
                'stalls',
            ]);
            $schedule = $lockedReservation->installmentSchedule;

            $paidTotal = (float) $lockedReservation->payments()
                ->whereIn('payment_status', ['Paid', 'Recorded'])
                ->sum('amount');

            $remainingBalance = round(
                (float) $lockedReservation->total_amount - $paidTotal,
                2
            );

            if ($remainingBalance <= 0) {
                throw new \Exception(
                    'This reservation has already been fully paid.'
                );
            }

            if (
                ! $schedule
                && $data['payment_type'] === 'Installment Payment'
                && (
                    $lockedReservation->contract_finalization_status === null
                    || $lockedReservation->contract_finalization_status
                        === Reservation::CONTRACT_FINALIZED
                )
            ) {
                $schedule = $installmentSchedules->ensureForReservation(
                    $lockedReservation
                );
            }

            if ($data['payment_type'] === 'Full Payment') {
                $paymentAmount = $remainingBalance;
            } elseif ($data['payment_type'] === 'Partial Payment') {
                $paymentAmount = round((float) $data['amount'], 2);

                if ($paymentAmount > $remainingBalance) {
                    throw new \Exception(
                        'The partial payment cannot exceed the remaining reservation balance.'
                    );
                }
            } else {
                $monthlyAmount = $schedule
                    ? (float) $schedule->monthly_amount
                    : $installmentSchedules->monthlyRentalAmount(
                        $lockedReservation
                    );
                $nextInstallment = $schedule
                    ? $schedule->items()
                        ->whereColumn('amount_paid', '<', 'amount_due')
                        ->orderBy('installment_number')
                        ->first()
                    : null;
                $installmentBalance = $nextInstallment
                    ? $nextInstallment->outstanding_balance
                    : $monthlyAmount;

                if ($monthlyAmount <= 0 || $installmentBalance <= 0) {
                    throw new \Exception(
                        'A valid outstanding monthly installment is required to record this payment.'
                    );
                }

                $paymentAmount = min($installmentBalance, $remainingBalance);

                if ($paymentAmount <= 0) {
                    throw new \Exception(
                        'The calculated installment amount is invalid.'
                    );
                }
            }

            if (round($paymentAmount, 2) < 0.01) {
                throw new \Exception(
                    'Payment must be at least PHP 0.01.'
                );
            }

            $sections = $lockedReservation->stalls
                ->pluck('stall_type')
                ->filter()
                ->map(fn ($section) => strtoupper(trim($section)))
                ->unique()
                ->sort()
                ->values();

            if ($sections->isEmpty()) {
                throw new \Exception(
                    'Unable to generate a receipt because no stall section was found.'
                );
            }

            $sectionCombination = $sections->implode('-');
            $receiptYear = (int) date('Y', strtotime($data['payment_date']));
            $receiptMonth = (int) date('m', strtotime($data['payment_date']));
            $sectionHash = hash('sha256', $sectionCombination);

            DB::table('payment_receipt_sequence')->insertOrIgnore([
                'section_hash' => $sectionHash,
                'section_combination' => $sectionCombination,
                'receipt_year' => $receiptYear,
                'receipt_month' => $receiptMonth,
                'last_number' => 0,
            ]);

            $sequence = DB::table('payment_receipt_sequence')
                ->where('section_hash', $sectionHash)
                ->where('receipt_year', $receiptYear)
                ->where('receipt_month', $receiptMonth)
                ->lockForUpdate()
                ->first();

            $nextNumber = $sequence->last_number + 1;

            DB::table('payment_receipt_sequence')
                ->where('section_hash', $sectionHash)
                ->where('receipt_year', $receiptYear)
                ->where('receipt_month', $receiptMonth)
                ->update([
                    'last_number' => $nextNumber,
                ]);

            $payment = Payment::create([
                'reservation_id' => $lockedReservation->reservation_id,
                'staff_id' => $lockedReservation->staff_id,
                'admin_id' => $adminId,
                'processed_by_staff_id' => $processedByStaffId,
                'payment_type' => $data['payment_type'],
                'amount' => $paymentAmount,
                'payment_date' => $data['payment_date'],
                'payment_status' => 'Paid',
                'official_receipt_no' => sprintf(
                    '%s-%04d-%02d-%04d',
                    $sectionCombination,
                    $receiptYear,
                    $receiptMonth,
                    $nextNumber
                ),
                'submission_token' => $data['submission_token'],
            ]);

            $allocations = [];

            if ($schedule) {
                $allocations = $schedule->applyPayment($paymentAmount);
            }

            $this->outboxWriter->recordPayment(
                $lockedReservation,
                $payment,
                $allocations
            );

            return [
                'payment' => $payment,
                'duplicate' => false,
                'allocations' => $allocations,
            ];
        }, 3);
    }
}
