<?php

declare(strict_types=1);

namespace App\Console\Commands\Billing;

use App\Models\Plan;
use App\Models\PlanPrice;
use App\Services\PaymentGatewayManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * `php artisan plans:sync-gateway`
 *
 * Creates each paid plan on Razorpay and stores the returned `plan_…` id on
 * `plan_prices.gateway_plan_id`.
 *
 * ── Why checkout was broken without it ──────────────────────────────────────
 *
 * `PlanSeeder` writes every price with `gateway_plan_id = null`, and
 * `RazorpayGateway::createSubscription()` refuses to start a checkout without
 * one — with an error telling you to run this command. The command did not
 * exist. So until it runs, every Subscribe tap fails.
 *
 * ── Never creates a plan twice ──────────────────────────────────────────────
 *
 * Razorpay plans are immutable and cannot be deleted. Re-creating one would
 * leave an orphan in the Dashboard forever and split subscribers across two
 * plan ids. So only prices with NO id are touched. To LINK a plan that already
 * exists on Razorpay (created by hand in the Dashboard), use `--link`:
 *
 *     php artisan plans:sync-gateway --link=pro_monthly:plan_Nxyz…
 *
 * To change a price, create a new PlanPrice row (new amount) and sync that;
 * existing subscribers stay on the old plan until they change.
 */
final class SyncGatewayPlansCommand extends Command
{
    protected $signature = 'plans:sync-gateway
                            {--gateway=razorpay : Which gateway to sync}
                            {--dry-run : List what would be created, create nothing}
                            {--link=* : Attach an existing gateway plan instead of creating one, as plan_code:plan_id}';

    protected $description = 'Create paid plans on the payment gateway and store their ids';

    public function handle(PaymentGatewayManager $gateways): int
    {
        $code = (string) $this->option('gateway');

        foreach ((array) $this->option('link') as $pair) {
            if (! $this->link($code, (string) $pair)) {
                return self::FAILURE;
            }
        }

        $pending = PlanPrice::query()
            ->with('plan')
            ->where('gateway', $code)
            ->where('is_active', true)
            ->whereNull('gateway_plan_id')
            ->orderBy('id')
            ->get();

        if ($pending->isEmpty()) {
            $this->info('Every active price already has a gateway plan id. Nothing to create.');

            return self::SUCCESS;
        }

        $gateway = $gateways->driver($code);
        $dryRun = (bool) $this->option('dry-run');
        $failed = 0;

        foreach ($pending as $price) {
            $plan = $price->plan;

            if (! $plan instanceof Plan) {
                $this->warn("  skip  price #{$price->id} — its plan no longer exists");

                continue;
            }

            $label = sprintf('%s (%s %s / %s)', $plan->code, $price->currency_code, $price->amount, $plan->interval->value);

            /*
             * A ₹1 test plan is never created against LIVE keys. In live mode it
             * would be a real, sellable plan in the Razorpay account — and
             * plans can never be deleted there.
             */
            if ($plan->isDevOnly() && str_starts_with((string) config('razorpay.key'), 'rzp_live_')) {
                $this->warn("  skip  {$label} — dev plan, and these are LIVE keys");

                continue;
            }

            if ($dryRun) {
                $this->line("  would create  {$label}");

                continue;
            }

            try {
                $id = $gateway->createPlan($plan, $price);
            } catch (Throwable $e) {
                $failed++;
                $this->error("  fail  {$label} — {$e->getMessage()}");

                continue;
            }

            /*
             * Saved straight after each create, not at the end. If the run dies
             * on the third plan, the first two must already be recorded — or
             * the next run would create them on Razorpay a second time.
             */
            $price->forceFill(['gateway_plan_id' => $id])->save();

            $this->info("  created  {$label} → {$id}");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function link(string $gateway, string $pair): bool
    {
        [$planCode, $planId] = array_pad(explode(':', $pair, 2), 2, '');

        if ($planCode === '' || ! str_starts_with($planId, 'plan_')) {
            $this->error("--link expects plan_code:plan_id, got \"{$pair}\".");

            return false;
        }

        $price = PlanPrice::query()
            ->where('gateway', $gateway)
            ->where('is_active', true)
            ->whereHas('plan', fn ($q) => $q->where('code', $planCode))
            ->first();

        if (! $price instanceof PlanPrice) {
            $this->error("No active {$gateway} price for plan \"{$planCode}\".");

            return false;
        }

        if (filled($price->gateway_plan_id) && $price->gateway_plan_id !== $planId) {
            $this->error("{$planCode} is already linked to {$price->gateway_plan_id}. Refusing to overwrite — subscribers are on that id.");

            return false;
        }

        $price->forceFill(['gateway_plan_id' => $planId])->save();
        $this->info("  linked  {$planCode} → {$planId}");

        return true;
    }
}
