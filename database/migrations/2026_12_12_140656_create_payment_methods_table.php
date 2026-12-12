<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment methods — the catalogue of ways a payment can be recorded.
 *
 * Two groups coexist in one table:
 *
 *   - System methods (`is_system = true`): hard requirements of the
 *     platform itself — currently only ClickPesa, which powers online
 *     USSD-push payments. System rows can be toggled on/off but never
 *     deleted or renamed; deleting one would break the payment flow.
 *
 *   - Custom methods (`is_system = false`): owner-managed offline/manual
 *     options such as Cash, Bank Transfer, or a Lipa Namba number.
 *
 * `slug` is the stable machine identifier generated from the name (e.g.
 * "Direct Lipa Namba" → `direct_lipa_namba`). It is assigned once at
 * creation and never changes, so payments can safely reference it later.
 *
 * `payment_number` / `payment_name` are the destination details shown to
 * the payer when recording a payment with a custom method — e.g. the
 * Lipa Namba / bank account / phone number and the name it is registered
 * to. Both are nullable (e.g. "Cash at branch" has no destination).
 *
 * This table replaces the `payments.enabled_methods` settings row, which
 * was a fixed clickpesa/cash/manual list that nothing read at runtime.
 * The row is removed here; `is_active` on this table is the new source
 * of truth for "which methods are enabled".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 100)->unique();
            $table->string('description')->nullable();
            $table->string('payment_number', 100)->nullable();
            $table->string('payment_name', 100)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->index('is_active');
            $table->index('is_system');
        });

        // Deprecated by this table — remove the stale row if it exists.
        DB::table('settings')->where('key', 'payments.enabled_methods')->delete();
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');

        // Restore the pre-migration default so a rollback doesn't lose it.
        DB::table('settings')->updateOrInsert(
            ['key' => 'payments.enabled_methods'],
            [
                'value' => json_encode(['clickpesa']),
                'category' => 'payments',
                'description' => 'Enabled payment methods',
                'is_public' => false,
                'updated_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }
};
