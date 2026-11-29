<?php

namespace App\Jobs;

use App\Services\SubscriptionReminderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class SendSubscriptionRenewalRemindersJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    /** @return array<int, WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('subscription-renewal-reminders'))->expireAfter(180)];
    }

    public function handle(SubscriptionReminderService $service): void
    {
        $service->sendDailyReminders();
    }
}
