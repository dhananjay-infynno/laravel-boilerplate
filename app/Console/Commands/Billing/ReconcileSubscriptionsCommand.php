<?php

declare(strict_types=1);

namespace App\Console\Commands\Billing;

use App\Exceptions\Billing\RenewalNotPossible;
use App\Models\Subscription;
use App\Services\Billing\RenewalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The scheduled safety net: re-sync subscriptions against the gateway.
 *
 * WHY THIS IS NOT OPTIONAL:
 *
 * Webhooks get dropped. Deploys restart workers mid-job. A signature check
 * fails because someone rotated a secret and forgot one environment. And if
 * the server is down for more than 24 hours, Razorpay disables the webhook
 * outright. Every one of those leaves a user either paying for access they
 * no longer have, or holding access they stopped paying for — and NOBODY
 * notices, because the failure is silent on both sides.
 *
 * ── Now the same engine as `billing:renew` ──────────────────────────────────
 *
 * This used to call its own `reconcile()`, which copied status and period from
 * Razorpay and nothing else — no payment row, no invoice, no receipt, no
 * `next_billing_at`. It also had two bugs that between them disabled the
 * hourly pass:
 *
 *   - it compared `current_period_end` (a TIMESTAMP) to an integer epoch,
 *     which MySQL evaluates as 20261005103000 < 1791…, never true;
 *   - `--limit` was applied before `chunkById()`, which replaces the limit
 *     with its own page size, so the option did nothing.
 *
 * It now runs `RenewalService` without sending links — the sweep repairs; it
 * does not message customers. Dunning does that, once a day, on purpose.
 *
 * Two cadences:
 *   hourly — `RenewalService::dueQuery()`: period or next charge passed, or past due
 *   daily  — `--all`: every non-terminal subscription at the gateway
 */
final class ReconcileSubscriptionsCommand extends Command
{
    protected $signature = 'billing:reconcile
                            {--all : Check every non-terminal subscription rather than only those that may have renewed}
                            {--limit=500 : Maximum subscriptions to check in one run}';

    protected $description = 'Re-sync subscription state from the payment gateway, recovering missed renewals';

    public function handle(RenewalService $renewals): int
    {
        $query = (bool) $this->option('all')
            ? Subscription::query()->nonTerminal()->whereNotNull('gateway_subscription_id')
            : RenewalService::dueQuery();

        /*
         * `get()` after `limit()`, not `chunkById()`. The set is bounded by the
         * limit (500 hourly, 5000 nightly), which is comfortably in memory, and
         * `chunkById` would discard the limit entirely.
         */
        $subscriptions = $query->orderBy('id')->limit(max(1, (int) $this->option('limit')))->get();

        $checked = 0;
        $repaired = 0;
        $recovered = 0;
        $failed = 0;

        foreach ($subscriptions as $subscription) {
            $checked++;

            try {
                $result = $renewals->renew($subscription);
            } catch (RenewalNotPossible) {
                // Busy (an admin is renewing it right now) — the next run catches it.
                continue;
            } catch (Throwable $e) {
                // One unreachable subscription must not abort the sweep — the
                // remaining ones are the whole point of the run.
                $failed++;

                Log::warning('Reconcile failed for one subscription.', [
                    'subscription_id' => $subscription->id,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if ($result->changed()) {
                $repaired++;
                $recovered += count($result->recovered);
            }
        }

        $this->info("Reconcile complete — checked: {$checked}, repaired: {$repaired}, missed charges recovered: {$recovered}, failed: {$failed}");

        if ($repaired > 0) {
            /*
             * Worth an alert, not just a log line: repeated repairs mean the
             * webhook path is broken and the safety net is carrying the
             * product. Counted properly now — a renewal recovered with the
             * status unchanged used to be reported as "nothing found".
             */
            Log::warning('Subscription drift repaired by reconciliation.', [
                'checked' => $checked,
                'repaired' => $repaired,
                'recovered_charges' => $recovered,
            ]);
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
