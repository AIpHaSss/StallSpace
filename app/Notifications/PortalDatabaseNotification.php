<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class PortalDatabaseNotification extends Notification
{
    public function __construct(
        public readonly string $category,
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $relatedRecordType = null,
        public readonly int|string|null $relatedRecordId = null,
        public readonly ?array $destination = null,
        public readonly ?string $displayReference = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'event_type' => $this->category,
            'title' => $this->title,
            'message' => $this->message,
            'related_record_type' => $this->relatedRecordType,
            'related_record_id' => $this->relatedRecordId,
            'destination' => $this->destination,
            'display' => $this->displayReference === null
                ? []
                : ['reference' => $this->displayReference],
        ];
    }
}
