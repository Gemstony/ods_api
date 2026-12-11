<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            // ─── Location ─────────────────────────────────────────
            ['location.pickup_radius_km',               5.0,   'location',      'Maximum distance (km) to consider a rider for a pickup', false],
            ['location.location_freshness_minutes',     10,    'location',      'Minutes before a rider\'s location is considered stale', false],
            ['location.assignment_timeout_minutes',     5,     'location',      'Minutes a rider has to accept an assignment', false],

            // ─── Batching (Phase 10.1 — fixed window) ─────────────
            ['batching.enabled',                        true,  'batching',      'If false, scheduled batching runs are skipped entirely', false],
            ['batching.window_minutes',                 10,    'batching',      'Fixed batching window (minutes); new batches close after this many minutes', false],
            ['batching.early_closure_minutes',          5,     'batching',      'Reserved for future adaptive batching — unused in fixed-window mode', false],
            ['batching.max_batch_size',                 10,    'batching',      'Reserved for future size-cap batching — unused in fixed-window mode', false],

            // ─── Compensation (Phase 11.3) ────────────────────────
            ['compensation.enabled',                    true,  'compensation',  'Global kill-switch for auto-awarding earnings on delivery completion', false],
            ['compensation.rider_baseline_percent',     80,    'compensation',  'Percent of ODS delivery fee paid to rider as baseline', false],
            ['compensation.rider_bonus_percent',        10,    'compensation',  'Percent of ODS delivery fee paid to rider as multi-order bonus', false],
            ['compensation.rider_bonus_enabled',        false, 'compensation',  'Enable multi-order bonus for local deliveries (requires batch size > 1)', false],
            ['compensation.dispatcher_model',           'flat', 'compensation', 'Regional dispatcher compensation model: flat, percent, or none', false],
            ['compensation.dispatcher_flat_amount_tsh', 2000,  'compensation',  'Flat amount (TZS) per dispatched regional delivery', false],
            ['compensation.dispatcher_percent',         10,    'compensation',  'Percent of ODS delivery fee for dispatcher when model=percent', false],
            ['compensation.require_approval',           true,  'compensation',  'Require Owner approval before earnings are paid out', false],

            // ─── Finance ──────────────────────────────────────────
            ['finance.payout_schedule',                 'weekly', 'finance',    'Payout schedule: daily, weekly, biweekly, monthly', false],
            ['finance.payout_day',                      'friday', 'finance',    'Day payouts are processed (for weekly/biweekly)', false],
            ['finance.expense_categories',              ['fuel', 'salary', 'rent', 'utilities', 'supplies', 'maintenance', 'transport_provider', 'other'], 'finance', 'Categories for operating expenses', false],

            // ─── Payments ─────────────────────────────────────────
            ['payments.enabled_methods',                ['clickpesa'], 'payments', 'Enabled payment methods', false],
            ['payments.refund_window_hours',            24,    'payments',      'Hours after payment during which a refund is possible', false],
            ['payments.max_manual_refund_tsh',          50000, 'payments',      'Maximum manual refund (TZS) a Manager can approve', false],

            // ─── Security ─────────────────────────────────────────
            ['security.verification_required_pickup',   true,  'security',      'Require DISTRIBUTOR_CODE at pickup', false],
            ['security.verification_required_delivery', true,  'security',      'Require RECIPIENT_CODE at delivery', false],
            ['security.max_verification_attempts',      3,     'security',      'Maximum wrong-code attempts before code expires', false],
            ['security.verification_code_ttl_hours',    72,    'security',      'How long a verification code remains valid', false],

            // ─── Notifications ────────────────────────────────────
            ['notifications.sms_enabled',               true,  'notifications', 'Send SMS notifications via Beem Africa', false],
            ['notifications.push_enabled',              true,  'notifications', 'Send push notifications via FCM', false],
            ['notifications.email_enabled',             false, 'notifications', 'Send email notifications', false],

            // ─── App ──────────────────────────────────────────────
            ['app.min_supported_version',               '0.1.0', 'app',         'Minimum client version allowed to operate', true],
            ['app.play_store_url',                      'https://play.google.com/store/apps/details?id=com.ods.ods_app', 'app', 'Play Store page for required app updates', true],
            ['app.maintenance_mode',                    false,   'app',         'If true, clients see a maintenance screen', true],
            ['app.app_name',                            'ODS',   'app',         'Application display name', true],
        ];

        foreach ($defaults as [$key, $value, $category, $description, $isPublic]) {
            Setting::set($key, $value, $category, null, $description, $isPublic);
        }

        $this->command?->info('Default settings seeded.');
    }
}
