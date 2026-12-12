<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof-of-payment fields for manual/custom-method payments.
 *
 * `payment_method_id` links the payment to the chosen catalogue entry
 * (`payment_methods` row — e.g. Cash, Bank Transfer, Lipa Namba). It is
 * nullable: ClickPesa payments and rows recorded before the catalogue
 * existed have no link.
 *
 * `payer_name` is the name shown on the payer's receipt / mobile-money
 * confirmation — the Manager cross-checks it before approving.
 *
 * `payment_reference` carries the external proof — a transaction ID or
 * the sender's phone number. Nullable (a cash handover has no reference).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('payment_method_id')
                ->nullable()
                ->after('method')
                ->constrained('payment_methods')
                ->nullOnDelete();

            $table->string('payer_name', 150)->nullable()->after('provider_reference');
            $table->string('payment_reference', 100)->nullable()->after('payer_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_method_id');
            $table->dropColumn(['payer_name', 'payment_reference']);
        });
    }
};
