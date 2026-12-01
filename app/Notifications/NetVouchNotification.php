<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * In-app counterpart to a push alert. Stored in Laravel's database notifications
 * table so the mobile notification screen has a durable, readable history.
 */
class NetPilotNotification extends Notification
{
    use Queueable;

    /** @param array<string, mixed> $meta */
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly string $kind = 'general',
        public readonly array $meta = [],
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'kind' => $this->kind,
            'screen' => $this->meta['screen'] ?? null,
            'meta' => $this->meta,
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
