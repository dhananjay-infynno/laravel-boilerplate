<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Plan;
use App\Models\PlanPrice;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * `php artisan db:seed --class=DevPlanSeeder`
 *
 * A ₹1 plan for testing billing end to end against Razorpay TEST mode.
 *
 * ── Why 7 days and not 1 ────────────────────────────────────────────────────
 *
 * Razorpay refuses shorter: "For daily plans, the minimum value should be 7."
 * You do not need to wait the 7 days anyway. In TEST mode every subscription
 * in the Razorpay Dashboard has a **Charge this now** button that triggers the
 * next renewal immediately, and asks whether it should succeed or fail:
 *
 *   success  → `subscription.charged`  → renewal recorded, period moves on
 *   failure  → `subscription.pending`  → app shows "Pay now"
 *   4 fails  → `subscription.halted`   → app shows "Pay now" on the open invoice
 *
 * ── Why it can never be sold ────────────────────────────────────────────────
 *
 * ₹1 for Pro-level limits is a free product if a customer ever reaches it, so:
 *   - this seeder refuses to run in production;
 *   - `dev_` plans are hidden from the plan list in production;
 *   - checkout refuses them in production;
 *   - `plans:sync-gateway` refuses to create them with live Razorpay keys.
 *
 * Then: `php artisan plans:sync-gateway` creates it on Razorpay.
 */
class DevPlanSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DevPlanSeeder must not run in production — it creates a ₹1 plan.');
        }

        $plan = Plan::updateOrCreate(
            ['code' => 'dev_weekly'],
            [
                'name' => 'Dev Test · 7 days',
                'description' => 'Development only. ₹1 every 7 days — use "Charge this now" in Razorpay test mode.',
                'interval' => 'week',
                'interval_count' => 1,
                'max_accounts' => 50,
                'trial_days' => 0,
                'is_active' => true,
                'is_visible' => true,
                // First in the list, so it is easy to find while testing.
                'sort_order' => 0,
                'features' => [
                    'max_accounts' => 50,
                    'external_transfers' => true,
                    'attachments' => true,
                    'export_per_month' => 3,
                    'reports' => ['day', 'account', 'summary', 'category'],
                    'priority_support' => false,
                    'chat' => false,
                ],
            ],
        );

        /*
         * ₹1.00 — Razorpay's minimum ("The amount must be at least INR 1.00").
         *
         * `gateway_plan_id` is deliberately not touched here: once synced, the
         * Razorpay plan id must survive re-seeding, or the next sync would
         * create a second Razorpay plan (they can never be deleted).
         */
        $price = PlanPrice::firstOrNew([
            'plan_id' => $plan->id,
            'currency_code' => 'INR',
            'gateway' => 'razorpay',
        ]);

        $price->amount = '1.00';
        $price->is_active = true;
        $price->save();

        $this->command?->info('dev_weekly ready locally (₹1 / 7 days). Now run: php artisan plans:sync-gateway');
    }
}
