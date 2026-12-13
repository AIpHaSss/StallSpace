<?php

namespace App\Services;

use App\Models\InstallmentSchedule;
use App\Models\Reservation;
use InvalidArgumentException;

class RentalInstallmentScheduleService
{
    public function monthlyRentalAmount(Reservation $reservation): float
    {
        $months = (int) $reservation->rental_months;

        if ($months <= 0) {
            return 0;
        }

        $additionalStallIds = $reservation->additionalRentalCharges()
            ->pluck('stall_id')
            ->map(fn ($stallId): int => (int) $stallId)
            ->all();
        $baseStalls = $reservation->stalls
            ->reject(fn ($stall): bool => in_array(
                (int) $stall->stall_id,
                $additionalStallIds,
                true
            ));

        if ($baseStalls->isEmpty()) {
            return round((float) $reservation->total_amount / $months, 2);
        }

        $monthlyAmount = 0.0;

        foreach ($baseStalls as $stall) {
            if ($stall->pivot->monthly_rental_rate !== null) {
                $monthlyAmount += (float) $stall->pivot->monthly_rental_rate;

                continue;
            }

            $stallMonths = (int) $stall->pivot->rental_months;
            $stallAmount = $stall->pivot->rental_amount;

            if ($stallMonths <= 0 || $stallAmount === null) {
                return round((float) $reservation->total_amount / $months, 2);
            }

            $monthlyAmount += (float) $stallAmount / $stallMonths;
        }

        return round($monthlyAmount, 2);
    }

    public function ensureForReservation(Reservation $reservation): InstallmentSchedule
    {
        $schedule = InstallmentSchedule::query()
            ->where('reservation_id', $reservation->reservation_id)
            ->lockForUpdate()
            ->first();

        if ($schedule) {
            if (! $schedule->items()->exists()) {
                $months = $this->rentalMonthsForFixedContract($reservation);

                if ((int) $schedule->number_of_months !== $months) {
                    throw new InvalidArgumentException(
                        'The saved installment schedule duration does not match the fixed rental dates.'
                    );
                }

                $schedule->generateInstallments();
                $this->applyRecordedPayments($reservation, $schedule);
            }

            return $schedule;
        }

        $months = $this->rentalMonthsForFixedContract($reservation);
        $monthlyAmount = $this->monthlyRentalAmount($reservation);
        $totalAmount = round((float) $reservation->total_amount, 2);

        if (
            $monthlyAmount <= 0
            || $totalAmount <= 0
        ) {
            throw new InvalidArgumentException(
                'A valid rental amount is required to create the monthly schedule.'
            );
        }

        if (abs(round($monthlyAmount * $months, 2) - $totalAmount) > 0.01) {
            throw new InvalidArgumentException(
                'The saved monthly rental rates do not match the reservation total. Review the agreed rental amounts before finalizing this contract.'
            );
        }

        $schedule = InstallmentSchedule::create([
            'reservation_id' => $reservation->reservation_id,
            'total_amount' => $totalAmount,
            'number_of_months' => $months,
            'monthly_amount' => $monthlyAmount,
            'first_due_date' => $reservation->start_date,
            'schedule_status' => 'Active',
        ]);
        $schedule->generateInstallments();

        $this->applyRecordedPayments($reservation, $schedule);

        return $schedule;
    }

    private function rentalMonthsForFixedContract(Reservation $reservation): int
    {
        $months = (int) $reservation->rental_months;

        if (! $reservation->start_date || ! $reservation->end_date || $months <= 0) {
            throw new InvalidArgumentException(
                'Valid rental start and end dates are required to create the monthly schedule.'
            );
        }

        return $months;
    }

    private function applyRecordedPayments(
        Reservation $reservation,
        InstallmentSchedule $schedule
    ): void {
        $reservation->payments()
            ->whereIn('payment_status', ['Paid', 'Recorded'])
            ->orderBy('payment_date')
            ->orderBy('payment_id')
            ->get()
            ->each(fn ($payment) => $schedule->applyPayment((float) $payment->amount));
    }
}
