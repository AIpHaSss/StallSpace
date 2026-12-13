<?php

namespace App\Services;

use App\Models\Administrator;
use App\Models\DelinquencyCase;
use App\Models\InstallmentScheduleItem;
use App\Models\Payment;
use App\Models\Reservation;
use App\Support\AuditLogger;
use App\Support\PortalNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DelinquencyCaseService
{
    private const GRACE_PERIOD_DAYS = 7;

    public function __construct(
        private readonly RentalPaymentNotificationService $rentalNotifications,
        private readonly PortalNotificationService $portalNotifications,
    ) {}

    public function processExpiredGracePeriods(): array
    {
        $stats = [
            'evaluated' => 0,
            'cases_created' => 0,
            'admin_notifications' => 0,
            'vendor_notifications' => 0,
            'failures' => 0,
        ];
        $today = today();
        $lastGraceDate = $today->copy()->subDays(self::GRACE_PERIOD_DAYS);

        InstallmentScheduleItem::query()
            ->whereColumn('amount_paid', '<', 'amount_due')
            ->whereDate('due_date', '<', $lastGraceDate->toDateString())
            ->whereHas('schedule.reservation', function ($query): void {
                $query->where(
                    'contract_finalization_status',
                    Reservation::CONTRACT_FINALIZED
                )->whereIn('reservation_status', ['Confirmed', 'Completed']);
            })
            ->orderBy('installment_id')
            ->chunkById(100, function ($items) use ($today, &$stats): void {
                foreach ($items as $item) {
                    $stats['evaluated']++;

                    try {
                        [$case, $created] = $this->createCaseIfEligible(
                            (int) $item->installment_id,
                            $today
                        );

                        if ($created) {
                            $stats['cases_created']++;
                            AuditLogger::recordSystem(
                                'delinquency_case_created',
                                'Rental Delinquency',
                                "Created {$case->code} for installment #{$case->installment_id}; "
                                    .'the grace period expired with PHP '
                                    .number_format((float) $case->outstanding_balance_at_creation, 2)
                                    .' outstanding; assigned Admin ID: '
                                    .($case->assigned_admin_id ?? 'unassigned').'.',
                                $case->case_id
                            );
                        }
                    } catch (\Throwable $exception) {
                        $stats['failures']++;
                        report($exception);
                    }
                }
            }, 'installment_id');

        DelinquencyCase::query()
            ->where('case_status', '!=', 'Resolved')
            ->orderBy('case_id')
            ->chunkById(100, function ($cases) use (&$stats): void {
                foreach ($cases as $case) {
                    try {
                        $case = $this->refreshCurrentBalance($case);
                        if ($case->current_outstanding_balance > 0) {
                            $deliveryStats = $this->rentalNotifications
                                ->notifyDelinquencyCase($case);
                            $stats['vendor_notifications'] += $deliveryStats['in_system_sent']
                                + $deliveryStats['emails_sent'];
                            $stats['failures'] += $deliveryStats['failures'];
                        }

                        if ($this->notifyAssignedAdministrator($case)) {
                            $stats['admin_notifications']++;
                        }
                    } catch (\Throwable $exception) {
                        $stats['failures']++;
                        report($exception);
                    }
                }
            }, 'case_id');

        return $stats;
    }

    public function recordPaymentUpdatesAfterCommit(
        array $allocations,
        Payment $payment,
        Request $request
    ): void {
        DB::afterCommit(function () use ($allocations, $payment, $request): void {
            foreach ($allocations as $allocation) {
                $installmentId = (int) ($allocation['installment_id'] ?? 0);

                if ($installmentId <= 0) {
                    continue;
                }

                try {
                    $change = DB::transaction(function () use ($installmentId): ?array {
                        $case = DelinquencyCase::query()
                            ->where('installment_id', $installmentId)
                            ->lockForUpdate()
                            ->first();

                        if (! $case) {
                            return null;
                        }

                        $item = InstallmentScheduleItem::query()
                            ->whereKey($installmentId)
                            ->lockForUpdate()
                            ->firstOrFail();
                        $previousBalance = (float) $case->current_outstanding_balance;
                        $currentBalance = $item->outstanding_balance;
                        $previousStatus = $case->case_status;
                        $resolveByPayment = $currentBalance <= 0
                            && $previousStatus !== 'Resolved';

                        if (
                            round($previousBalance, 2) === round($currentBalance, 2)
                            && ! $resolveByPayment
                        ) {
                            return null;
                        }

                        $case->current_outstanding_balance = $currentBalance;
                        if ($resolveByPayment) {
                            $case->case_status = 'Resolved';
                            $case->resolved_at = now();
                        }
                        $case->save();

                        return [
                            'case' => $case,
                            'previous_balance' => $previousBalance,
                            'current_balance' => $currentBalance,
                            'resolved_by_payment' => $resolveByPayment,
                        ];
                    });

                    if ($change) {
                        AuditLogger::record(
                            $request,
                            'delinquency_payment_update',
                            'Rental Delinquency',
                            "Payment #{$payment->payment_id} changed {$change['case']->code} "
                                .'outstanding balance from PHP '
                                .number_format($change['previous_balance'], 2)
                                .' to PHP '.number_format($change['current_balance'], 2)
                                .($change['resolved_by_payment']
                                    ? '; the full balance was settled and the case was resolved.'
                                    : '.'),
                            $change['case']->case_id
                        );

                        if ($change['resolved_by_payment']) {
                            AuditLogger::record(
                                $request,
                                'delinquency_resolved_by_payment',
                                'Rental Delinquency',
                                "Resolved {$change['case']->code} after payment #{$payment->payment_id} "
                                    .'settled the full installment balance.',
                                $change['case']->case_id
                            );
                        }
                    }
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    private function createCaseIfEligible(int $installmentId, \DateTimeInterface $today): array
    {
        return DB::transaction(function () use ($installmentId, $today): array {
            $initialItem = InstallmentScheduleItem::query()
                ->whereKey($installmentId)
                ->firstOrFail();
            $reservationId = (int) $initialItem->schedule()->value('reservation_id');
            $reservation = Reservation::query()
                ->whereKey($reservationId)
                ->lockForUpdate()
                ->firstOrFail();
            $item = InstallmentScheduleItem::query()
                ->whereKey($installmentId)
                ->lockForUpdate()
                ->firstOrFail();
            $existingCase = DelinquencyCase::query()
                ->where('installment_id', $installmentId)
                ->first();

            if ($existingCase) {
                return [$existingCase, false];
            }

            $graceExpiresOn = $item->due_date?->copy()->addDays(self::GRACE_PERIOD_DAYS);

            if (
                ! $graceExpiresOn
                || ! $graceExpiresOn->lt($today)
                || $item->outstanding_balance <= 0
                || $reservation->contract_finalization_status !== Reservation::CONTRACT_FINALIZED
                || ! in_array($reservation->reservation_status, ['Confirmed', 'Completed'], true)
            ) {
                return [null, false];
            }

            $assignedAdministrator = $this->assignedAdministratorFor($reservation);
            $case = DelinquencyCase::query()->create([
                'vendor_id' => $reservation->vendor_id,
                'reservation_id' => $reservation->reservation_id,
                'installment_id' => $item->installment_id,
                'original_due_date' => $item->due_date->toDateString(),
                'grace_period_expires_on' => $graceExpiresOn->toDateString(),
                'outstanding_balance_at_creation' => $item->outstanding_balance,
                'current_outstanding_balance' => $item->outstanding_balance,
                'case_status' => 'Open',
                'assigned_admin_id' => $assignedAdministrator?->admin_id,
            ]);

            return [$case, true];
        });
    }

    private function refreshCurrentBalance(DelinquencyCase $case): DelinquencyCase
    {
        $change = DB::transaction(function () use ($case): ?array {
            $lockedCase = DelinquencyCase::query()
                ->whereKey($case->case_id)
                ->lockForUpdate()
                ->firstOrFail();
            $item = InstallmentScheduleItem::query()
                ->whereKey($lockedCase->installment_id)
                ->lockForUpdate()
                ->firstOrFail();
            $previousBalance = (float) $lockedCase->current_outstanding_balance;
            $currentBalance = $item->outstanding_balance;
            $resolveByPayment = $currentBalance <= 0
                && $lockedCase->case_status !== 'Resolved';

            if (
                round($previousBalance, 2) === round($currentBalance, 2)
                && ! $resolveByPayment
            ) {
                return null;
            }

            $lockedCase->current_outstanding_balance = $currentBalance;
            if ($resolveByPayment) {
                $lockedCase->case_status = 'Resolved';
                $lockedCase->resolved_at = now();
            }
            $lockedCase->save();

            return [
                'case' => $lockedCase,
                'previous_balance' => $previousBalance,
                'current_balance' => $currentBalance,
                'resolved_by_payment' => $resolveByPayment,
            ];
        });

        if ($change) {
            AuditLogger::recordSystem(
                'delinquency_payment_update',
                'Rental Delinquency',
                "Outstanding balance for {$change['case']->code} changed from PHP "
                    .number_format($change['previous_balance'], 2)
                    .' to PHP '.number_format($change['current_balance'], 2)
                    .($change['resolved_by_payment']
                        ? ' after the full balance was settled; the case was resolved.'
                        : ' after installment payment activity.'),
                $change['case']->case_id
            );

            if ($change['resolved_by_payment']) {
                AuditLogger::recordSystem(
                    'delinquency_resolved_by_payment',
                    'Rental Delinquency',
                    "Resolved {$change['case']->code} after the full installment balance was settled.",
                    $change['case']->case_id
                );
            }

            return $change['case'];
        }

        return $case->fresh();
    }

    private function notifyAssignedAdministrator(DelinquencyCase $case): bool
    {
        return DB::transaction(function () use ($case): bool {
            $lockedCase = DelinquencyCase::query()
                ->whereKey($case->case_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedCase->admin_notified_at) {
                return false;
            }

            $administrator = $lockedCase->assignedAdministrator()
                ->where('is_active', true)
                ->first();
            $previousAdministratorId = $lockedCase->assigned_admin_id;

            if (! $administrator) {
                $administrator = Administrator::query()
                    ->where('is_active', true)
                    ->orderBy('admin_id')
                    ->first();

                if (! $administrator) {
                    return false;
                }

                $lockedCase->assigned_admin_id = $administrator->admin_id;
            }

            if ($previousAdministratorId !== $lockedCase->assigned_admin_id) {
                AuditLogger::recordSystem(
                    'delinquency_assignment_changed',
                    'Rental Delinquency',
                    "Assigned {$lockedCase->code} to Admin ID {$lockedCase->assigned_admin_id}.",
                    $lockedCase->case_id
                );
            }

            $lockedCase->loadMissing([
                'vendor',
                'reservation.stalls',
                'installment',
            ]);
            $stallNumbers = $lockedCase->reservation?->stalls
                ->pluck('stall_number')
                ->filter()
                ->implode(', ');
            $this->portalNotifications->send(
                $administrator,
                category: 'rental_delinquency.case_opened',
                title: 'New rental delinquency case',
                message: "{$lockedCase->code} requires review for "
                    .($lockedCase->vendor?->full_name ?? 'a vendor')
                    .'; stall(s): '.($stallNumbers !== '' ? $stallNumbers : 'Not recorded')
                    .'; original due date: '.$lockedCase->original_due_date->format('M d, Y')
                    .'; grace expired: '.$lockedCase->grace_period_expires_on->format('M d, Y')
                    .'; current outstanding balance: PHP '
                    .number_format((float) $lockedCase->current_outstanding_balance, 2).'.',
                relatedRecordType: 'delinquency_case',
                relatedRecordId: (int) $lockedCase->case_id,
                destinationRoute: 'admin.delinquency-cases.show',
                destinationParameters: ['caseId' => (int) $lockedCase->case_id],
                displayReference: $lockedCase->code,
            );

            $lockedCase->admin_notified_at = now();
            $lockedCase->save();

            return true;
        });
    }

    private function assignedAdministratorFor(Reservation $reservation): ?Administrator
    {
        if ($reservation->admin_id) {
            $assigned = Administrator::query()
                ->whereKey($reservation->admin_id)
                ->where('is_active', true)
                ->first();

            if ($assigned) {
                return $assigned;
            }
        }

        return Administrator::query()
            ->where('is_active', true)
            ->orderBy('admin_id')
            ->first();
    }
}
