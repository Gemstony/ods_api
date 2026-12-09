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
        Schema::table('dispatcher_tickets', function (Blueprint $table) {
            $table->string('ticket_number', 100)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $nullCount = DB::table('dispatcher_tickets')
            ->whereNull('ticket_number')
            ->count();

        if ($nullCount > 0) {
            throw new RuntimeException(
                "Cannot rollback: {$nullCount} dispatcher ticket(s) have no ticket number. "
                .'Provide ticket numbers before rolling back.',
            );
        }

        Schema::table('dispatcher_tickets', function (Blueprint $table) {
            $table->string('ticket_number', 100)->nullable(false)->change();
        });
    }
};
