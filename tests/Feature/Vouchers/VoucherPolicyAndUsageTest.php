<?php

namespace Tests\Feature\Vouchers;

use App\Enums\ProvisioningStatus;
use App\Enums\VoucherLifecycleStatus;
use App\Models\AuditLog;
use App\Models\HotspotSession;
use App\Models\Plan;
use App\Models\Router;
use App\Models\RouterPlanProfile;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherUsage;
use App\Services\AuditLogger;
use App\Services\RouterApiRecorder;
use App\Services\RouterConnectionFactory;
use App\Services\Vouchers\VoucherGenerationService;
use App\Services\Vouchers\VoucherValiditySyncService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Mivo\MikrotikRos7\Client;
use Mivo\MikrotikRos7\Exceptions\MikrotikException;
use Tests\TestCase;

class VoucherPolicyAndUsageTest extends TestCase
{
    use RefreshDatabase;

    public function test_generation_snapshots_the_activation_policy_alongside_other_validity_rules(): void
    {
        $router = Router::factory()->create();
        $plan = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'validity_seconds' => 7200,
            'validity_starts' => 'first_use',
            'activation_policy' => 'manual',
            'expiry_policy' => 'calendar',
        ]);
        RouterPlanProfile::query()->create([
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'hotspot_profile' => 'default',
        ]);
        $user = User::factory()->create();
        $user->givePermissionTo(Permissions::VOUCHERS_GENERATE);
        $user->routers()->attach($router);

        $vouchers = app(VoucherGenerationService::class)->generate($user, [
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'quantity' => 1,
        ]);

        $voucher = $vouchers->first();
        $this->assertSame(VoucherLifecycleStatus::Pending, $voucher->lifecycle_status);
        $this->assertSame(ProvisioningStatus::Pending, $voucher->provisioning_status);
        $this->assertSame('manual', $voucher->activation_policy);
        $this->assertSame('first_use', $voucher->validity_starts);
        $this->assertSame('calendar', $voucher->expiry_policy);
        $this->assertSame('manual', $voucher->activationPolicy());
        $this->assertFalse($voucher->shouldActivateOnFirstUse());
    }

    public function test_missing_activation_policy_falls_back_to_auto_activation(): void
    {
        $voucher = Voucher::factory()->create();
        $voucher->offsetUnset('activation_policy');

        $this->assertSame('auto', $voucher->activationPolicy());
        $this->assertTrue($voucher->shouldActivateOnFirstUse());
    }

    public function test_purchase_validity_is_snapshotted_at_generation_and_not_moved_by_first_use(): void
    {
        $router = Router::factory()->create();
        $plan = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'validity_seconds' => 3600,
            'validity_starts' => 'purchase',
            'activation_policy' => 'auto',
            'expiry_policy' => 'calendar',
        ]);
        RouterPlanProfile::query()->create([
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'hotspot_profile' => 'default',
        ]);

        $voucher = app(VoucherGenerationService::class)->generate(null, [
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'quantity' => 1,
        ])->first();

        $this->assertNotNull($voucher->expires_at);
        $originalExpiry = $voucher->expires_at->toIso8601String();

        $voucher->update(['provisioning_status' => ProvisioningStatus::Provisioned]);
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('get')
            ->with('/rest/ip/hotspot/active')
            ->willReturn([['.id' => '*1', 'user' => $voucher->username]]);

        $this->syncService($router, $client)->sync();

        $voucher = $voucher->fresh();
        $this->assertSame(VoucherLifecycleStatus::Active, $voucher->lifecycle_status);
        $this->assertNotNull($voucher->first_used_at);
        $this->assertSame($originalExpiry, $voucher->expires_at->toIso8601String());
    }

    public function test_rolling_expiry_policy_never_sets_a_fixed_expiry(): void
    {
        $router = Router::factory()->create();
        $plan = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'validity_seconds' => 3600,
            'validity_starts' => 'first_use',
            'activation_policy' => 'auto',
            'expiry_policy' => 'rolling',
        ]);
        RouterPlanProfile::query()->create([
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'hotspot_profile' => 'default',
        ]);

        $voucher = app(VoucherGenerationService::class)->generate(null, [
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'quantity' => 1,
        ])->first();

        $this->assertNull($voucher->expires_at);

        $voucher->update(['provisioning_status' => ProvisioningStatus::Provisioned]);
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('get')
            ->with('/rest/ip/hotspot/active')
            ->willReturn([['.id' => '*1', 'user' => $voucher->username]]);

        $this->syncService($router, $client)->sync();

        $this->assertNull($voucher->fresh()->expires_at);
        $this->assertSame(VoucherLifecycleStatus::Active, $voucher->fresh()->lifecycle_status);
    }

    public function test_manual_activation_policy_records_first_use_but_waits_for_explicit_activation(): void
    {
        $router = Router::factory()->create();
        $voucher = $this->provisionedVoucher($router, [
            'lifecycle_status' => VoucherLifecycleStatus::Available,
            'activation_policy' => 'manual',
            'validity_seconds' => 3600,
            'first_used_at' => null,
            'activated_at' => null,
            'expires_at' => null,
        ]);
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('get')
            ->with('/rest/ip/hotspot/active')
            ->willReturn([['.id' => '*1', 'user' => $voucher->username]]);

        $service = $this->syncService($router, $client);
        $service->sync();

        $voucher = $voucher->fresh();
        $this->assertSame(VoucherLifecycleStatus::Available, $voucher->lifecycle_status);
        $this->assertNotNull($voucher->first_used_at);
        $this->assertNull($voucher->activated_at);

        $this->assertTrue($service->activate($voucher, now(), 'manual-activation'));

        $voucher = $voucher->fresh();
        $this->assertSame(VoucherLifecycleStatus::Active, $voucher->lifecycle_status);
        $this->assertNotNull($voucher->activated_at);
        $this->assertNotNull($voucher->expires_at);
    }

    public function test_usage_history_sums_concurrent_sessions_and_does_not_double_count_the_next_poll(): void
    {
        $router = Router::factory()->create();
        $voucher = $this->provisionedVoucher($router, [
            'time_allowance_seconds' => null,
            'data_allowance_bytes' => null,
        ]);
        $sessions = [
            [
                '.id' => '*1',
                'user' => $voucher->username,
                'ip' => '10.0.0.2',
                'uptime' => '0:30:00',
                'bytes-in' => '400',
                'bytes-out' => '600',
            ],
            [
                '.id' => '*2',
                'user' => $voucher->username,
                'ip' => '10.0.0.3',
                'uptime' => '0:10:00',
                'bytes-in' => '1200',
                'bytes-out' => '800',
            ],
        ];
        $resetSessions = [
            [
                '.id' => '*1',
                'user' => $voucher->username,
                'ip' => '10.0.0.2',
                'uptime' => '0:31:00',
                'bytes-in' => '100',
                'bytes-out' => '100',
            ],
            [
                '.id' => '*2',
                'user' => $voucher->username,
                'ip' => '10.0.0.3',
                'uptime' => '0:11:00',
                'bytes-in' => '100',
                'bytes-out' => '100',
            ],
        ];
        $polls = 0;
        $client = $this->createMock(Client::class);
        $client->expects($this->exactly(3))
            ->method('get')
            ->with('/rest/ip/hotspot/active')
            ->willReturnCallback(function () use (&$polls, $sessions, $resetSessions): array {
                $polls++;

                return $polls === 3 ? $resetSessions : $sessions;
            });

        $service = $this->syncService($router, $client);
        $service->sync();

        $voucher = $voucher->fresh();
        $this->assertSame(3000, (int) $voucher->used_bytes);
        $this->assertSame(2400, (int) $voucher->time_used_seconds);
        $this->assertSame(2, HotspotSession::query()->where('voucher_id', $voucher->getKey())->count());
        $this->assertSame(2, VoucherUsage::query()->where('voucher_id', $voucher->getKey())->count());
        $this->assertSame(3000, (int) VoucherUsage::query()->where('voucher_id', $voucher->getKey())->sum('delta_bytes'));

        $service->sync();

        $voucher = $voucher->fresh();
        $this->assertSame(3000, (int) $voucher->used_bytes);
        $this->assertSame(2400, (int) $voucher->time_used_seconds);

        $service->sync();

        $voucher = $voucher->fresh();
        $this->assertSame(3400, (int) $voucher->used_bytes);
        $this->assertSame(2520, (int) $voucher->time_used_seconds);
        $this->assertSame(4, VoucherUsage::query()->where('voucher_id', $voucher->getKey())->count());
        $this->assertSame(2, VoucherUsage::query()->where('voucher_id', $voucher->getKey())->where('counter_reset', true)->count());
    }

    public function test_exhaustion_cleanup_is_retried_until_the_router_user_is_removed(): void
    {
        $router = Router::factory()->create();
        $voucher = $this->provisionedVoucher($router, [
            'lifecycle_status' => VoucherLifecycleStatus::Exhausted,
            'data_allowance_bytes' => 100,
            'used_bytes' => 100,
            'time_allowance_seconds' => null,
        ]);
        $deletes = 0;
        $client = $this->createMock(Client::class);
        $client->expects($this->exactly(4))
            ->method('get')
            ->willReturnCallback(function (string $endpoint) use ($voucher): array {
                if ($endpoint === '/rest/ip/hotspot/active') {
                    return [];
                }

                return [['.id' => '*5', 'name' => $voucher->username]];
            });
        $client->expects($this->exactly(2))
            ->method('delete')
            ->with('/rest/ip/hotspot/user/*5')
            ->willReturnCallback(function () use (&$deletes): array {
                $deletes++;

                if ($deletes === 1) {
                    throw new MikrotikException('Router temporarily unavailable');
                }

                return [];
            });

        $service = $this->syncService($router, $client);
        $service->sync();

        $this->assertSame(ProvisioningStatus::Provisioned, $voucher->fresh()->provisioning_status);

        $service->sync();

        $this->assertSame(ProvisioningStatus::Removed, $voucher->fresh()->provisioning_status);
    }

    public function test_activation_based_validity_starts_when_the_voucher_is_activated(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 12:00:00'));

        try {
            $router = Router::factory()->create();
            $voucher = $this->provisionedVoucher($router, [
                'lifecycle_status' => VoucherLifecycleStatus::Available,
                'activation_policy' => 'manual',
                'validity_starts' => 'activation',
                'validity_seconds' => 3600,
                'first_used_at' => null,
                'activated_at' => null,
                'expires_at' => null,
            ]);
            $client = $this->createMock(Client::class);
            $client->method('get')
                ->with('/rest/ip/hotspot/active')
                ->willReturn([['.id' => '*1', 'user' => $voucher->username]]);
            $service = $this->syncService($router, $client);

            $service->sync();

            $voucher = $voucher->fresh();
            $this->assertNotNull($voucher->first_used_at);
            $this->assertNull($voucher->activated_at);
            $this->assertNull($voucher->expires_at);

            $activationAt = now()->addMinutes(10);
            $this->assertTrue($service->activate($voucher, $activationAt, 'manual-activation'));

            $this->assertSame(
                $activationAt->copy()->addHour()->toIso8601String(),
                $voucher->fresh()->expires_at->toIso8601String(),
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_generation_avoids_same_router_username_collisions_but_allows_reuse_on_another_router(): void
    {
        $router = Router::factory()->create();
        $plan = Plan::factory()->create(['router_id' => $router->getKey()]);
        RouterPlanProfile::query()->create([
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'hotspot_profile' => 'default',
        ]);
        Voucher::factory()->create([
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'username' => 'DOC-ABCDEF',
        ]);
        $user = User::factory()->create();
        $user->givePermissionTo(Permissions::VOUCHERS_GENERATE);
        $user->routers()->attach($router);

        Str::createRandomStringsUsingSequence(['ABCDEF', 'GHIJKL']);

        try {
            $generated = app(VoucherGenerationService::class)->generate($user, [
                'router_id' => $router->getKey(),
                'plan_id' => $plan->getKey(),
                'quantity' => 2,
                'prefix' => 'DOC',
            ]);
        } finally {
            Str::createRandomStringsUsing();
        }

        $usernames = $generated->pluck('username')->all();
        $this->assertNotContains('DOC-ABCDEF', $usernames);
        $this->assertContains('DOC-GHIJKL', $usernames);
        $this->assertCount(2, array_unique($usernames));
        $this->assertSame(3, Voucher::query()->where('router_id', $router->getKey())->count());

        $otherRouter = Router::factory()->create();
        $otherPlan = Plan::factory()->create(['router_id' => $otherRouter->getKey()]);
        RouterPlanProfile::query()->create([
            'router_id' => $otherRouter->getKey(),
            'plan_id' => $otherPlan->getKey(),
            'hotspot_profile' => 'default',
        ]);
        $user->routers()->attach($otherRouter);

        Str::createRandomStringsUsingSequence(['GHIJKL']);

        try {
            $reused = app(VoucherGenerationService::class)->generate($user, [
                'router_id' => $otherRouter->getKey(),
                'plan_id' => $otherPlan->getKey(),
                'quantity' => 1,
                'prefix' => 'DOC',
            ]);
        } finally {
            Str::createRandomStringsUsing();
        }

        $this->assertSame('DOC-GHIJKL', $reused->first()->username);
    }

    public function test_print_actions_require_a_provisioned_usable_voucher(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $this->grantSubscription($admin);
        $token = $admin->createToken('phpunit', ['*'])->plainTextToken;

        $router = Router::factory()->create();
        $voucher = Voucher::factory()->create([
            'router_id' => $router->getKey(),
            'lifecycle_status' => VoucherLifecycleStatus::Active,
            'provisioning_status' => ProvisioningStatus::Provisioned,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/'.$voucher->public_id)
            ->assertOk()
            ->assertJsonPath('data.can_be_printed', true)
            ->assertJsonPath('data.actions.print', true);

        $voucher->update(['lifecycle_status' => VoucherLifecycleStatus::Exhausted]);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/'.$voucher->public_id)
            ->assertOk()
            ->assertJsonPath('data.can_be_printed', false)
            ->assertJsonPath('data.actions.print', false);

        $voucher->update([
            'lifecycle_status' => VoucherLifecycleStatus::Active,
            'provisioning_status' => ProvisioningStatus::Pending,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers/'.$voucher->public_id)
            ->assertOk()
            ->assertJsonPath('data.can_be_printed', false)
            ->assertJsonPath('data.actions.print', false);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function provisionedVoucher(Router $router, array $attributes = []): Voucher
    {
        $plan = Plan::factory()->create(['router_id' => $router->getKey()]);

        return Voucher::factory()->create(array_merge([
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'lifecycle_status' => VoucherLifecycleStatus::Active,
            'provisioning_status' => ProvisioningStatus::Provisioned,
            'activation_policy' => 'auto',
            'validity_starts' => 'first_use',
            'expiry_policy' => 'calendar',
        ], $attributes));
    }

    private function syncService(Router $router, Client $client): VoucherValiditySyncService
    {
        $connections = $this->createMock(RouterConnectionFactory::class);
        $connections->method('make')
            ->with($this->callback(fn (Router $connectionRouter): bool => $connectionRouter->is($router)))
            ->willReturn($client);
        $audit = $this->createMock(AuditLogger::class);
        $audit->method('record')->willReturn(new AuditLog);

        return new VoucherValiditySyncService(
            $connections,
            $this->createMock(RouterApiRecorder::class),
            $audit,
        );
    }
}
