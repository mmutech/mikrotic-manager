<?php

namespace App\Jobs;

use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\NetVouchNotification;
use App\Services\PushNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendPushNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly array $userIds,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
    ) {}

    public function handle(PushNotificationService $service): void
    {
        $users = User::query()
            ->whereKey(array_values(array_unique($this->userIds)))
            ->where('status', UserStatus::Active->value)
            ->where('notifications_enabled', true)
            ->get();

        if ($users->isEmpty()) {
            return;
        }

        $kind = is_string($this->data['kind'] ?? null) ? (string) $this->data['kind'] : 'general';

        foreach ($users as $user) {
            $user->notify(new NetVouchNotification($this->title, $this->body, $kind, $this->data));
        }

        $service->sendToUsers($users, $this->title, $this->body, $this->data);
    }
}
