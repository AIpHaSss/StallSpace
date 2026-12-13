<?php

namespace App\Services;

use App\Models\DelinquencyCase;
use App\Models\InstallmentScheduleItem;
use App\Models\Payment;
use App\Models\RentalNotificationDelivery;
use App\Models\Reservation;
use App\Models\Vendor;
use App\Support\PortalNotificationService;
use App\Support\SystemSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RentalPaymentNotificationService
{
    private const PAYMENT_INSTRUCTIONS =
        'Please pay in person to authorized Market Staff and request an official receipt.';

    public function __construct(
        private readonly PortalNotificationService $portalNotifications,
        private readonly RentalNotificationOutboxProcessor $outboxProcessor
    ) {}

    public function notifyPaymentAfterCommit(
        Payment $payment
    ): void {
        DB::afterCommit(function () use ($payment): void {
            try {
                $deliveryId = RentalNotificationDelivery::query()
                    ->where('event_key', "payment:{$payment->payment_id}:recorded")
                    ->where('payment_id', $payment->payment_id)
                    ->value('id');

                if (! $deliveryId) {
                    throw new \RuntimeException(
                        "Payment #{$payment->payment_id} has no committed notification outbox event."
                    );
                }

                $stats = [
                    'in_system_sent' => 0,
                    'emails_sent' => 0,
                    'failures' => 0,
                ];
                $this->deliverInSystem((int) $deliveryId, $stats);
                $this->outboxProcessor->processPaymentNotifications(
                    (int) $payment->payment_id
                );
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function notifyDelinquencyCase(DelinquencyCase $case): array
    {
        $case->loadMissing([
            'vendor.account',
            'reservation.stalls',
            'installment',
        ]);
        $vendor = $case->vendor;
        $item = $case->installment;

        if (! $vendor || ! $item || $item->outstanding_balance <= 0) {
            return [
                'in_system_sent' => 0,
                'emails_sent' => 0,
                'failures' => 0,
            ];
        }

        $stallNumbers = $case->reservation?->stalls
            ->pluck('stall_number')
            ->filter()
            ->implode(', ');
        $settings = app(SystemSettings::class)->values();
        $officeDetails = collect([
            trim((string) ($settings['organization_name'] ?? '')),
            trim((string) ($settings['office_address'] ?? '')),
        ])->filter()->implode(', ');
        $officeDescription = $officeDetails !== ''
            ? " at {$officeDetails}"
            : '';
        $effectiveDate = today()->format('M d, Y');
        $message = "Hello {$vendor->full_name}. The 7-day grace period for your rental "
            .'installment has expired. Stall(s): '
            .($stallNumbers !== '' ? $stallNumbers : 'Not recorded').'. '
            .'Original due date: '.$case->original_due_date->format('M d, Y').'. '
            .'Grace period expired: '.$case->grace_period_expires_on->format('M d, Y').'. '
            .'Monthly rental amount: PHP '.number_format((float) $item->amount_due, 2).'. '
            .'Amount already paid: PHP '.number_format((float) $item->amount_paid, 2).'. '
            .'Current outstanding balance requiring administrative attention: PHP '
            .number_format($item->outstanding_balance, 2).'. '
            ."The installment status and payment amounts in this notice are as of {$effectiveDate}. "
            .'Please check your current balance before paying. '
            .'Please appear in person at the Market Office'.$officeDescription
            .' to discuss this rental balance. '
            .self::PAYMENT_INSTRUCTIONS;
        $deliveryId = $this->createDelivery(
            eventKey: "delinquency:{$case->case_id}:grace_expired",
            eventType: 'grace_expired',
            vendorId: (int) $vendor->vendor_id,
            installmentId: (int) $item->installment_id,
            paymentId: null,
            payload: [
                'category' => 'rental_payment.grace_expired',
                'title' => 'Rental grace period expired',
                'message' => $message,
                'related_record_type' => 'delinquency_case',
                'related_record_id' => (int) $case->case_id,
                'destination_route' => 'vendor.payments.index',
                'destination_parameters' => [],
                'display_reference' => $case->code,
            ],
        );

        $stats = [
            'in_system_sent' => 0,
            'emails_sent' => 0,
            'failures' => 0,
        ];
        $this->deliverChannels($deliveryId, $stats);

        return $stats;
    }

    public function processScheduledNotifications(): array
    {
        $stats = [
            'evaluated' => 0,
            'events' => 0,
            'in_system_sent' => 0,
            'emails_sent' => 0,
            'failures' => 0,
        ];

        $this->retryPendingDeliveries($stats);

        $today = today();
        $latestReminderDueDate = $today->copy()->addDays(7);

        InstallmentScheduleItem::query()
            ->whereColumn('amount_paid', '<', 'amount_due')
            ->whereHas('schedule.reservation', function ($query): void {
                $query->where(
                    'contract_finalization_status',
                    Reservation::CONTRACT_FINALIZED
                )->whereIn('reservation_status', ['Confirmed', 'Completed']);
            })
            ->where(function ($query) use ($latestReminderDueDate): void {
                $query->whereDate('due_date', '<=', $latestReminderDueDate->toDateString());
            })
            ->orderBy('installment_id')
            ->chunkById(100, function ($items) use ($today, &$stats): void {
                foreach ($items as $item) {
                    $stats['evaluated']++;

                    $eventTypes = $this->scheduledEventTypes($item->due_date, $today);

                    if ($eventTypes === []) {
                        continue;
                    }

                    foreach ($eventTypes as $eventType) {
                        try {
                            $deliveryId = $this->createScheduledDelivery(
                                (int) $item->installment_id,
                                $eventType,
                                $today
                            );

                            if ($deliveryId === null) {
                                continue;
                            }

                            $stats['events']++;
                            $this->deliverChannels($deliveryId, $stats);
                        } catch (Throwable $exception) {
                            $stats['failures']++;
                            report($exception);
                        }
                    }
                }
            }, 'installment_id');

        return $stats;
    }

    private function createScheduledDelivery(
        int $installmentId,
        string $eventType,
        CarbonInterface $today
    ): ?int {
        return DB::transaction(function () use (
            $installmentId,
            $eventType,
            $today
        ): ?int {
            $initialItem = InstallmentScheduleItem::query()
                ->whereKey($installmentId)
                ->firstOrFail();
            $reservationId = (int) $initialItem->schedule()
                ->value('reservation_id');
            $reservation = Reservation::query()
                ->whereKey($reservationId)
                ->lockForUpdate()
                ->firstOrFail();
            $item = InstallmentScheduleItem::query()
                ->whereKey($installmentId)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $reservation->contract_finalization_status !== Reservation::CONTRACT_FINALIZED
                || ! in_array($reservation->reservation_status, ['Confirmed', 'Completed'], true)
                || $item->outstanding_balance <= 0
                || ! in_array(
                    $eventType,
                    $this->scheduledEventTypes($item->due_date, $today),
                    true
                )
            ) {
                return null;
            }

            $reservation->load(['vendor.account', 'stalls']);
            $vendor = $reservation->vendor;

            if (! $vendor) {
                throw new \RuntimeException(
                    "Reservation #{$reservationId} has no vendor notification recipient."
                );
            }

            $stallNumbers = $reservation->stalls
                ->pluck('stall_number')
                ->filter()
                ->implode(', ');
            $dueDate = $item->due_date;
            $dueDateText = $dueDate->format('M d, Y');
            $todayText = $today->format('M d, Y');
            $graceExpiresOn = $dueDate->copy()->addDays(7);
            $reminderCatchUp = $eventType === 'reminder_7_days'
                && $dueDate->copy()->subDays(7)->lt($today);
            $dueDateCatchUp = $eventType === 'due_date'
                && $dueDate->lt($today);
            $graceHasExpired = $graceExpiresOn->lt($today);
            $currentStatus = $this->currentInstallmentStatus($item, $today);
            $eventText = match ($eventType) {
                'reminder_7_days' => $reminderCatchUp
                    ? "The seven-day reminder is being sent late. As of {$todayText}, this installment is {$currentStatus}."
                    : 'Your rental payment is due in 7 days.',
                'due_date' => $dueDateCatchUp
                    ? "This installment was due on {$dueDateText} and is currently {$currentStatus} as of {$todayText}."
                    : 'Your rental payment is due today.',
                'overdue' => $graceHasExpired
                    ? 'Your rental payment is overdue. The 7-day grace period expired on '
                        .$graceExpiresOn->format('M d, Y').'.'
                    : 'Your rental payment is overdue. A 7-day grace period applies through '
                        .$graceExpiresOn->format('M d, Y').'.',
            };
            $title = match ($eventType) {
                'reminder_7_days' => $reminderCatchUp
                    ? 'Rental payment reminder (sent late)'
                    : 'Rental payment due in 7 days',
                'due_date' => $dueDateCatchUp
                    ? 'Rental payment due-date notice (sent late)'
                    : 'Rental payment due today',
                'overdue' => 'Rental payment overdue',
            };
            $message = "Hello {$vendor->full_name}. {$eventText} "
                .'Stall(s): '.($stallNumbers !== '' ? $stallNumbers : 'Not recorded').'. '
                .'Due date: '.$dueDate->format('M d, Y').'. '
                .'Monthly rental amount: PHP '.number_format((float) $item->amount_due, 2).'. '
                .'Amount already paid: PHP '.number_format((float) $item->amount_paid, 2).'. '
                .'Remaining balance: PHP '.number_format($item->outstanding_balance, 2).'. '
                ."The installment status and payment amounts in this notice are as of {$todayText}. "
                .'Please check your current balance before paying. '
                .self::PAYMENT_INSTRUCTIONS;
            $category = match ($eventType) {
                'reminder_7_days' => 'rental_payment.reminder',
                'due_date' => 'rental_payment.due',
                'overdue' => 'rental_payment.overdue',
            };
            $payload = [
                'category' => $category,
                'title' => $title,
                'message' => $message,
                'related_record_type' => 'installment',
                'related_record_id' => (int) $item->installment_id,
                'destination_route' => 'vendor.payments.index',
                'destination_parameters' => [],
                'display_reference' => "Installment #{$item->installment_number}",
            ];

            return $this->createDelivery(
                eventKey: "installment:{$item->installment_id}:{$eventType}",
                eventType: $eventType,
                vendorId: (int) $vendor->vendor_id,
                installmentId: (int) $item->installment_id,
                paymentId: null,
                payload: $payload,
            );
        });
    }

    private function createDelivery(
        string $eventKey,
        string $eventType,
        int $vendorId,
        ?int $installmentId,
        ?int $paymentId,
        array $payload
    ): int {
        DB::table('rental_notification_deliveries')->insertOrIgnore([
            'event_key' => $eventKey,
            'vendor_id' => $vendorId,
            'installment_id' => $installmentId,
            'payment_id' => $paymentId,
            'event_type' => $eventType,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'email_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deliveryId = RentalNotificationDelivery::query()
            ->where('event_key', $eventKey)
            ->value('id');

        if (! $deliveryId) {
            throw new \RuntimeException('The rental notification delivery event could not be recorded.');
        }

        return (int) $deliveryId;
    }

    private function deliverChannels(int $deliveryId, array &$stats): void
    {
        $this->deliverInSystem($deliveryId, $stats);
        $emailStats = $this->outboxProcessor->processVendorDeliveryById($deliveryId);
        $stats['emails_sent'] += $emailStats['sent'];
        $stats['failures'] += $emailStats['failed'];
    }

    private function deliverInSystem(int $deliveryId, array &$stats): void
    {
        try {
            $sent = DB::transaction(function () use ($deliveryId): bool {
                $delivery = RentalNotificationDelivery::query()
                    ->whereKey($deliveryId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($delivery->in_system_sent_at) {
                    return false;
                }

                $vendor = Vendor::query()->findOrFail($delivery->vendor_id);
                $payload = $delivery->payload;
                $this->portalNotifications->send(
                    $vendor,
                    category: $payload['category'],
                    title: $payload['title'],
                    message: $payload['message'],
                    relatedRecordType: $payload['related_record_type'],
                    relatedRecordId: $payload['related_record_id'],
                    destinationRoute: $payload['destination_route'],
                    destinationParameters: $payload['destination_parameters'],
                    displayReference: $payload['display_reference'],
                );

                $delivery->in_system_sent_at = now();
                $delivery->save();

                return true;
            });

            if ($sent) {
                $stats['in_system_sent']++;
            }
        } catch (Throwable $exception) {
            $stats['failures']++;
            report($exception);
        }
    }

    private function retryPendingDeliveries(array &$stats): void
    {
        RentalNotificationDelivery::query()
            ->where(function ($query): void {
                $query->whereNull('in_system_sent_at')
                    ->orWhere(function ($email): void {
                        $email->whereNull('email_sent_at')
                            ->where('email_status', '<>', 'suppressed');
                    });
            })
            ->orderBy('id')
            ->chunkById(100, function ($deliveries) use (&$stats): void {
                foreach ($deliveries as $delivery) {
                    try {
                        $this->deliverChannels((int) $delivery->id, $stats);
                    } catch (Throwable $exception) {
                        $stats['failures']++;
                        Log::error(
                            'Rental payment notification retry failed for one delivery.',
                            [
                                'delivery_id' => (int) $delivery->id,
                                'event_key' => $delivery->event_key,
                                'operation' => 'retry_pending_delivery_channels',
                                'exception_class' => $exception::class,
                                'exception_message' => $this->safeRetryExceptionMessage(
                                    $exception->getMessage()
                                ),
                            ]
                        );
                    }
                }
            });
    }

    private function safeRetryExceptionMessage(string $message): string
    {
        $message = preg_replace(
            '/\s+\(Connection:.*$/s',
            ' [database query details omitted]',
            $message
        ) ?? '';
        $message = preg_replace('/\{[^{}]*\}/s', '[structured data omitted]', $message) ?? '';
        $message = preg_replace(
            '/\b(password|passphrase|token|access[_-]?token|secret|authorization|api[_-]?key)\b\s*[:=]\s*[^;\s,]+/i',
            '$1=[redacted]',
            $message
        ) ?? '';
        $message = preg_replace(
            '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i',
            'Bearer [redacted]',
            $message
        ) ?? '';
        $message = preg_replace(
            '/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i',
            '[email redacted]',
            $message
        ) ?? '';

        return Str::limit(trim($message), 300, '...');
    }

    private function scheduledEventTypes(
        ?CarbonInterface $dueDate,
        CarbonInterface $today
    ): array {
        if (! $dueDate) {
            return [];
        }

        $eventTypes = [];

        if ($dueDate->copy()->subDays(7)->lessThanOrEqualTo($today)) {
            $eventTypes[] = 'reminder_7_days';
        }

        if ($dueDate->lessThanOrEqualTo($today)) {
            $eventTypes[] = 'due_date';
        }

        if ($dueDate->lessThan($today)) {
            $eventTypes[] = 'overdue';
        }

        return $eventTypes;
    }

    private function currentInstallmentStatus(
        InstallmentScheduleItem $item,
        CarbonInterface $today
    ): string {
        if ($item->outstanding_balance <= 0) {
            return 'paid';
        }

        if ($item->due_date?->lessThan($today)) {
            return 'overdue';
        }

        if ((float) $item->amount_paid > 0) {
            return 'partially paid';
        }

        return $item->due_date?->isSameDay($today)
            ? 'due today'
            : 'not yet due';
    }
}
