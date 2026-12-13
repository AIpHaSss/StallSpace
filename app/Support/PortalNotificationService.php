<?php

namespace App\Support;

use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\SuperAdmin;
use App\Models\Vendor;
use App\Notifications\PortalDatabaseNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class PortalNotificationService
{
    private const PAGE_SIZE = 15;

    private const RECENT_LIMIT = 5;

    private const RECIPIENT_MODELS = [
        Administrator::class,
        SuperAdmin::class,
        MarketStaff::class,
        Vendor::class,
    ];

    public function __construct(
        private readonly PortalNotificationDestinationResolver $destinations
    ) {}

    public function send(
        Model $recipient,
        string $category,
        string $title,
        string $message,
        ?string $relatedRecordType = null,
        int|string|null $relatedRecordId = null,
        ?string $destinationRoute = null,
        array $destinationParameters = [],
        ?string $displayReference = null,
    ): void {
        $recipient->notify($this->makeNotification(
            $recipient,
            $category,
            $title,
            $message,
            $relatedRecordType,
            $relatedRecordId,
            $destinationRoute,
            $destinationParameters,
            $displayReference,
        ));
    }

    public function sendAfterCommit(
        Model $recipient,
        string $category,
        string $title,
        string $message,
        ?string $relatedRecordType = null,
        int|string|null $relatedRecordId = null,
        ?string $destinationRoute = null,
        array $destinationParameters = [],
        ?string $displayReference = null,
    ): void {
        $notification = $this->makeNotification(
            $recipient,
            $category,
            $title,
            $message,
            $relatedRecordType,
            $relatedRecordId,
            $destinationRoute,
            $destinationParameters,
            $displayReference,
        );

        DB::afterCommit(function () use ($recipient, $notification): void {
            $recipient->notify($notification);
        });
    }

    public function sendToActiveAdministratorsAfterCommit(
        string $category,
        string $title,
        string $message,
        ?string $relatedRecordType = null,
        int|string|null $relatedRecordId = null,
        ?string $destinationRoute = null,
        array $destinationParameters = [],
        ?string $displayReference = null,
    ): void {
        DB::afterCommit(function () use (
            $category,
            $title,
            $message,
            $relatedRecordType,
            $relatedRecordId,
            $destinationRoute,
            $destinationParameters,
            $displayReference
        ): void {
            Administrator::query()
                ->where('is_active', true)
                ->orderBy('admin_id')
                ->get()
                ->each(function (Administrator $administrator) use (
                    $category,
                    $title,
                    $message,
                    $relatedRecordType,
                    $relatedRecordId,
                    $destinationRoute,
                    $destinationParameters,
                    $displayReference
                ): void {
                    $this->send(
                        $administrator,
                        $category,
                        $title,
                        $message,
                        $relatedRecordType,
                        $relatedRecordId,
                        $destinationRoute,
                        $destinationParameters,
                        $displayReference,
                    );
                });
        });
    }

    public function sendAfterCommitSafely(
        Model $recipient,
        string $category,
        string $title,
        string $message,
        ?string $relatedRecordType = null,
        int|string|null $relatedRecordId = null,
        ?string $destinationRoute = null,
        array $destinationParameters = [],
        ?string $displayReference = null,
    ): void {
        try {
            DB::afterCommit(function () use (
                $recipient,
                $category,
                $title,
                $message,
                $relatedRecordType,
                $relatedRecordId,
                $destinationRoute,
                $destinationParameters,
                $displayReference
            ): void {
                $this->deliverSafely(
                    $recipient,
                    $category,
                    $title,
                    $message,
                    $relatedRecordType,
                    $relatedRecordId,
                    $destinationRoute,
                    $destinationParameters,
                    $displayReference,
                );
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function sendToActiveSuperAdministratorsAfterCommitSafely(
        string $category,
        string $title,
        string $message,
        ?string $relatedRecordType = null,
        int|string|null $relatedRecordId = null,
        ?string $destinationRoute = null,
        array $destinationParameters = [],
        ?string $displayReference = null,
    ): void {
        try {
            DB::afterCommit(function () use (
                $category,
                $title,
                $message,
                $relatedRecordType,
                $relatedRecordId,
                $destinationRoute,
                $destinationParameters,
                $displayReference
            ): void {
                try {
                    SuperAdmin::query()
                        ->where('is_active', true)
                        ->orderBy('super_admin_id')
                        ->get()
                        ->each(function (SuperAdmin $superAdmin) use (
                            $category,
                            $title,
                            $message,
                            $relatedRecordType,
                            $relatedRecordId,
                            $destinationRoute,
                            $destinationParameters,
                            $displayReference
                        ): void {
                            $this->deliverSafely(
                                $superAdmin,
                                $category,
                                $title,
                                $message,
                                $relatedRecordType,
                                $relatedRecordId,
                                $destinationRoute,
                                $destinationParameters,
                                $displayReference,
                            );
                        });
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function history(Model $recipient): LengthAwarePaginator
    {
        $this->assertRecipient($recipient);

        $notifications = $recipient->notifications()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        $notifications->getCollection()->transform(
            fn (DatabaseNotification $notification): array => $this->present($recipient, $notification)
        );

        return $notifications;
    }

    public function recent(Model $recipient): array
    {
        $this->assertRecipient($recipient);

        return $recipient->notifications()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(fn (DatabaseNotification $notification): array => $this->present($recipient, $notification))
            ->all();
    }

    public function unreadCount(Model $recipient): int
    {
        $this->assertRecipient($recipient);

        return $recipient->unreadNotifications()->count();
    }

    public function markAsRead(Model $recipient, string $notificationId): void
    {
        $this->assertRecipient($recipient);

        $notification = $recipient->notifications()
            ->whereKey($notificationId)
            ->firstOrFail();

        if ($notification->unread()) {
            $notification->markAsRead();
        }
    }

    public function markAllAsRead(Model $recipient): void
    {
        $this->assertRecipient($recipient);

        $recipient->unreadNotifications()
            ->chunkById(100, function ($notifications): void {
                $notifications->markAsRead();
            }, 'id');
    }

    private function makeNotification(
        Model $recipient,
        string $category,
        string $title,
        string $message,
        ?string $relatedRecordType,
        int|string|null $relatedRecordId,
        ?string $destinationRoute,
        array $destinationParameters,
        ?string $displayReference,
    ): PortalDatabaseNotification {
        $this->assertRecipient($recipient);

        if (trim($category) === '' || trim($title) === '' || trim($message) === '') {
            throw new InvalidArgumentException('Notification category, title, and message are required.');
        }

        $destination = $this->destinations->forDelivery(
            $recipient,
            $destinationRoute,
            $destinationParameters
        );

        return new PortalDatabaseNotification(
            category: $category,
            title: $title,
            message: $message,
            relatedRecordType: $relatedRecordType,
            relatedRecordId: $relatedRecordId,
            destination: $destination,
            displayReference: $displayReference,
        );
    }

    private function assertRecipient(Model $recipient): void
    {
        if (
            ! in_array($recipient::class, self::RECIPIENT_MODELS, true)
            || ! method_exists($recipient, 'notify')
            || ! method_exists($recipient, 'notifications')
        ) {
            throw new InvalidArgumentException('The recipient must be a supported StallSpace portal account.');
        }
    }

    private function deliverSafely(
        Model $recipient,
        string $category,
        string $title,
        string $message,
        ?string $relatedRecordType,
        int|string|null $relatedRecordId,
        ?string $destinationRoute,
        array $destinationParameters,
        ?string $displayReference,
    ): void {
        try {
            $this->send(
                $recipient,
                $category,
                $title,
                $message,
                $relatedRecordType,
                $relatedRecordId,
                $destinationRoute,
                $destinationParameters,
                $displayReference,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function present(
        Model $recipient,
        DatabaseNotification $notification
    ): array {
        $data = is_array($notification->data) ? $notification->data : [];
        $title = $data['title'] ?? null;
        $message = $data['message'] ?? null;

        return [
            'id' => $notification->id,
            'category' => is_string($data['event_type'] ?? null)
                ? $data['event_type']
                : 'general',
            'title' => is_string($title) && trim($title) !== '' ? $title : 'Notification',
            'message' => is_string($message) && trim($message) !== ''
                ? $message
                : 'No additional details are available.',
            'created_at' => $notification->created_at,
            'is_read' => $notification->read_at !== null,
            'reference' => $this->relatedReference($data),
            'destination_url' => $this->destinations->urlForPayload(
                $recipient,
                $data['destination'] ?? null
            ),
        ];
    }

    private function relatedReference(array $data): ?string
    {
        $display = $data['display'] ?? null;
        $reference = is_array($display) ? ($display['reference'] ?? null) : null;

        if (is_string($reference) && trim($reference) !== '') {
            return trim($reference);
        }

        $recordType = $data['related_record_type'] ?? null;
        $recordId = $data['related_record_id'] ?? null;

        if (
            ! is_string($recordType)
            || trim($recordType) === ''
            || (! is_int($recordId) && ! (is_string($recordId) && trim($recordId) !== ''))
        ) {
            return null;
        }

        return Str::headline($recordType).' #'.$recordId;
    }
}
