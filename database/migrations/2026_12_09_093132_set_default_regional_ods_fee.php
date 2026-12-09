<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('pricing_config')
            ->where('regional_base_fee', 0)
            ->update([
                'regional_base_fee' => 2000,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('pricing_config')
            ->whereNull('updated_by')
            ->where('regional_base_fee', 2000)
            ->update([
                'regional_base_fee' => 0,
                'updated_at' => now(),
            ]);
    }
};
