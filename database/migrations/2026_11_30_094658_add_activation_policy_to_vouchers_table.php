<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table): void {
            $table->string('activation_policy', 20)->default('auto')->after('validity_starts');
        });

        DB::table('vouchers')
            ->join('plans', 'plans.id', '=', 'vouchers.plan_id')
            ->update(['vouchers.activation_policy' => DB::raw('plans.activation_policy')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table): void {
            $table->dropColumn('activation_policy');
        });
    }
};
