<?php

namespace App\Services;

use App\Models\Administrator;
use App\Models\AuditLog;
use App\Models\RentalAdminEmailDelivery;
use App\Models\RentalNotificationDelivery;
use App\Models\SuperAdmin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RentalEmailDeliveryResolutionService
{
    public function markReviewed(
        string $category,
        int $deliveryId,
        Administrator $actor,
        string $reason,
        Request $request
    ): void {
        DB::transaction(function () use ($category, $deliveryId, $actor, $reason, $request): void {
            $activeActor = Administrator::query()
                ->whereKey($actor->getKey())
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();
            $delivery = $this->deliveryQuery($category, $deliveryId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureUnconfirmed($delivery, 'Only unconfirmed deliveries can be marked as reviewed.');
            $this->recordAudit(
                action: 'rental_email_delivery_reviewed',
                category: $category,
                delivery: $delivery,
                actorType: 'admin',
                actorId: (int) $activeActor->getKey(),
                actorName: trim($activeActor->first_name.' '.$activeActor->last_name),
                reason: $reason,
                request: $request,
            );
        });
    }

    public function authorizeResend(
        string $category,
        int $deliveryId,
        SuperAdmin $actor,
        string $reason,
        Request $request
    ): void {
        DB::transaction(function () use ($category, $deliveryId, $actor, $reason, $request): void {
            $activeActor = SuperAdmin::query()
                ->whereKey($actor->getKey())
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();
            $delivery = $this->deliveryQuery($category, $deliveryId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureUnconfirmed($delivery, 'Only unconfirmed deliveries can be authorized for resend.');

            $leaseIsLive = $delivery->email_lease_expires_at?->isFuture()
                || (
                    $delivery->email_lease_owner !== null
                    && $delivery->email_lease_expires_at === null
                );

            if ($leaseIsLive) {
                throw ValidationException::withMessages([
                    'delivery' => 'This delivery still has a live or incomplete sending lease.',
                ]);
            }

            if ($delivery->email_sent_at !== null) {
                throw ValidationException::withMessages([
                    'delivery' => 'A delivery with a recorded sent timestamp cannot be requeued.',
                ]);
            }

            if (
                $delivery instanceof RentalAdminEmailDelivery
                && filter_var($delivery->recipient_email, FILTER_VALIDATE_EMAIL) === false
            ) {
                throw ValidationException::withMessages([
                    'delivery' => 'The snapshotted Admin recipient is not a valid email address.',
                ]);
            }

            $this->recordAudit(
                action: 'rental_email_delivery_resend_authorized',
                category: $category,
                delivery: $delivery,
                actorType: 'super_admin',
                actorId: (int) $activeActor->getKey(),
                actorName: trim($activeActor->first_name.' '.$activeActor->last_name),
                reason: $reason,
                request: $request,
            );

            $delivery->email_status = 'pending';
            $delivery->email_last_attempt_at = null;
            $delivery->email_lease_owner = null;
            $delivery->email_lease_expires_at = null;
            $delivery->email_smtp_started_at = null;
            if (! $delivery->save()) {
                throw new RuntimeException('The delivery could not be requeued.');
            }
        });
    }

    private function deliveryQuery(string $category, int $deliveryId)
    {
        return match ($category) {
            'vendor' => RentalNotificationDelivery::query()->whereKey($deliveryId),
            'admin' => RentalAdminEmailDelivery::query()->whereKey($deliveryId),
            default => abort(404),
        };
    }

    private function ensureUnconfirmed(Model $delivery, string $message): void
    {
        if (
            $delivery->email_status !== 'unconfirmed'
            || $delivery->email_sent_at !== null
        ) {
            throw ValidationException::withMessages([
                'delivery' => $message,
            ]);
        }
    }

    private function recordAudit(
        string $action,
        string $category,
        RentalNotificationDelivery|RentalAdminEmailDelivery $delivery,
        string $actorType,
        int $actorId,
        string $actorName,
        string $reason,
        Request $request
    ): void {
        $timestamp = now();
        $snapshot = [
            'acting_admin' => [
                'id' => $actorId,
                'name' => $actorName,
                'type' => $actorType,
            ],
            'action' => $action,
            'source_category' => $category,
            'source_table' => $delivery->getTable(),
            'delivery_id' => (int) $delivery->getKey(),
            'event_key' => $delivery->event_key,
            'references' => [
                'vendor_id' => $delivery instanceof RentalNotificationDelivery
                    ? (int) $delivery->vendor_id
                    : null,
                'payment_id' => $delivery->payment_id !== null
                    ? (int) $delivery->payment_id
                    : null,
                'installment_id' => $delivery instanceof RentalNotificationDelivery
                    && $delivery->installment_id !== null
                    ? (int) $delivery->installment_id
                    : null,
            ],
            'reason' => trim($reason),
            'original_delivery' => [
                'status' => $delivery->email_status,
                'recipient_snapshot' => $delivery instanceof RentalNotificationDelivery
                    ? $delivery->email_recipient
                    : $delivery->recipient_email,
                'attempt_count' => (int) $delivery->email_attempts,
                'last_attempt_at' => $delivery->email_last_attempt_at?->toIso8601String(),
                'smtp_started_at' => $delivery->email_smtp_started_at?->toIso8601String(),
                'last_error' => $delivery->email_last_error,
            ],
            'request_context' => [
                'ip_address' => $request->ip(),
                'path' => $request->path(),
                'method' => $request->method(),
            ],
            'recorded_at' => $timestamp->toIso8601String(),
        ];

        $audit = AuditLog::query()->create([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'action' => $action,
            'module' => 'Rental Email Deliveries',
            'description' => json_encode(
                $snapshot,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            ),
            'affected_record_id' => $category.':'.$delivery->getKey(),
            'ip_address' => $request->ip(),
            'created_at' => $timestamp,
        ]);

        if (! $audit->exists) {
            throw new RuntimeException('The rental email delivery audit record could not be created.');
        }
    }
}
