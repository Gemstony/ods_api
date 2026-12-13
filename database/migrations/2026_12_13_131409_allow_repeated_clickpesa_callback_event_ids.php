<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clickpesa_callbacks', function (Blueprint $table) {
            $table->dropUnique('clickpesa_callbacks_provider_event_id_unique');
            $table->index('provider_event_id');
            $table->unsignedSmallInteger('http_status')->nullable();
        });
    }

    public function down(): void
    {
        $duplicateCount = DB::table('clickpesa_callbacks')
            ->select('provider_event_id')
            ->whereNotNull('provider_event_id')
            ->groupBy('provider_event_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicateCount > 0) {
            throw new RuntimeException(
                "Cannot rollback: {$duplicateCount} repeated clickpesa_callbacks.provider_event_id value(s) exist."
            );
        }

        Schema::table('clickpesa_callbacks', function (Blueprint $table) {
            $table->dropIndex('clickpesa_callbacks_provider_event_id_index');
            $table->dropColumn('http_status');
            $table->unique('provider_event_id');
        });
    }
};
