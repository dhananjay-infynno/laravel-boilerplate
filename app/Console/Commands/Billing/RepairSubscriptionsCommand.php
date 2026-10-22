<?php

declare(strict_types=1);

namespace App\Console\Commands\Billing;

use App\Enums\SubscriptionStatus;
use App\Jobs\Billing\CancelGatewaySubscriptionJob;
use App\Models\Subscription;
use App\Services\Billing\RenewalService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * `php artisan billing:repair-subscriptions`
 *
 * One-off clean-up of subscription data written before billing enforced "one
 * live subscription per customer". Safe to re-run: every step checks before it
 * changes anything, and `--dry-run` changes nothing at all.
 *
 *   1. RESTORE  rows the old Cancel button set to `cancelled` immediately, while
 *               the customer still had paid time left. They lost access the
 *               moment they pressed Cancel; they get it back until period end.
 *
 *   2. SYNC     every live gateway subscription from Razorpay — status, period,
 *               next charge, missed charges. Fixes "next due 2 Oct" on 6 Oct.
 *
 *   3. DEDUPE   customers with more than one LIVE subscription at Razorpay keep
 *               the one paid up furthest; the others are cancelled at Razorpay
 *               and retired here, so only one mandate ever charges them.
 *
 *   4. EXPIRE   abandoned checkouts older than a day — cancelled at Razorpay so
 *               an old link can never start a second subscription.
 *
 * Step 3 cancels real mandates. Run with `--dry-run` first and read the list.
 */
final class RepairSubscriptionsCommand extends Command
{
    protected $signature = 'billing:repair-subscriptions
                            {--dry-run : Report every change; make none}';

    protected $description = 'Restore wrongly-cancelled plans, sync from Razorpay, and cancel duplicate live subscriptions';

    /** Statuses that hold a live mandate at the gateway. */
    private const LIVE = [SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::Paused];

    public function handle(RenewalService $renewals): int
    {
        $dry = (bool) $this->option('dry-run');

        if ($dry) {
            $this->warn('DRY RUN — nothing will be changed at Razorpay or here.');
        }

        $this->restoreWronglyCancelled($dry);
        $this->syncLive($renewals, $dry);
        $this->dedupe($dry);
        $this->expireAbandoned($dry);

        $this->newLine();
        $this->info($dry ? 'Dry run complete. Re-run without --dry-run to apply.' : 'Repair complete. Make sure a queue worker is running — gateway cancellations are queued on `billing`.');

        return self::SUCCESS;
    }

    private function restoreWronglyCancelled(bool $dry): void
    {
        $this->line('<comment>1. Plans cancelled too early</comment>');

        $rows = Subscription::query()
            ->where('status', SubscriptionStatus::Cancelled)
            ->where('cancel_at_period_end', true)
            ->where('current_period_end', '>', CarbonImmutable::now())
            ->whereNotNull('gateway_subscription_id')
            ->get();

        foreach ($rows as $row) {
            $this->line("   restore #{$row->id} {$row->gateway_subscription_id} — active until {$row->current_period_end?->format('d-m-Y')}");

            if (! $dry) {
                // Active-but-ending: keeps access to period end. Step 2 then
                // confirms against Razorpay and corrects it if Razorpay disagrees.
                $row->forceFill(['status' => SubscriptionStatus::Active, 'next_billing_at' => null])->save();
            }
        }

        $this->line($rows->isEmpty() ? '   none' : "   {$rows->count()} restored");
    }

    private function syncLive(RenewalService $renewals, bool $dry): void
    {
        $this->line('<comment>2. Sync live subscriptions from Razorpay</comment>');

        $rows = Subscription::query()
            ->nonTerminal()
            ->whereNotNull('gateway_subscription_id')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            try {
                $result = $renewals->renew($row, dryRun: $dry);
                $this->line("   #{$row->id} {$row->gateway_subscription_id} — {$result->summary()}");
            } catch (Throwable $e) {
                $this->line("   <error>#{$row->id} {$row->gateway_subscription_id} — {$e->getMessage()}</error>");
            }
        }

        if ($rows->isEmpty()) {
            $this->line('   none');
        }
    }

    private function dedupe(bool $dry): void
    {
        $this->line('<comment>3. Customers with more than one live subscription</comment>');

        /** @var Collection<int, Collection<int, Subscription>> $byUser */
        $byUser = Subscription::query()
            ->whereIn('status', self::LIVE)
            ->whereNotNull('gateway_subscription_id')
            ->get()
            ->groupBy('user_id')
            ->filter(fn (Collection $rows): bool => $rows->count() > 1);

        foreach ($byUser as $userId => $rows) {
            /*
             * Keep the one paid up furthest — the customer loses no time they
             * paid for. Ties go to the newest.
             */
            $keep = $rows->sortByDesc(fn (Subscription $s): string => sprintf(
                '%012d-%012d',
                $s->current_period_end?->getTimestamp() ?? 0,
                $s->id,
            ))->first();

            $this->line("   user #{$userId}: keep #{$keep->id} {$keep->gateway_subscription_id} (paid to {$keep->current_period_end?->format('d-m-Y')})");

            foreach ($rows as $row) {
                if ((int) $row->id === (int) $keep->id) {
                    continue;
                }

                $this->line("      cancel #{$row->id} {$row->gateway_subscription_id} ({$row->status->value}, paid to {$row->current_period_end?->format('d-m-Y')})");

                if (! $dry) {
                    $this->retire($row, 'duplicate live subscription', $keep);
                }
            }
        }

        if ($byUser->isEmpty()) {
            $this->line('   none');
        }
    }

    private function expireAbandoned(bool $dry): void
    {
        $this->line('<comment>4. Abandoned checkouts older than a day</comment>');

        $rows = Subscription::query()
            ->where('status', SubscriptionStatus::Pending)
            ->whereNotNull('gateway_subscription_id')
            ->whereNull('last_payment_at')
            ->where('created_at', '<', CarbonImmutable::now()->subDay())
            ->get()
            // A continuation waits for its start date on purpose — leave it.
            ->reject(fn (Subscription $s): bool => data_get($s->metadata, 'mandate_registered_at') !== null);

        foreach ($rows as $row) {
            $this->line("   cancel #{$row->id} {$row->gateway_subscription_id} (opened {$row->created_at?->format('d-m-Y')})");

            if (! $dry) {
                $this->retire($row, 'abandoned checkout');
            }
        }

        $this->line($rows->isEmpty() ? '   none' : "   {$rows->count()} cancelled");
    }

    /** Same shape as `SubscriptionService::retire()`, so webhooks treat these rows the same way. */
    private function retire(Subscription $row, string $reason, ?Subscription $keep = null): void
    {
        $metadata = (array) $row->metadata;
        $metadata['retired_reason'] = $reason;
        $metadata['retired_at'] = CarbonImmutable::now()->toIso8601String();

        if ($keep instanceof Subscription) {
            $metadata['superseded_by'] = (string) $keep->uuid;
        }

        $row->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => $row->ends_at ?? CarbonImmutable::now(),
            'next_billing_at' => null,
            'metadata' => $metadata,
        ])->save();

        CancelGatewaySubscriptionJob::dispatch((int) $row->id, $reason);
    }
}
