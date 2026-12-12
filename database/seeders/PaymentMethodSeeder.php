<?php

namespace Database\Seeders;

use App\Models\PaymentMethod;
use Illuminate\Database\Seeder;

class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        $methods = [
            // ─── System / online ──────────────────────────────────
            [
                'slug' => PaymentMethod::SLUG_CLICKPESA,
                'name' => 'ClickPesa',
                'description' => 'Online mobile-money payment — customer approves a USSD push prompt.',
                'is_system' => true,
                'is_active' => true,
                'sort_order' => 0,
            ],

            // ─── Custom / offline ─────────────────────────────────
            // Cash is handed over physically — no destination details.
            [
                'slug' => 'cash',
                'name' => 'Cash',
                'description' => 'Cash paid at the branch office.',
                'payment_number' => null,
                'payment_name' => null,
                'is_system' => false,
                'is_active' => true,
                'sort_order' => 10,
            ],
            // Off-app payments go to the business number — same env-
            // overridable source as the Owner account.
            [
                'slug' => 'manual',
                'name' => 'Manual / Bank Transfer',
                'description' => 'Off-app payment recorded manually (bank transfer, Lipa Namba, etc.).',
                'payment_number' => config('owner.phone'),
                'payment_name' => config('owner.name'),
                'is_system' => false,
                'is_active' => true,
                'sort_order' => 20,
            ],
        ];

        foreach ($methods as $method) {
            PaymentMethod::updateOrCreate(
                ['slug' => $method['slug']],
                $method,
            );
        }

        $this->command?->info('Default payment methods seeded.');
    }
}
