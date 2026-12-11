<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $key = 'app.play_store_url';

        if (DB::table('settings')->where('key', $key)->exists()) {
            return;
        }

        DB::table('settings')->insert([
            'key' => $key,
            'value' => json_encode(
                'https://play.google.com/store/apps/details?id=com.ods.ods_app',
            ),
            'category' => 'app',
            'description' => 'Play Store page for required app updates',
            'is_public' => true,
            'updated_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')
            ->where('key', 'app.play_store_url')
            ->where(
                'value',
                json_encode('https://play.google.com/store/apps/details?id=com.ods.ods_app'),
            )
            ->delete();
    }
};
