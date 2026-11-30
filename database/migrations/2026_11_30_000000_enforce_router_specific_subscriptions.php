<?php

use App\Models\Subscription;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->string('active_router_key')->nullable()->after('router_id');
        });

        $this->deduplicateActiveSubscriptions();
        $this->markLegacySubscriptions();

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->index(['user_id', 'router_id', 'status'], 'subscriptions_user_router_status_index');
            $table->unique('active_router_key', 'subscriptions_active_router_unique');
        });

        DB::table('subscriptions')
            ->where('status', 'active')
            ->whereNotNull('router_id')
            ->update(['active_router_key' => DB::raw('CONCAT(`user_id`, \':\', `router_id`)')]);

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE `subscriptions` DROP FOREIGN KEY `subscriptions_router_id_foreign`');
            DB::statement(
                'ALTER TABLE `subscriptions` ADD CONSTRAINT `subscriptions_router_id_foreign` '
                .'FOREIGN KEY (`router_id`) REFERENCES `routers` (`id`) ON DELETE CASCADE',
            );
        } else {
            Schema::table('subscriptions', function (Blueprint $table): void {
                $table->dropForeign(['router_id']);
                $table->foreign('router_id')->references('id')->on('routers')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        Schema::table('subscriptions', function (Blueprint $table) use ($driver): void {
            $table->dropUnique('subscriptions_active_router_unique');
            $table->dropIndex('subscriptions_user_router_status_index');
            $table->dropColumn('active_router_key');

            if ($driver === 'mysql') {
                $table->dropForeign('subscriptions_router_id_foreign');
            } else {
                $table->dropForeign(['router_id']);
            }

            $table->foreign('router_id')->references('id')->on('routers')->nullOnDelete();
        });
    }

    private function deduplicateActiveSubscriptions(): void
    {
        $duplicates = DB::table('subscriptions')
            ->select([
                'user_id',
                'router_id',
                DB::raw('MAX(id) as keep_id'),
                DB::raw('COUNT(*) as total'),
            ])
            ->where('status', 'active')
            ->whereNotNull('router_id')
            ->groupBy('user_id', 'router_id')
            ->having('total', '>', 1)
            ->get();

        foreach ($duplicates as $duplicate) {
            DB::table('subscriptions')
                ->where('user_id', $duplicate->user_id)
                ->where('router_id', $duplicate->router_id)
                ->where('status', 'active')
                ->where('id', '!=', $duplicate->keep_id)
                ->update([
                    'status' => 'expired',
                    'active_router_key' => null,
                ]);
        }
    }

    private function markLegacySubscriptions(): void
    {
        Subscription::query()
            ->whereNull('router_id')
            ->get()
            ->each(function (Subscription $subscription): void {
                $metadata = $subscription->metadata ?? [];

                if (($metadata['legacy_global'] ?? false) === true) {
                    return;
                }

                $metadata['legacy_global'] = true;
                $subscription->metadata = $metadata;
                $subscription->save();
            });
    }
};
