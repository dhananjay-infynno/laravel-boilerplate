<?php

declare(strict_types=1);

namespace App\Console\Commands\Billing;

use App\Exceptions\Billing\RenewalNotPossible;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\RenewalService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * `php artisan billing:renew`
 *
 * Brings subscription renewals up to date from Razorpay. The command-line face
 * of `Billing\RenewalService` — the admin Renew button and the scheduled
 * reconcile sweep run the same engine.
 *
 *     billing:renew you@example.com          one customer's subscription
 *     billing:renew sub_N9X…                  by Razorpay subscription id
 *     billing:renew 9b2c…-uuid                by our subscription uuid
 *     billing:renew --due                     everything that may have renewed unseen
 *     billing:renew --due --dry-run           report only — read the gateway, write nothing
 *     billing:renew you@example.com --notify  also send the payment link if a cycle is unpaid
 *
 * ── What it does NOT do ─────────────────────────────────────────────────────
 *
 * Charge anybody. Razorpay charges the mandate on its own schedule and offers
 * no API to make it charge on demand. This recovers every charge Razorpay
 * made that we never recorded — the outage case — and, for a cycle that is
 * genuinely unpaid, asks the customer to pay Razorpay's invoice link. It never
 * extends access that has not been paid for.
 *
 * ── After an outage ─────────────────────────────────────────────────────────
 *
 *     php artisan queue:retry all
 *     php artisan billing:replay-webhooks
 *     php artisan billing:renew --due
 *
 * And if the server was down more than 24 hours, re-enable the webhook in the
 * Razorpay Dashboard first — Razorpay disables it after a day of failures, and
 * until it is back on nothing new arrives for anybody.
 */
final class RenewSubscriptionsCommand extends Command
{
    protected $signature = 'billing:renew
                            {target? : Customer email, our subscription uuid, or a Razorpay sub_ id}
                            {--due : Every non-terminal subscription whose period or next charge has passed, or that is past due}
                            {--notify : Send the customer Razorpay\'s payment link for an unpaid cycle (at most once a day per invoice)}
                            {--force-notify : Send the link even if one went out in the last 24 hours}
                            {--dry-run : Read from Razorpay and report; write nothing, send nothing}
                            {--limit=500 : Maximum subscriptions to process with --due}';

    protected $description = 'Recover missed renewals from Razorpay and optionally send payment links for unpaid cycles';

    public function handle(RenewalService $renewals): int
    {
        $target = $this->argument('target');
        $due = (bool) $this->option('due');

        if (($target === null) === ! $due) {
            $this->error('Give either a target (email, uuid or sub_ id) or --due — exactly one.');

            return self::INVALID;
        }

        $subscriptions = $due
            ? RenewalService::dueQuery()->orderBy('id')->limit((int) $this->option('limit'))->get()
            : $this->resolve((string) $target);

        if ($subscriptions->isEmpty()) {
            $this->info($due ? 'Nothing due. Every renewal is accounted for.' : 'No renewable subscription found for that target.');

            return $due ? self::SUCCESS : self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('DRY RUN — reading from Razorpay only. Nothing will be written or sent.');
        }

        $changed = 0;
        $recovered = 0;
        $unpaid = 0;
        $failed = 0;

        foreach ($subscriptions as $subscription) {
            $label = sprintf('#%d %s', $subscription->id, $subscription->gateway_subscription_id);

            try {
                $result = $renewals->renew(
                    $subscription,
                    dryRun: $dryRun,
                    sendLink: (bool) $this->option('notify') || (bool) $this->option('force-notify'),
                    forceLink: (bool) $this->option('force-notify'),
                );
            } catch (RenewalNotPossible $e) {
                $this->line("  <comment>skip</comment>  {$label} — {$e->getMessage()}");

                continue;
            } catch (Throwable $e) {
                // One bad subscription must not stop the sweep. Logged with the
                // trace by Laravel's handler; summarised here for the operator.
                report($e);
                $failed++;
                $this->line("  <error>fail</error>  {$label} — {$e->getMessage()}");

                continue;
            }

            $changed += $result->changed() ? 1 : 0;
            $recovered += count($result->recovered);
            $unpaid += $result->openInvoice !== null ? 1 : 0;

            $tag = match (true) {
                $result->recovered !== [] => '<info>renewed</info>',
                $result->openInvoice !== null => '<comment>unpaid</comment>',
                $result->changed() => '<info>synced</info>',
                default => '  ok   ',
            };

            $this->line("  {$tag}  {$label} — {$result->summary()}");

            if ($result->openInvoice !== null && $result->openInvoice['short_url'] !== null && ! $result->linkSent) {
                // Printed so the operator can hand it over by WhatsApp or phone.
                $this->line("          pay link: {$result->openInvoice['short_url']}");
            }
        }

        $this->newLine();
        $this->info(sprintf(
            '%d checked · %d changed · %d missed charge(s) %s · %d unpaid · %d failed',
            $subscriptions->count(),
            $changed,
            $recovered,
            $dryRun ? 'found' : 'recovered',
            $unpaid,
            $failed,
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * An email resolves to that customer's subscriptions at the gateway,
     * newest first — normally one, but a customer mid-upgrade can have a
     * pending checkout beside their active plan, and both may need looking at.
     *
     * @return Collection<int, Subscription>
     */
    private function resolve(string $target): Collection
    {
        $target = trim($target);

        if (str_starts_with($target, 'sub_')) {
            return Subscription::query()->where('gateway_subscription_id', $target)->get();
        }

        if (str_contains($target, '@')) {
            $user = User::query()->where('email', strtolower($target))->first();

            return $user === null
                ? new Collection
                : Subscription::query()
                    ->where('user_id', $user->id)
                    ->whereNotNull('gateway_subscription_id')
                    ->nonTerminal()
                    ->latest('id')
                    ->get();
        }

        return Subscription::query()->where('uuid', $target)->get();
    }
}
