<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Jobs\SendPushNotificationJob;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Carbon;

class SubscriptionReminderService
{
    private const REMINDER_DATE_KEY = 'renewal_reminder_sent_on';

    /**
     * Notify subscribers once per day while an active subscription is inside
     * its renewal window. The metadata marker makes the job safe to rerun.
     */
    public function sendDailyReminders(?Carbon $now = null): int
    {
        $now ??= now();
        $windowDays = max(0, (int) config('mmutech.subscription.renewal_window_days', 7));
        $today = $now->toDateString();

        $subscriptions = Subscription::query()
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $now->copy()->addDays($windowDays))
            ->with(['user', 'router'])
            ->orderBy('expires_at')
            ->get();

        $sent = 0;

        foreach ($subscriptions as $subscription) {
            $user = $subscription->user;

            if (! $this->shouldRemind($user, $subscription, $today)) {
                continue;
            }

            $metadata = $subscription->metadata ?? [];
            $metadata[self::REMINDER_DATE_KEY] = $today;
            $subscription->update(['metadata' => $metadata]);

            SendPushNotificationJob::dispatch(
                [$user->getKey()],
                'Subscription expiring soon',
                $this->messageFor($subscription, $now),
                [
                    'screen' => 'subscription',
                    'kind' => 'subscription_expiring',
                    'subscription_id' => $subscription->getKey(),
                    'router_id' => $subscription->router?->getKey(),
                    'router_public_id' => $subscription->router?->public_id,
                ],
            );

            $sent++;
        }

        return $sent;
    }

    private function shouldRemind(?User $user, Subscription $subscription, string $today): bool
    {
        if ($user === null || ! $user->requiresSubscription()) {
            return false;
        }

        if ($user->status !== UserStatus::Active || ! $user->notifications_enabled) {
            return false;
        }

        $metadata = $subscription->metadata ?? [];

        return ($metadata[self::REMINDER_DATE_KEY] ?? null) !== $today;
    }

    private function messageFor(Subscription $subscription, Carbon $now): string
    {
        $routerLabel = $subscription->router?->name ?? 'your account';
        $daysRemaining = max(0, (int) $now->diffInDays($subscription->expires_at));
        $expiryDate = $subscription->expires_at?->toDateString();

        $timeLabel = match (true) {
            $daysRemaining === 0 => 'today',
            $daysRemaining === 1 => 'tomorrow',
            default => "in {$daysRemaining} days",
        };

        return "Your {$subscription->typeLabel()} subscription for {$routerLabel} expires {$timeLabel} ({$expiryDate}). Renew it now to avoid interruption.";
    }
}
