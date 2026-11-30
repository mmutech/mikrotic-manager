<?php

namespace Tests\Feature\Api;

use App\Contracts\RouterGateway;
use App\Enums\TransactionStatus;
use App\Enums\UserStatus;
use App\Jobs\ProvisionVoucherJob;
use App\Jobs\RevokeVoucherJob;
use App\Jobs\TestRouterConnectionJob;
use App\Models\Plan;
use App\Models\Router;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Voucher;
use App\Notifications\NetVouchNotification;
use App\Services\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_me_and_logout_with_sanctum_token(): void
    {
        $user = User::factory()->create([
            'email' => 'api-user@example.test',
            'password' => Hash::make('password123'),
        ]);

        $login = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password123',
            'device_name' => 'phpunit',
        ])->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.email', $user->email);

        $token = $login->json('data.token');

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.email', $user->email);

        $this->withToken($token)
            ->postJson('/api/v1/logout')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertUnauthorized();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_user_can_deactivate_own_account_and_all_of_its_tokens(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $other = User::factory()->create();

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;
        $secondToken = $user->createToken('phpunit-second', ['*'])->plainTextToken;
        $otherToken = $other->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->deleteJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('message', 'Account deactivated successfully.');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'status' => UserStatus::Inactive->value,
        ]);
        $this->assertNotSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseHas('users', [
            'id' => $other->id,
            'status' => UserStatus::Active->value,
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.account_deactivated',
            'actor_type' => $user->getMorphClass(),
            'actor_id' => $user->id,
        ]);

        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->withToken($secondToken)->getJson('/api/v1/me')->assertUnauthorized();
        $this->withToken($otherToken)->getJson('/api/v1/me')->assertOk();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertUnprocessable();
    }

    public function test_user_can_update_password_and_revoke_other_mobile_tokens(): void
    {
        $user = User::factory()->create([
            'email' => 'password-update@example.test',
            'password' => Hash::make('Currentpass1'),
            'must_change_password' => true,
        ]);
        $user->assignRole('super-admin');
        $other = User::factory()->create();

        $currentToken = $user->createToken('current-device', ['*'])->plainTextToken;
        $oldToken = $user->createToken('old-device', ['*'])->plainTextToken;
        $otherToken = $other->createToken('other-user', ['*'])->plainTextToken;

        $this->withToken($currentToken)
            ->putJson('/api/v1/me/password', [
                'current_password' => 'Currentpass1',
                'password' => 'Updatedpass1',
                'password_confirmation' => 'Updatedpass1',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Password updated successfully.')
            ->assertJsonPath('data.user.email', $user->email)
            ->assertJsonPath('data.user.must_change_password', false);

        $user->refresh();

        $this->assertTrue(Hash::check('Updatedpass1', (string) $user->password));
        $this->assertNotNull($user->password_changed_at);
        $this->assertFalse((bool) $user->must_change_password);
        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->assertDatabaseHas('personal_access_tokens', [
            'name' => 'current-device',
            'tokenable_id' => $user->id,
        ]);
        $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'old-device']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.password_changed',
            'actor_type' => $user->getMorphClass(),
            'actor_id' => $user->id,
        ]);

        $this->withToken($oldToken)->getJson('/api/v1/me')->assertUnauthorized();

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($currentToken)->getJson('/api/v1/me')->assertOk();

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($otherToken)->getJson('/api/v1/me')->assertOk();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'Currentpass1',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'Updatedpass1',
        ])->assertOk();
    }

    public function test_password_update_rejects_invalid_current_and_new_passwords(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Currentpass1'),
        ]);
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/me/password', [
                'current_password' => 'Wrongpass1',
                'password' => 'Updatedpass1',
                'password_confirmation' => 'Updatedpass1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        $this->withToken($token)
            ->putJson('/api/v1/me/password', [
                'current_password' => 'Currentpass1',
                'password' => 'weakpass',
                'password_confirmation' => 'weakpass',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->withToken($token)
            ->putJson('/api/v1/me/password', [
                'current_password' => 'Currentpass1',
                'password' => 'Updatedpass1',
                'password_confirmation' => 'Differentpass1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        $user->refresh();

        $this->assertTrue(Hash::check('Currentpass1', (string) $user->password));
        $this->assertNull($user->password_changed_at);
    }

    public function test_inactive_account_is_rejected_and_its_token_is_removed(): void
    {
        $user = User::factory()->create([
            'email' => 'inactive@example.test',
            'password' => Hash::make('password123'),
        ]);
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $user->forceFill(['status' => 'inactive'])->save();

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('error', 'account_inactive');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_subscription_routes_work_before_subscription_but_operations_do_not(): void
    {
        config()->set([
            'mmutech.subscription.prices.monthly' => 1000,
            'mmutech.subscription.prices.yearly' => 10000,
        ]);

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create();
        $user->routers()->attach($router);
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/subscription')
            ->assertOk()
            ->assertJsonPath('data.requires_subscription', true)
            ->assertJsonPath('data.has_active_subscription', false);

        $this->withToken($token)
            ->getJson('/api/v1/subscription/plans')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.value', 'monthly')
            ->assertJsonPath('data.0.price', 1000)
            ->assertJsonPath('data.1.value', 'yearly')
            ->assertJsonPath('data.1.price', 10000);

        $this->withToken($token)
            ->getJson('/api/v1/subscription/routers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $router->public_id);

        $this->withToken($token)
            ->postJson('/api/v1/subscription/request', [
                'type' => 'yearly',
                'router_id' => $router->public_id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.status', 'pending')
            ->assertJsonPath('data.subscription.type', 'yearly')
            ->assertJsonPath('data.subscription.type_label', 'Yearly')
            ->assertJsonPath('data.subscription.duration_days', 365)
            ->assertJsonPath('data.subscription.price', '10000.00')
            ->assertJsonPath('data.subscription.currency', 'NGN');

        $this->withToken($token)
            ->getJson('/api/v1/routers')
            ->assertForbidden()
            ->assertJsonPath('error', 'subscription_inactive');

        $this->grantSubscription($user, router: $router);

        $this->withToken($token)
            ->getJson('/api/v1/routers')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_subscription_request_picks_price_from_the_requested_plan(): void
    {
        Queue::fake();

        Setting::query()->create([
            'key' => 'subscription.price.monthly',
            'value' => '2500',
            'type' => 'float',
        ]);
        Setting::query()->create([
            'key' => 'subscription.price.yearly',
            'value' => '25000',
            'type' => 'float',
        ]);
        Setting::query()->create([
            'key' => 'subscription.currency',
            'value' => 'NGN',
            'type' => 'string',
        ]);

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create();
        $user->routers()->attach($router);
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/subscription/request', [
                'type' => 'yearly',
                'router_id' => $router->public_id,
                'price' => 1,
                'amount' => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.type', 'yearly')
            ->assertJsonPath('data.subscription.price', '25000.00')
            ->assertJsonPath('data.subscription.currency', 'NGN')
            ->assertJsonPath('data.plan.value', 'yearly')
            ->assertJsonPath('data.plan.price', 25000)
            ->assertJsonPath('data.plan.currency', 'NGN');

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $user->id,
            'router_id' => $router->id,
            'type' => 'yearly',
            'status' => 'pending',
            'amount' => '25000.00',
            'currency' => 'NGN',
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        Auth::guard('sanctum')->forgetUser();

        $this->withToken($admin->createToken('phpunit', ['*'])->plainTextToken)
            ->postJson("/api/v1/subscriptions/{$user->id}/approve")
            ->assertCreated()
            ->assertJsonPath('data.subscription.type', 'yearly')
            ->assertJsonPath('data.subscription.price', '25000.00')
            ->assertJsonPath('data.subscription.currency', 'NGN');
    }

    public function test_approved_subscription_is_scoped_to_the_requested_router(): void
    {
        Queue::fake();

        $agent = User::factory()->create();
        $agent->assignRole('sales-agent');
        $selectedRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $agent->routers()->attach([$selectedRouter->id, $otherRouter->id]);
        $token = $agent->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/subscription/request', [
                'type' => 'monthly',
                'router_id' => $selectedRouter->public_id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.router_id', $selectedRouter->id)
            ->assertJsonPath('data.router.public_id', $selectedRouter->public_id);

        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        Auth::guard('sanctum')->forgetUser();

        $this->withToken($admin->createToken('phpunit', ['*'])->plainTextToken)
            ->postJson("/api/v1/subscriptions/{$agent->id}/approve")
            ->assertCreated()
            ->assertJsonPath('data.subscription.router_id', $selectedRouter->id);

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($token)
            ->getJson('/api/v1/routers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $selectedRouter->public_id);

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$otherRouter->public_id)
            ->assertForbidden();
    }

    public function test_admin_can_view_approve_and_reject_subscription_requests(): void
    {
        config()->set([
            'mmutech.subscription.prices.monthly' => 1200,
            'mmutech.subscription.prices.yearly' => 12000,
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $token = $admin->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/subscriptions/prices', ['monthly' => 1500, 'yearly' => 15000])
            ->assertOk()
            ->assertJsonPath('data.0.price', 1500)
            ->assertJsonPath('data.1.price', 15000);

        $approvalRouter = Router::factory()->create();

        $approveUser = User::factory()->create(['name' => 'A Requester']);
        $approveUser->assignRole('network-admin');
        $pendingApprove = Subscription::factory()->pending()->create([
            'user_id' => $approveUser->id,
            'router_id' => $approvalRouter->getKey(),
        ]);

        $rejectUser = User::factory()->create(['name' => 'B Requester']);
        $rejectUser->assignRole('network-admin');
        $pendingReject = Subscription::factory()->pending()->create(['user_id' => $rejectUser->id]);

        $salesRequester = User::factory()->create(['name' => 'D Sales Requester']);
        $salesRequester->assignRole('sales-agent');
        $pendingSales = Subscription::factory()->pending()->yearly()->create([
            'user_id' => $salesRequester->id,
            'router_id' => $approvalRouter->getKey(),
        ]);

        $approvedUser = User::factory()->create(['name' => 'C Approved']);
        $approvedUser->assignRole('network-admin');
        Subscription::factory()->create([
            'user_id' => $approvedUser->id,
            'status' => 'approved',
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/subscriptions/requests')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonFragment(['email' => $approveUser->email])
            ->assertJsonFragment(['email' => $rejectUser->email])
            ->assertJsonFragment(['email' => $salesRequester->email]);

        $this->withToken($token)
            ->getJson('/api/v1/subscriptions/requests?type=yearly')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', $salesRequester->email);

        $this->withToken($token)
            ->getJson('/api/v1/subscriptions/requests?status=approved')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', $approvedUser->email);

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$approveUser->id}/approve", [
                'router_id' => $approvalRouter->public_id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.router_id', $approvalRouter->getKey());

        $this->assertSame('approved', $pendingApprove->fresh()->status);
        $this->assertTrue($approveUser->fresh()->hasActiveSubscription());

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$salesRequester->id}/approve", [
                'router_id' => $approvalRouter->public_id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.type', 'yearly')
            ->assertJsonPath('data.subscription.duration_days', 365)
            ->assertJsonPath('data.subscription.price', '15000.00');

        $this->assertSame('approved', $pendingSales->fresh()->status);
        $this->assertTrue($salesRequester->fresh()->hasActiveSubscription());

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$rejectUser->id}/reject")
            ->assertOk()
            ->assertJsonPath('data.rejected', 1);

        $this->assertSame('rejected', $pendingReject->fresh()->status);

        $this->withToken($token)
            ->getJson('/api/v1/subscriptions/requests')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $activatedUser = User::factory()->create(['name' => 'D Activated']);
        $activatedUser->assignRole('network-admin');
        $activationRouter = Router::factory()->create();

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$activatedUser->id}/activate", [
                'type' => 'yearly',
                'router_id' => $activationRouter->public_id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.type', 'yearly')
            ->assertJsonPath('data.subscription.plan', 'yearly')
            ->assertJsonPath('data.subscription.duration_days', 365)
            ->assertJsonPath('data.subscription.price', '15000.00');

        $networkAdmin = User::factory()->create();
        $networkAdmin->assignRole('network-admin');
        $networkToken = $networkAdmin->createToken('phpunit', ['*'])->plainTextToken;

        // Sanctum caches the resolved user on the guard between test requests.
        Auth::guard('sanctum')->forgetUser();

        $this->withToken($networkToken)
            ->getJson('/api/v1/subscriptions/requests')
            ->assertForbidden();

        $this->withToken($networkToken)
            ->putJson('/api/v1/subscriptions/prices', ['monthly' => 1, 'yearly' => 1])
            ->assertForbidden();
    }

    public function test_network_admin_manages_only_assigned_routers_and_own_subscription(): void
    {
        Queue::fake();

        $networkAdmin = User::factory()->create();
        $networkAdmin->assignRole('network-admin');

        $assignedRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $networkAdmin->routers()->attach($assignedRouter);
        $this->grantSubscription($networkAdmin, router: $assignedRouter);

        $token = $networkAdmin->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/subscription')
            ->assertOk()
            ->assertJsonPath('data.requires_subscription', true)
            ->assertJsonPath('data.has_active_subscription', true);

        $this->withToken($token)
            ->getJson('/api/v1/routers')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$assignedRouter->public_id)
            ->assertOk()
            ->assertJsonPath('meta.can_test', true);

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$otherRouter->public_id)
            ->assertForbidden();

        $this->withToken($token)
            ->postJson('/api/v1/routers/'.$assignedRouter->public_id.'/test')
            ->assertAccepted();

        Queue::assertPushed(TestRouterConnectionJob::class, 1);

        $this->withToken($token)
            ->postJson('/api/v1/routers/'.$otherRouter->public_id.'/test')
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/reports')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/subscriptions/requests')
            ->assertForbidden();

        $target = User::factory()->create();
        $target->assignRole('network-admin');

        $this->withToken($token)
            ->postJson('/api/v1/subscriptions/'.$target->id.'/activate', [
                'days' => 30,
                'amount' => 0,
                'plan' => 'basic',
            ])
            ->assertForbidden();
    }

    public function test_sales_agent_requires_subscription_and_only_runs_the_voucher_workflow(): void
    {
        Queue::fake();

        $agent = User::factory()->create();
        $agent->assignRole('sales-agent');
        $token = $agent->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/subscription')
            ->assertOk()
            ->assertJsonPath('data.requires_subscription', true)
            ->assertJsonPath('data.has_active_subscription', false);

        $this->withToken($token)
            ->getJson('/api/v1/routers')
            ->assertForbidden()
            ->assertJsonPath('error', 'subscription_inactive');

        $this->grantSubscription($agent);

        $assignedRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $agent->routers()->attach($assignedRouter);

        $plan = Plan::factory()->create([
            'router_id' => $assignedRouter->id,
            'price' => 1500,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        $plan->profileMappings()->create([
            'router_id' => $assignedRouter->id,
            'hotspot_profile' => 'default',
        ]);
        $otherPlan = Plan::factory()->create([
            'router_id' => $otherRouter->id,
            'price' => 9000,
            'currency' => 'NGN',
        ]);
        $otherVoucher = Voucher::factory()->create([
            'router_id' => $otherRouter->id,
            'plan_id' => $otherPlan->id,
        ]);

        $gateway = $this->mock(RouterGateway::class);
        $gateway->shouldReceive('activeHotspotSessions')->andReturn([]);
        $gateway->shouldReceive('hotspotUserProfiles')->andReturn([[
            'id' => '*1',
            'name' => 'default',
            'rate_limit' => '2M/4M',
            'shared_users' => '1',
        ]]);

        $this->withToken($token)
            ->getJson('/api/v1/routers')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$assignedRouter->public_id)
            ->assertOk()
            ->assertJsonPath('meta.can_test', false);

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$otherRouter->public_id)
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$assignedRouter->public_id.'/hotspot-profiles')
            ->assertOk();

        $this->withToken($token)
            ->postJson('/api/v1/routers/'.$assignedRouter->public_id.'/test')
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/plans')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withToken($token)
            ->getJson('/api/v1/plans/'.$plan->public_id)
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/plans/'.$otherPlan->public_id)
            ->assertForbidden();

        $this->withToken($token)
            ->postJson('/api/v1/plans', [
                'router_id' => $assignedRouter->public_id,
                'name' => 'Not allowed',
                'hotspot_profile' => 'default',
                'price' => 0,
                'currency' => 'NGN',
                'is_unlimited' => true,
                'time_allowance_seconds' => 0,
                'is_active' => true,
            ])
            ->assertForbidden();

        $generated = $this->withToken($token)
            ->postJson('/api/v1/vouchers/generate', [
                'router_id' => $assignedRouter->public_id,
                'plan_id' => $plan->public_id,
                'quantity' => 2,
                'prefix' => 'AGENT',
            ])
            ->assertCreated();

        $voucher = $generated->json('data.0');

        $this->withToken($token)
            ->getJson('/api/v1/vouchers')
            ->assertOk()
            ->assertJsonFragment(['public_id' => $voucher['public_id']])
            ->assertJsonMissing(['public_id' => $otherVoucher->public_id]);

        Voucher::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $plan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);
        Voucher::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $plan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);
        Voucher::factory()->create([
            'router_id' => $otherRouter->id,
            'plan_id' => $otherPlan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);
        Voucher::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $plan->id,
            'provisioning_status' => 'failed',
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/stats')
            ->assertOk()
            ->assertJsonPath('data.period', 'today')
            ->assertJsonPath('data.total', 5)
            ->assertJsonPath('data.revenue.period', 'today')
            ->assertJsonPath('data.revenue.total_amount', 3000)
            ->assertJsonPath('data.revenue.voucher_count', 2)
            ->assertJsonPath('data.revenue.by_currency.0.currency', 'NGN')
            ->assertJsonPath('data.revenue.by_currency.0.amount', 3000);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/'.$voucher['public_id'])
            ->assertOk()
            ->assertJsonPath('data.can_be_printed', false)
            ->assertJsonPath('data.actions.print', false)
            ->assertJsonPath('data.actions.provision', true)
            ->assertJsonPath('data.actions.revoke', true);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/'.$otherVoucher->public_id)
            ->assertForbidden();

        $this->withToken($token)
            ->postJson('/api/v1/vouchers/'.$voucher['public_id'].'/provision')
            ->assertOk()
            ->assertJsonPath('message', 'Provisioning queued.');

        Queue::assertPushed(ProvisionVoucherJob::class, 1);

        $this->withToken($token)
            ->postJson('/api/v1/vouchers/'.$voucher['public_id'].'/revoke')
            ->assertOk()
            ->assertJsonPath('message', 'Revocation queued.');

        Queue::assertPushed(RevokeVoucherJob::class, 1);

        $this->withToken($token)
            ->getJson('/api/v1/reports')
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/router-status')
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/subscriptions/requests')
            ->assertForbidden();
    }

    public function test_voucher_stats_period_filters_vouchers_and_revenue(): void
    {
        $this->travelTo(Carbon::parse('2026-11-28 12:00:00'));

        $agent = User::factory()->create();
        $agent->assignRole('sales-agent');
        $this->grantSubscription($agent);

        $router = Router::factory()->create();
        $agent->routers()->attach($router);

        $plan = Plan::factory()->create([
            'router_id' => $router->id,
            'price' => 1500,
            'currency' => 'NGN',
            'is_active' => true,
        ]);

        foreach (['2026-11-28 09:00:00', '2026-11-25 09:00:00', '2026-11-05 09:00:00', '2026-10-01 09:00:00'] as $date) {
            Voucher::factory()->create([
                'router_id' => $router->id,
                'plan_id' => $plan->id,
                'provisioning_status' => 'provisioned',
                'lifecycle_status' => 'active',
                'created_at' => Carbon::parse($date),
            ]);
        }

        Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'provisioning_status' => 'failed',
            'created_at' => Carbon::parse('2026-11-28 10:00:00'),
        ]);

        $token = $agent->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/stats?period=today')
            ->assertOk()
            ->assertJsonPath('data.period', 'today')
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.revenue.total_amount', 1500)
            ->assertJsonPath('data.revenue.voucher_count', 1);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/stats?period=week')
            ->assertOk()
            ->assertJsonPath('data.period', 'week')
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.revenue.total_amount', 3000)
            ->assertJsonPath('data.revenue.voucher_count', 2);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/stats?period=month')
            ->assertOk()
            ->assertJsonPath('data.period', 'month')
            ->assertJsonPath('data.total', 4)
            ->assertJsonPath('data.revenue.total_amount', 4500)
            ->assertJsonPath('data.revenue.voucher_count', 3);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/stats?period=last_month')
            ->assertOk()
            ->assertJsonPath('data.period', 'last_month')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.revenue.total_amount', 1500)
            ->assertJsonPath('data.revenue.voucher_count', 1);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/stats?period=all')
            ->assertOk()
            ->assertJsonPath('data.period', 'all')
            ->assertJsonPath('data.total', 5)
            ->assertJsonPath('data.revenue.total_amount', 6000)
            ->assertJsonPath('data.revenue.voucher_count', 4);

        $this->travelBack();
    }

    public function test_voucher_stats_router_filter_scopes_counts_and_revenue(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole('sales-agent');
        $this->grantSubscription($agent);

        $firstRouter = Router::factory()->create();
        $secondRouter = Router::factory()->create();
        $agent->routers()->attach([$firstRouter->id, $secondRouter->id]);

        $firstPlan = Plan::factory()->create([
            'router_id' => $firstRouter->id,
            'price' => 1500,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        $secondPlan = Plan::factory()->create([
            'router_id' => $secondRouter->id,
            'price' => 2500,
            'currency' => 'NGN',
            'is_active' => true,
        ]);

        foreach (range(1, 2) as $index) {
            Voucher::factory()->create([
                'router_id' => $firstRouter->id,
                'plan_id' => $firstPlan->id,
                'provisioning_status' => 'provisioned',
                'lifecycle_status' => 'active',
            ]);
        }

        Voucher::factory()->create([
            'router_id' => $secondRouter->id,
            'plan_id' => $secondPlan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);

        $token = $agent->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/stats?period=all&router='.$firstRouter->public_id)
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.revenue.total_amount', 3000)
            ->assertJsonPath('data.revenue.voucher_count', 2);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/stats?period=all&router='.$secondRouter->public_id)
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.revenue.total_amount', 2500)
            ->assertJsonPath('data.revenue.voucher_count', 1);
    }

    public function test_overview_revenue_sums_active_voucher_plan_prices_by_visible_router(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $this->grantSubscription($admin);

        $manager = User::factory()->create();
        $manager->assignRole('network-admin');
        $this->grantSubscription($manager);

        $assignedRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $manager->routers()->attach($assignedRouter);

        $assignedPlan = Plan::factory()->create([
            'router_id' => $assignedRouter->id,
            'price' => 1500,
            'currency' => 'NGN',
        ]);
        $otherPlan = Plan::factory()->create([
            'router_id' => $otherRouter->id,
            'price' => 2500,
            'currency' => 'NGN',
        ]);
        $pendingPlan = Plan::factory()->create([
            'router_id' => $assignedRouter->id,
            'price' => 9999,
            'currency' => 'NGN',
        ]);

        Voucher::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $assignedPlan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);
        Voucher::factory()->create([
            'router_id' => $otherRouter->id,
            'plan_id' => $otherPlan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);
        Voucher::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $pendingPlan->id,
            'provisioning_status' => 'pending',
            'lifecycle_status' => 'pending',
        ]);

        Transaction::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $assignedPlan->id,
            'currency' => 'NGN',
            'amount' => 7777,
            'status' => TransactionStatus::Paid->value,
        ]);

        $this->withToken($admin->createToken('phpunit', ['*'])->plainTextToken)
            ->getJson('/api/v1/reports')
            ->assertOk()
            ->assertJsonPath('data.revenue.period', 'all')
            ->assertJsonPath('data.revenue.total_amount', 4000)
            ->assertJsonPath('data.revenue.voucher_count', 2)
            ->assertJsonPath('data.revenue.by_currency.0.vouchers', 2);

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($manager->createToken('phpunit', ['*'])->plainTextToken)
            ->getJson('/api/v1/reports')
            ->assertOk()
            ->assertJsonPath('data.revenue.total_amount', 1500)
            ->assertJsonPath('data.revenue.voucher_count', 1);
    }

    public function test_report_router_filter_scopes_vouchers_and_revenue(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $this->grantSubscription($admin);

        $manager = User::factory()->create();
        $manager->assignRole('network-admin');
        $this->grantSubscription($manager);

        $assignedRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $manager->routers()->attach($assignedRouter);

        $assignedPlan = Plan::factory()->create([
            'router_id' => $assignedRouter->id,
            'price' => 1500,
            'currency' => 'NGN',
        ]);
        $otherPlan = Plan::factory()->create([
            'router_id' => $otherRouter->id,
            'price' => 2500,
            'currency' => 'NGN',
        ]);
        $pendingPlan = Plan::factory()->create([
            'router_id' => $assignedRouter->id,
            'price' => 9999,
            'currency' => 'NGN',
        ]);

        Voucher::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $assignedPlan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);
        Voucher::factory()->create([
            'router_id' => $otherRouter->id,
            'plan_id' => $otherPlan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);

        Transaction::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $assignedPlan->id,
            'currency' => 'NGN',
            'amount' => 1500,
            'status' => TransactionStatus::Paid->value,
        ]);
        Transaction::factory()->create([
            'router_id' => $otherRouter->id,
            'plan_id' => $otherPlan->id,
            'currency' => 'NGN',
            'amount' => 2500,
            'status' => TransactionStatus::Paid->value,
        ]);
        Voucher::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $pendingPlan->id,
            'provisioning_status' => 'pending',
        ]);

        $adminToken = $admin->createToken('phpunit', ['*'])->plainTextToken;
        $managerToken = $manager->createToken('phpunit', ['*'])->plainTextToken;

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($adminToken)
            ->getJson('/api/v1/reports/vouchers')
            ->assertOk()
            ->assertJsonPath('data.total', 3);

        $this->withToken($adminToken)
            ->getJson('/api/v1/reports/revenue')
            ->assertOk()
            ->assertJsonPath('data.total_amount', 4000)
            ->assertJsonPath('data.voucher_count', 2);

        $this->withToken($adminToken)
            ->getJson('/api/v1/reports/vouchers?router='.$assignedRouter->public_id)
            ->assertOk()
            ->assertJsonPath('data.total', 2);

        $this->withToken($adminToken)
            ->getJson('/api/v1/reports/revenue?router='.$assignedRouter->public_id)
            ->assertOk()
            ->assertJsonPath('data.total_amount', 1500)
            ->assertJsonPath('data.voucher_count', 1);

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($managerToken)
            ->getJson('/api/v1/reports/vouchers')
            ->assertOk()
            ->assertJsonPath('data.total', 2);

        $this->withToken($managerToken)
            ->getJson('/api/v1/reports/revenue')
            ->assertOk()
            ->assertJsonPath('data.total_amount', 1500)
            ->assertJsonPath('data.voucher_count', 1);

        $this->withToken($managerToken)
            ->getJson('/api/v1/reports/vouchers?router='.$otherRouter->public_id)
            ->assertNotFound();
    }

    public function test_push_tokens_can_be_registered_reassigned_and_removed(): void
    {
        $user = User::factory()->create();
        $this->grantSubscription($user);
        $token = 'ExponentPushToken[device-123]';

        $this->withToken($user->createToken('phpunit', ['*'])->plainTextToken)
            ->postJson('/api/v1/push-tokens', [
                'token' => $token,
                'platform' => 'android',
                'device_name' => 'Pixel',
            ])
            ->assertCreated()
            ->assertJsonPath('data.platform', 'android');

        $this->assertDatabaseHas('push_tokens', [
            'user_id' => $user->id,
            'token' => $token,
            'platform' => 'android',
        ]);

        $other = User::factory()->create();
        $this->grantSubscription($other);
        $otherToken = $other->createToken('phpunit', ['*'])->plainTextToken;

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($otherToken)
            ->postJson('/api/v1/push-tokens', [
                'token' => $token,
                'platform' => 'ios',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('push_tokens', [
            'user_id' => $other->id,
            'token' => $token,
            'platform' => 'ios',
        ]);

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($user->createToken('phpunit', ['*'])->plainTextToken)
            ->deleteJson('/api/v1/push-tokens', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('data.deleted', 0);

        $this->assertDatabaseHas('push_tokens', ['user_id' => $other->id, 'token' => $token]);

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($otherToken)
            ->deleteJson('/api/v1/push-tokens', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('data.deleted', 1);

        $this->assertDatabaseMissing('push_tokens', ['token' => $token]);
    }

    public function test_push_notification_service_sends_payload_and_prunes_invalid_tokens(): void
    {
        Http::fake([
            'https://exp.host/*' => Http::response([
                'data' => [
                    'errors' => [[
                        'code' => 'E_DEVICE_NOT_REGISTERED',
                        'message' => 'Device not registered.',
                        'details' => [
                            'error' => 'DeviceNotRegistered',
                            'expoPushToken' => 'ExponentPushToken[stale]',
                        ],
                    ]],
                ],
            ]),
        ]);

        $user = User::factory()->create();
        $user->pushTokens()->create(['token' => 'ExponentPushToken[fresh]', 'platform' => 'ios']);
        $user->pushTokens()->create(['token' => 'ExponentPushToken[stale]', 'platform' => 'android']);

        app(PushNotificationService::class)->sendToUser(
            $user,
            'Voucher ready',
            'Your voucher is provisioned.',
            ['screen' => 'vouchers', 'kind' => 'voucher_provisioned'],
        );

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request): bool {
            $messages = $request['messages'] ?? [];

            return count($messages) === 2
                && ($messages[0]['title'] ?? null) === 'Voucher ready'
                && ($messages[0]['data']['screen'] ?? null) === 'vouchers';
        });

        $this->assertDatabaseHas('push_tokens', ['token' => 'ExponentPushToken[fresh]']);
        $this->assertDatabaseMissing('push_tokens', ['token' => 'ExponentPushToken[stale]']);
    }

    public function test_notifications_are_scoped_and_can_be_marked_read(): void
    {
        $user = User::factory()->create();
        $this->grantSubscription($user);
        $other = User::factory()->create();
        $this->grantSubscription($other);

        $user->notify(new NetVouchNotification('First alert', 'First body', 'subscription_activated', [
            'screen' => 'subscription',
        ]));
        $user->notify(new NetVouchNotification('Second alert', 'Second body', 'voucher_provisioned'));
        $other->notify(new NetVouchNotification('Private alert', 'Other body'));

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.unread', 2)
            ->assertJsonFragment(['title' => 'First alert'])
            ->assertJsonFragment(['title' => 'Second alert'])
            ->assertJsonMissing(['title' => 'Private alert']);

        $this->withToken($token)
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $notificationId = (string) $user->notifications()->first()->id;

        $this->withToken($token)
            ->postJson("/api/v1/notifications/{$notificationId}/read")
            ->assertOk()
            ->assertJsonPath('data.is_read', true);

        $this->withToken($token)
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.count', 1);

        $this->withToken($token)
            ->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 1);

        $this->withToken($token)
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.count', 0);

        Auth::guard('sanctum')->forgetUser();

        $this->withToken($other->createToken('phpunit', ['*'])->plainTextToken)
            ->postJson("/api/v1/notifications/{$notificationId}/read")
            ->assertNotFound();
    }

    public function test_notification_preference_is_persisted_and_exposed_on_me(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.notifications_enabled', true);

        $this->withToken($token)
            ->putJson('/api/v1/notifications/preferences', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.notifications_enabled', false);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'notifications_enabled' => false,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.notifications_enabled', false);
    }

    public function test_voucher_generation_show_live_usage_and_unsupported_fields(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('super-admin');

        $router = Router::factory()->create();
        $plan = Plan::factory()->create([
            'router_id' => $router->id,
            'time_allowance_seconds' => 0,
        ]);
        $plan->profileMappings()->create([
            'router_id' => $router->id,
            'hotspot_profile' => 'default',
        ]);

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/vouchers/generate', [
            'router_id' => $router->public_id,
            'plan_id' => $plan->public_id,
            'quantity' => 2,
            'prefix' => 'TEST',
        ])->assertCreated();

        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.time_allowance_seconds', 0);

        $username = $response->json('data.0.username');
        $publicId = $response->json('data.0.public_id');

        $this->assertStringStartsWith('TEST-', $username);
        $this->assertDatabaseCount('vouchers', 2);

        $this->withToken($token)
            ->getJson('/api/v1/plans/'.$plan->public_id)
            ->assertOk()
            ->assertJsonPath('data.connected_time_label', 'No maximum time limit');

        $this->mock(RouterGateway::class)
            ->shouldReceive('activeHotspotSessions')
            ->twice()
            ->andReturn([[
                'username' => $username,
                'connected_seconds' => 65,
                'total_bytes' => 2048,
            ]]);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/'.$publicId)
            ->assertOk()
            ->assertJsonPath('data.username', $username)
            ->assertJsonPath('data.connected_time', '1m 5s')
            ->assertJsonPath('data.consumption', '2.0 KB')
            ->assertJsonPath('data.live_usage.status', 'connected');

        $this->withToken($token)
            ->postJson('/api/v1/vouchers/'.$publicId.'/provision')
            ->assertOk()
            ->assertJsonPath('message', 'Provisioning queued.');

        $this->assertDatabaseHas('vouchers', [
            'id' => $response->json('data.0.id'),
            'provisioning_status' => 'queued',
        ]);

        $this->withToken($token)->postJson('/api/v1/vouchers/generate', [
            'router_id' => $router->public_id,
            'plan_id' => $plan->public_id,
            'quantity' => 1,
            'login_address' => '10.0.0.1',
        ])->assertStatus(422)->assertJsonValidationErrors('login_address');

        $this->withToken($token)->postJson('/api/v1/vouchers/generate', [
            'router_id' => $router->public_id,
            'plan_id' => $plan->public_id,
            'quantity' => 1,
            'connected_time_allowance' => 3600,
        ])->assertStatus(422)->assertJsonValidationErrors('connected_time_allowance');
    }

    public function test_bulk_provision_and_revoke_accept_public_ids_and_queue_tracked_jobs(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $router = Router::factory()->create();
        $plan = Plan::factory()->create(['router_id' => $router->id]);

        $pending = Voucher::factory()->count(2)->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'lifecycle_status' => 'pending',
            'provisioning_status' => 'pending',
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/vouchers/provision', [
                'voucher_ids' => $pending->pluck('public_id')->all(),
            ])
            ->assertAccepted()
            ->assertJsonPath('data.requested', 2)
            ->assertJsonPath('data.queued', 2)
            ->assertJsonPath('data.skipped', 0);

        Queue::assertPushed(ProvisionVoucherJob::class, 2);

        Queue::fake();

        $provisioned = Voucher::factory()->count(2)->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'lifecycle_status' => 'active',
            'provisioning_status' => 'provisioned',
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/vouchers/revoke', [
                'voucher_ids' => $provisioned->pluck('public_id')->all(),
            ])
            ->assertAccepted()
            ->assertJsonPath('data.requested', 2)
            ->assertJsonPath('data.queued', 2)
            ->assertJsonPath('data.skipped', 0);

        Queue::assertPushed(RevokeVoucherJob::class, 2);
    }

    public function test_non_admin_sees_only_assigned_router_vouchers(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        $networkAdmin = User::factory()->create();
        $networkAdmin->assignRole('network-admin');

        $assignedRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $networkAdmin->routers()->attach($assignedRouter);
        $this->grantSubscription($networkAdmin, router: $assignedRouter);

        $assignedPlan = Plan::factory()->create(['router_id' => $assignedRouter->id]);
        $otherPlan = Plan::factory()->create(['router_id' => $otherRouter->id]);

        $assignedVoucher = Voucher::factory()->create([
            'router_id' => $assignedRouter->id,
            'plan_id' => $assignedPlan->id,
        ]);
        $otherVoucher = Voucher::factory()->create([
            'router_id' => $otherRouter->id,
            'plan_id' => $otherPlan->id,
        ]);

        $this->mock(RouterGateway::class)
            ->shouldReceive('activeHotspotSessions')
            ->andReturn([]);

        $token = $networkAdmin->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/vouchers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $assignedVoucher->public_id);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/'.$otherVoucher->public_id)
            ->assertForbidden();

        $this->assertNotSame($assignedVoucher->id, $otherVoucher->id);
        $this->assertTrue($admin->isSuperAdmin());
    }

    public function test_voucher_connection_status_uses_live_router_session_data(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create();
        $plan = Plan::factory()->create(['router_id' => $router->id]);
        $voucher = Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'username' => 'LIVE-USER',
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);

        $this->mock(RouterGateway::class)
            ->shouldReceive('activeHotspotSessions')
            ->twice()
            ->with(
                \Mockery::on(fn (Router $gatewayRouter): bool => $gatewayRouter->host === $router->host
                    && $gatewayRouter->rest_port === $router->rest_port
                    && $gatewayRouter->api_username === $router->api_username
                    && $gatewayRouter->api_password === $router->api_password),
                $this->isType('string'),
            )
            ->andReturn([[
                'username' => 'LIVE-USER',
                'connected_seconds' => 120,
                'total_bytes' => 2048,
            ]]);

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/vouchers')
            ->assertOk()
            ->assertJsonPath('data.0.public_id', $voucher->public_id)
            ->assertJsonPath('data.0.connection_status', 'connected')
            ->assertJsonPath('data.0.connection_label', 'Connected')
            ->assertJsonPath('data.0.connected_time', '2m 0s')
            ->assertJsonPath('data.0.consumption', '2.0 KB');

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/'.$voucher->public_id)
            ->assertOk()
            ->assertJsonPath('data.connection_status', 'connected')
            ->assertJsonPath('data.connection_label', 'Connected');
    }

    public function test_voucher_list_accepts_comma_separated_lifecycle_filter(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create();
        $plan = Plan::factory()->create(['router_id' => $router->id]);

        $pending = Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'lifecycle_status' => 'pending',
            'provisioning_status' => 'pending',
        ]);
        $available = Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'lifecycle_status' => 'available',
            'provisioning_status' => 'provisioned',
        ]);
        $active = Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'lifecycle_status' => 'active',
            'provisioning_status' => 'provisioned',
        ]);
        $expired = Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'lifecycle_status' => 'expired',
            'provisioning_status' => 'provisioned',
        ]);

        $this->mock(RouterGateway::class)
            ->shouldReceive('activeHotspotSessions')
            ->andReturn([]);

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/vouchers?lifecycle=pending,available')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['public_id' => $pending->public_id])
            ->assertJsonFragment(['public_id' => $available->public_id])
            ->assertJsonMissing(['public_id' => $active->public_id])
            ->assertJsonMissing(['public_id' => $expired->public_id]);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers?lifecycle=active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment(['public_id' => $active->public_id]);
    }

    public function test_hotspot_profile_discovery_does_not_queue_router_jobs_but_test_does(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('super-admin');

        $router = Router::factory()->create();
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->mock(RouterGateway::class)
            ->shouldReceive('hotspotUserProfiles')
            ->once()
            ->andReturn([[
                'id' => '*1',
                'name' => 'profile-1',
                'rate_limit' => '2M/4M',
                'shared_users' => '1',
            ]]);

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$router->public_id.'/hotspot-profiles')
            ->assertOk()
            ->assertJsonPath('data.profiles.0.name', 'profile-1')
            ->assertJsonPath('data.profiles.0.upload_speed_kbps', 2000)
            ->assertJsonPath('data.profiles.0.download_speed_kbps', 4000);

        Queue::assertNothingPushed();

        $this->withToken($token)
            ->postJson('/api/v1/routers/'.$router->public_id.'/test')
            ->assertAccepted()
            ->assertJsonPath('data.status', 'queued');

        $this->assertDatabaseHas('router_jobs', [
            'router_id' => $router->id,
            'type' => 'test_connection',
            'status' => 'queued',
        ]);
    }

    public function test_revenue_report_uses_active_vouchers_not_transactions_or_other_lifecycle_states(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');

        $router = Router::factory()->create();
        $plan = Plan::factory()->create([
            'router_id' => $router->id,
            'price' => 1500,
            'currency' => 'NGN',
        ]);
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'active',
        ]);
        Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'provisioning_status' => 'provisioned',
            'lifecycle_status' => 'available',
        ]);
        Voucher::factory()->create([
            'router_id' => $router->id,
            'plan_id' => $plan->id,
            'provisioning_status' => 'pending',
            'lifecycle_status' => 'pending',
        ]);

        // Paid transactions and non-active vouchers are not the revenue source for the Revenue tab.
        Transaction::factory()->create([
            'router_id' => $router->id,
            'status' => TransactionStatus::Paid->value,
            'amount' => 9000,
            'currency' => 'NGN',
            'paid_at' => now(),
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/reports/revenue')
            ->assertOk()
            ->assertJsonPath('data.voucher_count', 1)
            ->assertJsonPath('data.total_amount', 1500);
    }
}
