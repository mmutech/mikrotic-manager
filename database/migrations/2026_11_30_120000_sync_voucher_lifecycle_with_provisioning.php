<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('vouchers')
            ->where('lifecycle_status', 'available')
            ->where('provisioning_status', '!=', 'provisioned')
            ->update(['lifecycle_status' => 'pending']);

        DB::table('vouchers')
            ->where('lifecycle_status', 'pending')
            ->where('provisioning_status', 'provisioned')
            ->update(['lifecycle_status' => 'available']);
    }

    public function down(): void
    {
        DB::table('vouchers')
            ->where('lifecycle_status', 'pending')
            ->where('provisioning_status', '!=', 'provisioned')
            ->update(['lifecycle_status' => 'available']);
    }
};
