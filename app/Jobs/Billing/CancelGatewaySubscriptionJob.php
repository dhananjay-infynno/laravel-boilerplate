<?php

declare(strict_types=1);

namespace App\Jobs\Billing;

use App\Models\Subscription;
use App\Services\PaymentGatewayManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Cancel a subscription AT THE GATEWAY, immediately.
 *
 * ── Why this exists ─────────────────────────────────────────────────────────
 *
 * The bug it closes: when a customer's new subscription activated, the old one
 * was only marked `expired` in OUR table. At Razorpay it was still live, still
 * holding a mandate, still renewing — so the customer had two subscriptions and
 * both charged them. Retiring a subscription now always means telling Razorpay.
 *
 * A job, not an inline call: it is dispatched from inside webhook and checkout
 * transactions, and an HTTP call to Razorpay inside a DB transaction holds row
 * locks for as long as Razorpay takes to answer. Retried, because a dropped
 * cancel is a double charge next month.
 *
 * ── Already-ended is success ────────────────────────────────────────────────
 *
 * Razorpay answers 400 for a subscription that is already cancelled, completed
 * or expired. All three mean the thing we wanted is true, so they end the job
 * quietly instead of burning five retries and paging somebody.
 */
final class CancelGatewaySubscriptionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(
        public readonly int $subscriptionId,
        public readonly string $reason,
    ) {
        $this->onQueue('billing');
    }

    public function handle(PaymentGatewayManager $gateways): void
    {
        $subscription = Subscription::query()->find($this->subscriptionId);

        if (! $subscription instanceof Subscription || blank($subscription->gateway_subscription_id)) {
            return;
        }

        try {
            $gateways->driver((string) $subscription->gateway)
                ->cancelSubscription($subscription, atPeriodEnd: false);
        } catch (RuntimeException $e) {
            if (preg_match('/not cancellable in (cancelled|completed|expired) status|already been cancelled/i', $e->getMessage()) === 1) {
                return;
            }

            throw $e;
        }

        $metadata = (array) $subscription->metadata;
        $metadata['gateway_cancelled_at'] = now()->toIso8601String();
        $metadata['gateway_cancel_reason'] = $this->reason;

        $subscription->forceFill(['metadata' => $metadata])->save();

        Log::info('Subscription cancelled at the gateway.', [
            'subscription_id' => $subscription->id,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'reason' => $this->reason,
        ]);
    }

    public function failed(?Throwable $e): void
    {
        // A live mandate we meant to kill. Next month it charges somebody who
        // has already moved on — this one needs a person, today.
        Log::critical('Could not cancel a superseded subscription at the gateway — cancel it in the Razorpay Dashboard.', [
            'subscription_id' => $this->subscriptionId,
            'reason' => $this->reason,
            'error' => $e?->getMessage(),
        ]);
    }
}
