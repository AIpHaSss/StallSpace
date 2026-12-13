<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdditionalRentalCharge;
use App\Models\AdditionalRentalChargePayment;
use App\Models\Administrator;
use App\Models\Reservation;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdditionalRentalChargePaymentController extends Controller
{
    public function store(
        Request $request,
        Reservation $reservation,
        AdditionalRentalCharge $charge
    ): RedirectResponse {
        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator && $administrator->is_active, 403);

        $data = $request->validate([
            'additional_charge_payment.amount' => [
                'required',
                'numeric',
                'gt:0',
                'decimal:0,2',
            ],
            'additional_charge_payment.payment_date' => ['required', 'date'],
            'additional_charge_payment.reference' => ['nullable', 'string', 'max:100'],
            'additional_charge_payment.remarks' => ['nullable', 'string', 'max:2000'],
            'additional_charge_payment.submission_token' => ['required', 'uuid'],
        ])['additional_charge_payment'];

        $result = DB::transaction(function () use ($request, $reservation, $charge, $data, $administrator): array {
            $lockedCharge = AdditionalRentalCharge::query()
                ->whereKey($charge->additional_charge_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                (int) $lockedCharge->reservation_id === (int) $reservation->reservation_id,
                404
            );

            $existingPayment = AdditionalRentalChargePayment::query()
                ->where('submission_token', $data['submission_token'])
                ->first();

            if ($existingPayment) {
                if ((int) $existingPayment->additional_charge_id !== (int) $lockedCharge->additional_charge_id) {
                    throw ValidationException::withMessages([
                        'additional_charge_payment.submission_token' => 'This payment submission token has already been used for another charge.',
                    ]);
                }

                return [
                    'payment' => $existingPayment,
                    'duplicate' => true,
                    'balance' => $lockedCharge->balance,
                ];
            }

            $amountCents = (int) round((float) $data['amount'] * 100);
            $chargeCents = (int) round((float) $lockedCharge->rental_amount * 100);
            $paidCents = (int) round((float) $lockedCharge->amount_paid * 100);
            $balanceCents = max(0, $chargeCents - $paidCents);

            if ($amountCents <= 0) {
                throw ValidationException::withMessages([
                    'additional_charge_payment.amount' => 'Payment must be at least one cent.',
                ]);
            }

            if ($amountCents > $balanceCents) {
                throw ValidationException::withMessages([
                    'additional_charge_payment.amount' => 'Payment cannot exceed the additional charge outstanding balance.',
                ]);
            }

            $newPaidCents = $paidCents + $amountCents;
            $payment = AdditionalRentalChargePayment::create([
                'additional_charge_id' => $lockedCharge->additional_charge_id,
                'admin_id' => $administrator->admin_id,
                'amount' => number_format($amountCents / 100, 2, '.', ''),
                'payment_date' => $data['payment_date'],
                'reference' => trim((string) ($data['reference'] ?? '')) ?: null,
                'remarks' => trim((string) ($data['remarks'] ?? '')) ?: null,
                'submission_token' => $data['submission_token'],
            ]);

            $lockedCharge->update([
                'amount_paid' => number_format($newPaidCents / 100, 2, '.', ''),
                'payment_status' => $newPaidCents === $chargeCents ? 'Paid' : 'Partial',
            ]);

            $request->attributes->set('audit_actor_type', 'admin');

            return [
                'payment' => $payment,
                'duplicate' => false,
                'balance' => max(0, $chargeCents - $newPaidCents) / 100,
            ];
        });

        if ($result['duplicate']) {
            return redirect()
                ->route('admin.reservations.show', $reservation)
                ->with('success', 'This additional-charge payment was already recorded.');
        }

        AuditLogger::record(
            $request,
            'additional_rental_charge_payment_recorded',
            'Additional Rental Charges',
            'Recorded an additional-charge payment of PHP '
                .number_format((float) $result['payment']->amount, 2)
                ." for charge #{$charge->additional_charge_id}; remaining balance PHP "
                .number_format((float) $result['balance'], 2).'.',
            $result['payment']->additional_charge_payment_id
        );

        return redirect()
            ->route('admin.reservations.show', $reservation)
            ->with(
                'success',
                'Additional-charge payment recorded. Remaining balance: PHP '
                    .number_format((float) $result['balance'], 2).'.'
            );
    }
}
