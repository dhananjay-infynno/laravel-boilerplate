<?php

declare(strict_types=1);

namespace App\Console\Commands\Billing;

use App\Jobs\Billing\ProcessRazorpayWebhookJob;
use App\Models\PaymentEvent;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * `php artisan billing:replay-webhooks`
 *
 * Re-queues gateway webhooks that were received and stored but never applied.
 *
 * ── How a webhook gets stuck ────────────────────────────────────────────────
 *
 * The webhook controller writes the payload to `payment_events` and returns
 * 200 before anything else happens, so Razorpay considers it delivered. If the
 * job that applies it then never succeeds — the worker was down and the `jobs`
 * row was lost to a reset, a deploy killed it mid-run, or five attempts failed
 * against a Razorpay API blip — the event sits at `pending` or `failed`
 * forever. Razorpay will not resend it: from its side, delivery worked.
 *
 * Nothing re-tried those. This does, and it is safe to: the job skips events
 * already `processed`, and everything it calls is idempotent on the gateway's
 * own ids.
 *
 * ── Two thresholds ──────────────────────────────────────────────────────────
 *
 * `--older-than` keeps it off events a healthy worker is about to pick up —
 * replaying those would just queue duplicates. `--max-attempts` stops a
 * genuinely malformed event being retried every ten minutes for ever; past it,
 * the event needs a person, and the admin Webhooks tab shows it as failed with
 * its error.
 */
final class ReplayWebhooksCommand extends Command
{
    protected $signature = 'billing:replay-webhooks
                            {--older-than=10 : Only events received at least this many minutes ago}
                            {--max-attempts=10 : Leave events alone once they have been tried this many times}
                            {--limit=200 : Maximum events to re-queue in one run}';

    protected $description = 'Re-queue gateway webhooks that were stored but never applied';

    public function handle(): int
    {
        $cutoff = CarbonImmutable::now()->subMinutes(max(1, (int) $this->option('older-than')));

        $events = PaymentEvent::query()
            ->unprocessed()
            ->where('created_at', '<=', $cutoff)
            ->where('attempts', '<', max(1, (int) $this->option('max-attempts')))
            // Oldest first: a renewal's `subscription.charged` should be
            // applied before a later `subscription.updated` for the same sub.
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get(['id', 'event_type', 'status', 'attempts']);

        foreach ($events as $event) {
            ProcessRazorpayWebhookJob::dispatch((int) $event->id);
        }

        $this->info($events->isEmpty()
            ? 'No stuck webhooks.'
            : "Re-queued {$events->count()} stuck webhook(s) onto the billing queue.");

        if ($events->isNotEmpty()) {
            // A non-zero count on a healthy system means the worker is not
            // keeping up or not running. Say so where somebody will see it.
            logger()->warning('Stuck gateway webhooks re-queued.', [
                'count' => $events->count(),
                'ids' => $events->pluck('id')->all(),
            ]);
        }

        $abandoned = PaymentEvent::query()
            ->unprocessed()
            ->where('attempts', '>=', max(1, (int) $this->option('max-attempts')))
            ->count();

        if ($abandoned > 0) {
            $this->warn("{$abandoned} webhook(s) have exhausted their attempts and need a person — Admin → Payments → Webhooks.");
        }

        return self::SUCCESS;
    }
}
