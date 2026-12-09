<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->foreignId('subscription_id')
                ->nullable()
                ->after('purchase_id')
                ->constrained()
                ->nullOnDelete();

            $table->index(['subscription_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropForeign(['subscription_id']);   // 1. FK first
            $table->dropIndex(['subscription_id', 'status']); // 2. then index
            $table->dropColumn('subscription_id');      // 3. then column
        });
    }
};
