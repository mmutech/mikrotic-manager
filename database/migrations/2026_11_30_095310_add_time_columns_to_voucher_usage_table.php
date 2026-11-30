<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_usage', function (Blueprint $table): void {
            $table->unsignedInteger('connected_seconds')->default(0)->after('total_bytes');
            $table->unsignedInteger('delta_seconds')->default(0)->after('connected_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_usage', function (Blueprint $table): void {
            $table->dropColumn(['connected_seconds', 'delta_seconds']);
        });
    }
};
