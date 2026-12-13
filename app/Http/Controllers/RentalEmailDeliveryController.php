<?php

namespace App\Http\Controllers;

use App\Models\Administrator;
use App\Models\RentalAdminEmailDelivery;
use App\Models\RentalNotificationDelivery;
use App\Models\SuperAdmin;
use App\Services\RentalEmailDeliveryResolutionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class RentalEmailDeliveryController extends Controller
{
    private const STATUSES = [
        'pending',
        'sending',
        'sent',
        'failed',
        'unconfirmed',
        'suppressed',
    ];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', self::STATUSES)],
            'category' => ['nullable', 'in:vendor,admin'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $filters['status'] = array_key_exists('status', $request->query())
            ? ($filters['status'] ?? null)
            : 'unconfirmed';

        $vendorRows = DB::table('rental_notification_deliveries')
            ->selectRaw(
                "'vendor' as source_category, id as delivery_id, event_key, event_type, "
                ."vendor_id, installment_id, payment_id, email_recipient as recipient_email, "
                ."email_status, email_attempts, email_last_attempt_at, email_smtp_started_at, "
                ."email_last_error, created_at"
            );
        $adminRows = DB::table('rental_admin_email_deliveries')
            ->selectRaw(
                "'admin' as source_category, id as delivery_id, event_key, "
                ."'rental_payment.installments_fully_paid' as event_type, "
                ."NULL as vendor_id, NULL as installment_id, payment_id, "
                ."recipient_email, email_status, email_attempts, email_last_attempt_at, "
                ."email_smtp_started_at, email_last_error, created_at"
            );
        $deliveriesQuery = DB::query()->fromSub(
            $vendorRows->unionAll($adminRows),
            'deliveries'
        );

        if ($filters['status'] !== null) {
            $deliveriesQuery->where('email_status', $filters['status']);
        }

        if (! empty($filters['category'])) {
            $deliveriesQuery->where('source_category', $filters['category']);
        }

        if (! empty($filters['date_from'])) {
            $deliveriesQuery->whereDate('created_at', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $deliveriesQuery->whereDate('created_at', '<=', $filters['date_to']);
        }

        $deliveries = $deliveriesQuery
            ->orderByDesc('created_at')
            ->orderByDesc('delivery_id')
            ->paginate(25)
            ->withQueryString();

        $this->loadDeliveryContext($deliveries);

        $isSuperAdmin = $request->routeIs('super-admin.rental-email-deliveries.*');

        return view($isSuperAdmin
            ? 'super-admin.rental-email-deliveries.index'
            : 'admin.rental-email-deliveries.index', [
                'deliveries' => $deliveries,
                'filters' => $filters,
                'routePrefix' => $isSuperAdmin
                    ? 'super-admin.rental-email-deliveries'
                    : 'admin.rental-email-deliveries',
                'canResend' => $isSuperAdmin,
            ]);
    }

    public function show(Request $request, string $category, int $delivery): View
    {
        $record = $this->findDelivery($category, $delivery);
        $reservation = $this->reservationFor($record);
        $vendor = $record instanceof RentalNotificationDelivery
            ? ($record->vendor ?? $reservation?->vendor)
            : $reservation?->vendor;
        $isSuperAdmin = $request->routeIs('super-admin.rental-email-deliveries.*');
        $recipient = $record instanceof RentalNotificationDelivery
            ? $record->email_recipient
            : $record->recipient_email;

        return view($isSuperAdmin
            ? 'super-admin.rental-email-deliveries.show'
            : 'admin.rental-email-deliveries.show', [
                'delivery' => $record,
                'category' => $category,
                'eventType' => $record instanceof RentalNotificationDelivery
                    ? Str::headline($record->event_type)
                    : 'Fully-paid payment notice',
                'recipient' => $recipient,
                'vendorName' => $vendor?->full_name,
                'paymentId' => $record->payment_id,
                'reservationId' => $reservation?->reservation_id,
                'installmentId' => $record instanceof RentalNotificationDelivery
                    ? $record->installment_id
                    : null,
                'safeError' => $this->safeError($record->email_last_error),
                'routePrefix' => $isSuperAdmin
                    ? 'super-admin.rental-email-deliveries'
                    : 'admin.rental-email-deliveries',
                'canResend' => $isSuperAdmin,
            ]);
    }

    public function markReviewed(
        Request $request,
        string $category,
        int $delivery,
        RentalEmailDeliveryResolutionService $resolution
    ): RedirectResponse {
        $administrator = $request->attributes->get('administrator');
        abort_unless(
            $administrator instanceof Administrator && $administrator->is_active,
            403
        );

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $reason = trim($data['reason']);

        if ($reason === '') {
            return back()->withErrors(['reason' => 'A review reason is required.']);
        }

        $resolution->markReviewed(
            $category,
            $delivery,
            $administrator,
            $reason,
            $request
        );

        return redirect()
            ->route('admin.rental-email-deliveries.show', [$category, $delivery])
            ->with('success', 'The delivery was recorded as reviewed; its delivery status was not changed.');
    }

    public function authorizeResend(
        Request $request,
        string $category,
        int $delivery,
        RentalEmailDeliveryResolutionService $resolution
    ): RedirectResponse {
        $superAdmin = $request->attributes->get('super_admin');
        abort_unless($superAdmin instanceof SuperAdmin && $superAdmin->is_active, 403);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'confirm_duplicate_risk' => ['required', 'accepted'],
        ]);
        $reason = trim($data['reason']);

        if ($reason === '') {
            return back()->withErrors(['reason' => 'A resend reason is required.']);
        }

        $resolution->authorizeResend(
            $category,
            $delivery,
            $superAdmin,
            $reason,
            $request
        );

        return redirect()
            ->route('super-admin.rental-email-deliveries.show', [$category, $delivery])
            ->with('success', 'A deliberate resend was authorized and queued for the outbox processor.');
    }

    private function loadDeliveryContext(LengthAwarePaginator $deliveries): void
    {
        $rows = $deliveries->getCollection();
        $vendorIds = $rows->where('source_category', 'vendor')->pluck('delivery_id');
        $adminIds = $rows->where('source_category', 'admin')->pluck('delivery_id');

        $vendorRecords = $vendorIds->isEmpty()
            ? collect()
            : RentalNotificationDelivery::query()
                ->with([
                    'vendor',
                    'payment.reservation.vendor',
                    'installment.schedule.reservation.vendor',
                ])
                ->whereKey($vendorIds)
                ->get()
                ->keyBy('id');
        $adminRecords = $adminIds->isEmpty()
            ? collect()
            : RentalAdminEmailDelivery::query()
                ->with('payment.reservation.vendor')
                ->whereKey($adminIds)
                ->get()
                ->keyBy('id');

        $rows->transform(function (object $row) use ($vendorRecords, $adminRecords): object {
            $record = $row->source_category === 'vendor'
                ? $vendorRecords->get($row->delivery_id)
                : $adminRecords->get($row->delivery_id);
            $reservation = $record ? $this->reservationFor($record) : null;
            $vendor = $record instanceof RentalNotificationDelivery
                ? ($record->vendor ?? $reservation?->vendor)
                : $reservation?->vendor;

            $row->vendor_name = $vendor?->full_name;
            $row->reservation_id = $reservation?->reservation_id;
            $row->event_label = $row->source_category === 'admin'
                ? 'Fully-paid payment notice'
                : Str::headline((string) $row->event_type);
            $row->masked_recipient = $this->maskEmail($row->recipient_email);
            $row->safe_error = $this->safeError($row->email_last_error);

            return $row;
        });
    }

    private function findDelivery(string $category, int $deliveryId): Model
    {
        return match ($category) {
            'vendor' => RentalNotificationDelivery::query()
                ->with([
                    'vendor',
                    'payment.reservation.vendor',
                    'installment.schedule.reservation.vendor',
                ])
                ->whereKey($deliveryId)
                ->firstOrFail(),
            'admin' => RentalAdminEmailDelivery::query()
                ->with('payment.reservation.vendor')
                ->whereKey($deliveryId)
                ->firstOrFail(),
            default => abort(404),
        };
    }

    private function reservationFor(Model $record): ?Model
    {
        if ($record instanceof RentalNotificationDelivery) {
            return $record->payment?->reservation
                ?? $record->installment?->schedule?->reservation;
        }

        return $record->payment?->reservation;
    }

    private function maskEmail(?string $email): string
    {
        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Unavailable or invalid';
        }

        [$local, $domain] = explode('@', $email, 2);

        return substr($local, 0, 1).'***@'.$domain;
    }

    private function safeError(?string $error): string
    {
        if (! is_string($error) || trim($error) === '') {
            return 'No error recorded';
        }

        $knownMessages = [
            'No verified vendor account email is available.',
            'The verified vendor account email address is invalid.',
            'The Admin recipient email address is invalid.',
            'PRE_SMTP: lease expired before SMTP started.',
            'SMTP outcome unknown after an expired or ownerless lease.',
            'Legacy SMTP outcome unknown; manual review required.',
        ];

        $suppressionMessages = [
            'SUPPRESSED_PRE_SMTP: Installment was fully paid before SMTP started.'
                => 'Suppressed before SMTP: installment was fully paid.',
            'SUPPRESSED_PRE_SMTP: The installment reservation is no longer eligible for scheduled notices.'
                => 'Suppressed before SMTP: reservation is no longer eligible.',
            'SUPPRESSED_PRE_SMTP: Reservation/vendor ownership mismatch before SMTP started.'
                => 'Suppressed before SMTP: reservation/vendor ownership mismatch.',
            'SUPPRESSED_PRE_SMTP: The delinquency case was resolved before SMTP started.'
                => 'Suppressed before SMTP: delinquency case was resolved.',
        ];

        if (isset($suppressionMessages[$error])) {
            return $suppressionMessages[$error];
        }

        if (in_array($error, $knownMessages, true)) {
            return $error;
        }

        if (str_starts_with($error, 'SUPPRESSED_PRE_SMTP:')) {
            return 'Suppressed before SMTP: installment eligibility requirements were not met.';
        }

        if (str_starts_with($error, 'PRE_SMTP:')) {
            return 'Confirmed before SMTP started; the delivery is retryable.';
        }

        if (str_starts_with($error, 'SMTP outcome unknown:')) {
            return 'SMTP outcome is unknown; the message may have been accepted.';
        }

        return 'Delivery error recorded; details withheld.';
    }
}
