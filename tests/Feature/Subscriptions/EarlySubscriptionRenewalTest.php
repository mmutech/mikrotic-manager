<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\SubscriptionType;
use App\Jobs\SendPushNotificationJob;
use App\Jobs\SendSubscriptionRenewalRemindersJob;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionReminderService;
use App\Services\SubscriptionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class EarlySubscriptionRenewalTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_subscription_enters_renewal_window_within_seven_days(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create();
        $user->routers()->attach($router);

        $subscription = $this->grantSubscription($user, 3, $router);
        $state = $user->fresh()->subscriptionStateFor($router);

        $this->assertTrue($subscription->isExpiringSoon());
        $this->assertSame('expiring_soon', $state['status']);
        $this->assertTrue($state['expiring_soon']);
        $this->assertTrue($state['can_request']);
        $this->assertSame(3, $state['days_remaining']);
    }

    public function test_active_subscription_outside_renewal_window_cannot_be_renewed_via_api(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create();
        $user->routers()->attach($router);
        $this->grantSubscription($user, 30, $router);

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/subscription')
            ->assertOk()
            ->assertJsonPath('data.routers.0.status', 'active')
            ->assertJsonPath('data.routers.0.can_request', false);

        $this->withToken($token)
            ->postJson('/api/v1/subscription/request', [
                'router_id' => $router->public_id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('router_id');
    }

    public function test_user_can_request_early_renewal_via_api(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create();
        $user->routers()->attach($router);
        $this->grantSubscription($user, 3, $router);

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/subscription')
            ->assertOk()
            ->assertJsonPath('data.routers.0.status', 'expiring_soon')
            ->assertJsonPath('data.routers.0.can_request', true);

        $this->withToken($token)
            ->postJson('/api/v1/subscription/request', [
                'router_id' => $router->public_id,
                'type' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.status', 'pending')
            ->assertJsonPath('data.router.id', $router->getKey());

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $user->id,
            'router_id' => $router->getKey(),
            'status' => 'pending',
        ]);
    }

    public function test_web_subscription_page_offers_early_renewal(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create(['name' => 'Early Router']);
        $user->routers()->attach($router);
        $this->grantSubscription($user, 3, $router);

        $this->actingAs($user);

        Livewire::test('pages::subscriptions.index')
            ->assertSee('Expiring soon')
            ->assertSee('Renew early')
            ->set('routerId', $router->public_id)
            ->call('request')
            ->assertHasNoErrors()
            ->assertRedirect(route('subscription.payment', Subscription::query()
                ->where('user_id', $user->id)
                ->where('status', 'pending')
                ->firstOrFail()));
    }

    public function test_early_renewal_extends_from_the_existing_expiry(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create();
        $user->routers()->attach($router);

        $active = $this->grantSubscription($user, 3, $router);
        $pending = Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $router->getKey(),
            'type' => SubscriptionType::Monthly,
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $this->actingAs($admin);

        $renewed = app(SubscriptionService::class)->activate($user, $pending->type, router: $router);

        $this->assertSame(
            $active->expires_at->copy()->addDays(30)->toDateString(),
            $renewed->expires_at->toDateString(),
        );
        $this->assertSame('approved', $pending->fresh()->status);
    }

    public function test_renewal_reminder_job_is_scheduled_each_day(): void
    {
        $event = collect(app(Schedule::class)->events())->first(
            fn ($event): bool => str_contains((string) $event->description, SendSubscriptionRenewalRemindersJob::class),
        );

        $this->assertNotNull($event);
        $this->assertSame('0 8 * * *', $event->getExpression());
    }

    public function test_daily_reminder_job_notifies_once_per_day_for_expiring_subscriptions(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create(['name' => 'Reminder Router']);
        $user->routers()->attach($router);
        $expiring = $this->grantSubscription($user, 3, $router);

        $laterUser = User::factory()->create();
        $laterUser->assignRole('network-admin');
        $laterRouter = Router::factory()->create();
        $laterUser->routers()->attach($laterRouter);
        $this->grantSubscription($laterUser, 30, $laterRouter);

        $optedOut = User::factory()->create();
        $optedOut->assignRole('network-admin');
        $optedOut->forceFill(['notifications_enabled' => false])->save();
        $optedOutRouter = Router::factory()->create();
        $optedOut->routers()->attach($optedOutRouter);
        $optedOutSubscription = $this->grantSubscription($optedOut, 2, $optedOutRouter);

        app(SubscriptionReminderService::class)->sendDailyReminders();

        Queue::assertPushed(SendPushNotificationJob::class, 1);
        Queue::assertPushed(SendPushNotificationJob::class, function (SendPushNotificationJob $job) use ($user): bool {
            return $job->userIds === [$user->getKey()]
                && $job->data['kind'] === 'subscription_expiring'
                && $job->data['screen'] === 'subscription'
                && str_contains($job->body, '3 days')
                && str_contains($job->body, 'Reminder Router');
        });

        $this->assertSame('2026-12-01', $expiring->fresh()->metadata['renewal_reminder_sent_on']);
        $this->assertNull($optedOutSubscription->fresh()->metadata['renewal_reminder_sent_on'] ?? null);

        app(SubscriptionReminderService::class)->sendDailyReminders();

        Queue::assertPushed(SendPushNotificationJob::class, 1);
    }
}
