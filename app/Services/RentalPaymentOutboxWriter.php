<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\RentalNotificationDelivery;
use App\Models\Reservation;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;

class RentalPaymentOutboxWriter
{
    private const PAYMENT_INSTRUCTIONS =
        'Please pay in person to authorized Market Staff and request an official receipt.';

    public function __construct(
        private readonly AdminNotificationEmailService $adminEmails
    ) {}

    public function recordPayment(
        Reservation $reservation,
        Payment $payment,
        array $allocations
    ): void {
        $reservation->loadMissing(['vendor.account', 'stalls']);
        $vendor = $reservation->vendor;

        if (! $vendor) {
            throw new RuntimeException(
                "Payment #{$payment->payment_id} has no vendor notification recipient."
            );
        }

        $vendorName = trim(implode(' ', array_filter([
            $vendor->first_name,
            $vendor->middle_name,
            $vendor->last_name,
        ])));
        $stallNumbers = $reservation->stalls
            ->pluck('stall_number')
            ->filter()
            ->implode(', ');
        $stallReference = $stallNumbers === ''
            ? 'the associated stalls'
            : "stall(s) {$stallNumbers}";
        $receiptNumber = trim((string) $payment->official_receipt_no);
        $receiptReference = $receiptNumber === ''
            ? ''
            : " Receipt/reference number: {$receiptNumber}.";
        $allInstallmentsPaid = $allocations !== []
            && collect($allocations)->every(
                fn (array $allocation): bool => (float) $allocation['outstanding_balance'] <= 0
            );
        $remainingReservationBalance = (float) $reservation->fresh()->balance;
        $reservationFullyPaid = $remainingReservationBalance <= 0;

        $title = $allInstallmentsPaid
            ? 'Rental installment fully paid'
            : ($allocations !== [] ? 'Partial rental payment received' : 'Payment recorded');

        $allocationDetails = collect($allocations)
            ->map(function (array $allocation): string {
                $detail = 'Installment #'.$allocation['installment_number']
                    .' due '.$allocation['due_date']
                    .': monthly rental amount PHP '.number_format((float) $allocation['amount_due'], 2)
                    .', amount applied PHP '.number_format((float) $allocation['amount_applied'], 2)
                    .', remaining balance PHP '.number_format((float) $allocation['outstanding_balance'], 2).'.';

                return (float) $allocation['outstanding_balance'] <= 0
                    ? $detail.' This installment is fully paid.'
                    : $detail.' The remaining balance stays due.';
            })
            ->implode(' ');

        $message = 'A payment of PHP '.number_format((float) $payment->amount, 2)
            ." was recorded for {$vendorName} ({$vendor->business_name}) on "
            .$payment->payment_date->toDateString()." for reservation {$reservation->code}, "
            ."{$stallReference}.{$receiptReference}";

        if ($allocationDetails !== '') {
            $message .= ' '.$allocationDetails;
        } else {
            $message .= ' Remaining reservation balance: PHP '
                .number_format($remainingReservationBalance, 2).'.';
        }

        $message .= ' '.self::PAYMENT_INSTRUCTIONS;

        $this->createVendorEvent(
            payment: $payment,
            vendor: $vendor,
            payload: [
                'category' => 'payment.recorded',
                'title' => $title,
                'message' => $message,
                'related_record_type' => 'payment',
                'related_record_id' => (int) $payment->payment_id,
                'destination_route' => 'vendor.payments.index',
                'destination_parameters' => [],
                'display_reference' => $receiptNumber !== ''
                    ? $receiptNumber
                    : "Reservation {$reservation->code}",
            ],
        );

        if ($reservationFullyPaid || $allInstallmentsPaid) {
            $this->createAdminRecipientEvents(
                $payment,
                $vendorName,
                $vendor->business_name,
                $reservation->code,
                $stallNumbers,
                $receiptReference,
                $allocationDetails,
            );
        }
    }

    private function createVendorEvent(
        Payment $payment,
        Vendor $vendor,
        array $payload
    ): void {
        $eventKey = "payment:{$payment->payment_id}:recorded";

        DB::table('rental_notification_deliveries')->insertOrIgnore([
            'event_key' => $eventKey,
            'vendor_id' => $vendor->vendor_id,
            'installment_id' => null,
            'payment_id' => $payment->payment_id,
            'event_type' => 'payment_recorded',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'email_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $existing = RentalNotificationDelivery::query()
            ->where('event_key', $eventKey)
            ->first();

        if (
            ! $existing
            || (int) $existing->payment_id !== (int) $payment->payment_id
            || (int) $existing->vendor_id !== (int) $vendor->vendor_id
            || $existing->event_type !== 'payment_recorded'
        ) {
            throw new LogicException(
                "Payment notification event key {$eventKey} is owned by conflicting data."
            );
        }
    }

    private function createAdminRecipientEvents(
        Payment $payment,
        string $vendorName,
        string $businessName,
        string $reservationCode,
        string $stallNumbers,
        string $receiptReference,
        string $allocationDetails
    ): void {
        $recipients = $this->adminEmails->configuredRecipients(
            'rental_payment.installments_fully_paid'
        );

        if ($recipients === []) {
            Log::warning('Admin event email was not queued because no valid recipients are configured.', [
                'payment_id' => $payment->payment_id,
                'event_type' => 'rental_payment.installments_fully_paid',
            ]);

            return;
        }

        $payload = [
            'subject' => 'Rental installment payment fully settled',
            'message' => 'A payment of PHP '.number_format((float) $payment->amount, 2)
                ." was recorded on {$payment->payment_date->toDateString()} for {$vendorName} "
                ."({$businessName}), reservation {$reservationCode}, stall(s) "
                .($stallNumbers !== '' ? $stallNumbers : 'Not recorded').'.'
                .$receiptReference.' '.$allocationDetails,
            'action_label' => 'Review reservations',
            'action_url' => route('admin.reservations.index'),
        ];
        $serializedPayload = json_encode($payload, JSON_THROW_ON_ERROR);

        foreach ($recipients as $recipient) {
            $normalizedRecipient = mb_strtolower(trim($recipient));
            $eventKey = 'payment:'.$payment->payment_id
                .':fully-paid-admin:'.hash('sha256', $normalizedRecipient);

            DB::table('rental_admin_email_deliveries')->insertOrIgnore([
                'event_key' => $eventKey,
                'payment_id' => $payment->payment_id,
                'recipient_email' => trim($recipient),
                'payload' => $serializedPayload,
                'email_status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $existing = DB::table('rental_admin_email_deliveries')
                ->where('event_key', $eventKey)
                ->first();

            if (
                ! $existing
                || (int) $existing->payment_id !== (int) $payment->payment_id
                || mb_strtolower(trim((string) $existing->recipient_email))
                    !== $normalizedRecipient
            ) {
                throw new LogicException(
                    "Admin payment notification event key {$eventKey} is owned by conflicting data."
                );
            }
        }
    }
}
