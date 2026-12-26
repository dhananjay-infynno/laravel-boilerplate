<?php

declare(strict_types = 1);

namespace App\Services;

use App\Models\Plan;
use App\Models\User;
use App\Support\Dates;
use App\Support\Money;
use App\Models\Account;
use App\Models\Payment;
use App\Models\PlanPrice;
use Carbon\CarbonImmutable;
use App\Enums\PaymentStatus;
use App\Models\Subscription;
use App\Enums\WebhookEventType;
use App\DataObjects\WebhookEvent;
use App\Enums\SubscriptionStatus;
use Illuminate\Support\Facades\DB;
use App\DataObjects\CheckoutIntent;
use Illuminate\Support\Facades\Log;
use App\Jobs\Billing\IssueInvoiceJob;
use App\Services\Billing\GatewayCustomerService;
use App\Jobs\Billing\CancelGatewaySubscriptionJob;
use App\Notifications\Billing\PaymentFailedNotice;
use App\Exceptions\Domain\DowngradeBlockedException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use App\Notifications\Billing\MandateRevoked as MandateRevokedNotice;

/**
 * The subscription state machine — `docs/03-BILLING.md` §5.
 *
 *   trialing ──▶ active ──▶ past_due ──▶ expired
 *                  │            │
 *                  └── cancelled ┘
 *
 * THE RULE THAT MATTERS MOST:
 *
 *   Entitlements are granted ONLY by a verified webhook. Never by a client
 *   callback.
 *
 * The client's `verify` call is attacker-controlled input. Treating it as proof
 * of payment is the single most common way small SaaS products get free
 * subscriptions farmed off them — it exists here purely so the UI can say
 * "activating..." instead of polling.
 */
final readonly class SubscriptionService
{
    public function __construct(
        private PaymentGatewayManager $gateways,
        private EntitlementService $entitlements,
        private GatewayCustomerService $customers,
    ) {}

    /**
     * Start checkout. Creates the gateway subscription and a LOCAL row that is
     * not yet active — activation waits for the webhook.
     *
     * ── ONE live subscription per customer ──────────────────────────────────
     *
     * This is the rule the whole of billing now hangs off, and the bug it
     * closes was real: renewing created a second Razorpay subscription beside
     * the first, nothing cancelled the first at Razorpay, and both renewed.
     *
     *   - A customer holding a PAID subscription (active, past due, paused)
     *     cannot open another checkout. Past due pays its open invoice; active
     *     changes plan; ending-soon continues via `$continues`. The caller —
     *     `CustomerBillingService::renew()` — routes each of those.
     *
     *   - Every abandoned checkout is cancelled AT RAZORPAY before a new one is
     *     created, not merely marked expired here — an abandoned checkout is
     *     still payable at Razorpay, and paying it starts a second mandate.
     *
     * ── `$continues`: keeping a plan whose cancellation is scheduled ────────
     *
     * Razorpay cannot undo a scheduled cancellation, and a cancelled
     * subscription can never be reactivated. So "keep my plan" is a NEW
     * subscription whose first charge is the moment the old one ends —
     * authorised now, charged then. No gap, no overlap, no double charge.
     */
    public function checkout(
        User $user,
        string $planCode,
        ?Subscription $continues = null,
    ): CheckoutIntent {
        $gateway = $this->gateways->for($user);

        /** @var Plan $plan */
        $plan = Plan::query()->where('code', $planCode)->where('is_active', true)->firstOrFail();

        // Second lock behind the hidden plan list: a ₹1 test plan is never sold in production.
        if ($plan->isDevOnly() && app()->isProduction()) {
            throw new ConflictHttpException((string) __('billing.plan_unavailable'));
        }

        /** @var PlanPrice $price */
        $price = PlanPrice::query()
            ->where('plan_id', $plan->id)
            ->where('gateway', $gateway->code())
            ->where('currency_code', $user->currency_code ?: 'INR')
            ->where('is_active', true)
            ->firstOrFail();

        $this->guardDowngrade($user, $plan);

        $current = $this->currentFor((int) $user->id);

        $startAt = $this->guardSingleLive($current, $continues);

        /*
         * A repeat of a checkout we just opened gets THAT checkout back.
         *
         * A double click, a retry after a dropped response, the same plan
         * chosen in a second tab: minting a fresh gateway subscription each
         * time leaves several open checkouts, each a mandate the customer could
         * authorise. Handing back the one already open means there is only
         * ever one thing to pay.
         */
        $reusable = $this->reusableCheckout($user, $plan, $price, $continues);

        if ($reusable instanceof CheckoutIntent) {
            return $reusable;
        }

        /*
         * The gateway customer exists BEFORE anything can be charged.
         *
         * Created once per user and reused, so every payment Razorpay records
         * traces to a customer carrying our user uuid in its notes. Razorpay
         * attaches the customer to the subscription itself at authorisation —
         * its API refuses a customer_id here — so this is the record we expect
         * it to pick, checked when the authorisation webhook lands.
         */
        $customerId = $this->customers->ensure($user, $gateway);

        $intent = $gateway->createSubscription($user, $price, $startAt);

        DB::transaction(function () use ($user, $plan, $price, $gateway, $intent, $current, $customerId, $continues, $startAt): void {
            /*
             * Retire every earlier checkout that was never paid for — HERE and
             * at Razorpay.
             *
             * Marking them expired only in this table was the half that let
             * duplicates happen: the Razorpay subscription behind each one was
             * still `created` and still payable through its link.
             */
            $abandoned = Subscription::query()
                ->where('user_id', $user->id)
                ->whereNotNull('gateway_subscription_id')
                ->where('gateway_subscription_id', '!=', $intent->gatewaySubscriptionId)
                ->where('status', SubscriptionStatus::Pending)
                ->whereNull('last_payment_at')
                ->get();

            foreach ($abandoned as $row) {
                $this->retire($row, reason: 'replaced by a newer checkout');
            }

            Subscription::updateOrCreate(
                ['gateway' => $gateway->code(), 'gateway_subscription_id' => $intent->gatewaySubscriptionId],
                [
                    'user_id' => $user->id,
                    'plan_id' => $plan->id,
                    'plan_price_id' => $price->id,
                    /*
                     * PENDING, not trialing.
                     *
                     * This row represents an intention to pay, nothing more.
                     * `governing()` skips pending rows, so the user's real
                     * subscription — their trial, or the plan they are ending —
                     * keeps governing until the webhook lands. They lose
                     * nothing by starting a checkout and gain nothing until it
                     * is paid.
                     */
                    'status' => SubscriptionStatus::Pending,
                    /*
                     * Carried over so that WHEN this row is activated the trial
                     * date is not lost. It grants nothing while pending.
                     */
                    'trial_ends_at' => $current?->trial_ends_at,
                    'mandate_max_amount' => config('razorpay.mandate_max_amount'),
                    // What we expect Razorpay to attach. Overwritten with what
                    // it actually attached when the mandate is authorised.
                    'gateway_customer_id' => $customerId,
                    'next_billing_at' => $startAt,
                    'metadata' => array_filter([
                        // So the app can offer "finish paying" with the SAME
                        // link instead of minting another subscription.
                        'checkout_url' => $intent->hostedUrl,
                        'checkout_created_at' => CarbonImmutable::now()->toIso8601String(),
                        'continues_subscription' => $continues?->uuid,
                        'starts_at' => $startAt?->toIso8601String(),
                    ]),
                ],
            );
        });

        $this->entitlements->forget((int) $user->id);

        return $intent;
    }

    /**
     * Apply a canonical webhook event.
     *
     * MUST be idempotent: gateways retry, and a duplicated `subscription.charged`
     * must not extend the period twice. The caller dedupes on
     * `payment_events.event_id`; this method also tolerates replays on its own.
     */
    public function applyWebhook(WebhookEvent $event): void
    {
        if ($event->isIgnorable()) {
            return;
        }

        $subscription = $this->locateSubscription($event);

        if (! $subscription instanceof Subscription) {
            // A webhook for a subscription we have never seen. Logged rather
            // than thrown: throwing makes Razorpay retry forever, and the
            // hourly reconcile job repairs genuine gaps.
            Log::warning('Webhook for unknown subscription.', [
                'event' => $event->type->value,
                'gateway_subscription_id' => $event->gatewaySubscriptionId,
            ]);

            return;
        }

        if ($this->isRetired($subscription)) {
            $this->absorbEventForRetired($subscription, $event);

            return;
        }

        DB::transaction(function () use ($event, $subscription): void {
            match ($event->type) {
                WebhookEventType::SubscriptionAuthenticated => $this->recordMandate($subscription, $event),
                WebhookEventType::SubscriptionActivated => $this->activate($subscription, $event),
                WebhookEventType::SubscriptionRenewed => $this->renew($subscription, $event),
                WebhookEventType::SubscriptionUpdated => $this->applyPlanChange($subscription, $event),
                WebhookEventType::SubscriptionPaymentFailed => $this->markPastDue($subscription, $event),
                WebhookEventType::SubscriptionCancelled => $this->cancelLocal($subscription),
                WebhookEventType::SubscriptionPaused => $this->setStatus($subscription, SubscriptionStatus::Paused),
                WebhookEventType::SubscriptionResumed => $this->setStatus($subscription, SubscriptionStatus::Active),
                WebhookEventType::SubscriptionExpired => $this->setStatus($subscription, SubscriptionStatus::Expired),
                WebhookEventType::MandateRevoked => $this->revokeMandate($subscription),
                WebhookEventType::PaymentCaptured,
                WebhookEventType::PaymentFailed,
                WebhookEventType::PaymentRefunded,
                WebhookEventType::Unknown => null,
            };

            $this->customers->recordAttached($subscription, $event->gatewayCustomerId);

            // Runs for EVERY event, not just the payment ones: `subscription.charged`
            // carries a payment entity too, and it is the only place a renewal
            // payment is ever reported. It no-ops when there is no payment id.
            $this->recordPayment($subscription, $event);
        });

        // Entitlements are cached, so every state change must bust them or the
        // user keeps whatever access they had for up to 15 minutes.
        $this->entitlements->forget((int) $subscription->user_id);
    }

    /**
     * Move an active subscription to another plan.
     *
     * The client does NOT get to say when this takes effect — the direction of
     * the change decides.
     *
     * ── Upgrade: this cycle, difference charged now ─────────────────────────
     *
     * `schedule_change_at: now`. Razorpay prorates: it raises an invoice for the
     * difference between what is left of the old plan and the new one and
     * charges the existing mandate immediately, then bills the new amount at
     * every renewal after. ₹99 paid, moving to ₹129, means roughly ₹30 now and
     * ₹129 on the renewal date — the customer is not charged twice for the same
     * month.
     *
     * ── Downgrade: next cycle, nothing charged ──────────────────────────────
     *
     * `schedule_change_at: cycle_end`. Downgrading immediately would make
     * Razorpay REFUND the difference via a credit note, and would cut the
     * account cap while the user is still inside the period they paid the
     * higher rate for. So it waits, and `pending_plan_code` remembers it.
     *
     * ── The local row is not the source of truth ────────────────────────────
     *
     * Razorpay's rule for an immediate change is: "If the charge fails, the
     * Subscription is not updated." So writing `plan_id` here, before the money
     * moved, is the same class of bug as activating on checkout — the user's
     * card declines and the app shows them on the plan they failed to buy.
     *
     * Nothing about the plan is written locally. The `subscription.updated`
     * webhook — which Razorpay sends only once the proration charge has
     * succeeded — is what moves it.
     *
     * @see https://razorpay.com/docs/payments/subscriptions/update/
     */
    public function changePlan(Subscription $subscription, string $planCode): Subscription
    {
        /** @var Plan $newPlan */
        $newPlan = Plan::query()->where('code', $planCode)->where('is_active', true)->firstOrFail();

        if ((int) $newPlan->id === (int) $subscription->plan_id) {
            return $subscription;
        }

        /** @var User $user */
        $user = $subscription->user()->firstOrFail();

        // Always checked, even on an upgrade: the "upgrade" may be a change of
        // billing interval that also lowers the account cap.
        $this->guardDowngrade($user, $newPlan);

        $gateway = $this->gateways->driver((string) $subscription->gateway);

        /** @var PlanPrice $newPrice */
        $newPrice = PlanPrice::query()
            ->where('plan_id', $newPlan->id)
            ->where('gateway', $gateway->code())
            ->where('currency_code', $user->currency_code ?: 'INR')
            ->where('is_active', true)
            ->firstOrFail();

        $currentMax = (int) ($subscription->plan?->max_accounts ?? 0);
        $isDowngrade = (int) $newPlan->max_accounts < $currentMax;

        $gateway->changePlan($subscription, $newPrice, atCycleEnd: $isDowngrade);

        /*
         * Neither branch touches `plan_id`. See the docblock: an upgrade lands
         * when the proration charge clears, a downgrade lands at the cycle end,
         * and both arrive as webhooks. What is recorded here is the REQUEST, so
         * the screen can say "moving to Pro at your next renewal" or "confirming
         * your upgrade" rather than showing a change that has not happened.
         */
        $subscription->update([
            'metadata' => array_merge((array) $subscription->metadata, [
                'pending_plan_code' => (string) $newPlan->code,
                'pending_plan_effective' => $isDowngrade ? 'cycle_end' : 'now',
                'pending_plan_requested_at' => CarbonImmutable::now()->toIso8601String(),
            ]),
        ]);

        $this->entitlements->forget((int) $subscription->user_id);

        return $subscription->refresh();
    }

    /**
     * Cancel — the way every subscription product does it.
     *
     * ── Access is kept until the end of the period already paid for ─────────
     *
     * This used to set `status = cancelled` immediately. `cancelled` is a
     * TERMINAL status, terminal rows never govern entitlements, so pressing
     * Cancel locked a paying customer out on the spot — while the screen said
     * "your plan ends at the end of the period". Now an active subscription
     * stays `active` with `cancel_at_period_end`, keeps every entitlement,
     * and Razorpay is told to stop at cycle end. Its `subscription.cancelled`
     * webhook at that moment is what finally moves the row to `cancelled`.
     *
     * ── A past-due subscription ends now ────────────────────────────────────
     *
     * There is no paid-up period to run out, and Razorpay would otherwise keep
     * retrying the failed charge. So it is cancelled immediately, and access
     * ends with the grace window that was already running.
     */
    public function cancel(Subscription $subscription): Subscription
    {
        $gateway = $this->gateways->driver((string) $subscription->gateway);

        if ($subscription->status === SubscriptionStatus::Active) {
            $gateway->cancelSubscription($subscription, atPeriodEnd: true);

            $subscription->update([
                'cancel_at_period_end' => true,
                'cancelled_at' => CarbonImmutable::now(),
                // No renewal will be attempted. Showing a "next charge" date
                // for a plan that is ending would be a lie on the screen.
                'next_billing_at' => null,
            ]);
        } else {
            $gateway->cancelSubscription($subscription, atPeriodEnd: false);

            $subscription->update([
                'status' => SubscriptionStatus::Cancelled,
                'cancel_at_period_end' => false,
                'cancelled_at' => CarbonImmutable::now(),
                'ends_at' => CarbonImmutable::now(),
                'next_billing_at' => null,
            ]);
        }

        /*
         * A continuation the customer had already set up ("keep my plan") is
         * cancelled with it — otherwise cancelling would quietly leave a new
         * subscription waiting to charge them on the old one's end date.
         */
        Subscription::query()
            ->where('user_id', $subscription->user_id)
            ->where('status', SubscriptionStatus::Pending)
            ->get()
            ->filter(fn (Subscription $row): bool => data_get($row->metadata, 'continues_subscription') === (string) $subscription->uuid)
            ->each(fn (Subscription $row) => $this->retire($row, reason: 'the plan it continued was cancelled'));

        $this->entitlements->forget((int) $subscription->user_id);

        return $subscription->refresh();
    }

    /* ------------------------------------------------------------------ */

    /**
     * The one subscription that currently governs a user's access.
     *
     * Same rule EntitlementService uses — newest GOVERNING row — so the two can
     * never disagree about which subscription is in charge. Pending checkouts
     * are excluded: an unpaid intention is not a plan.
     */
    public function currentFor(int $userId): ?Subscription
    {
        return Subscription::query()
            ->with('plan')
            ->where('user_id', $userId)
            ->governing()
            ->latest('id')
            ->first();
    }

    /**
     * The checkout the user has open but not paid for, if any.
     *
     * Lets the screen say "waiting for your payment to confirm" instead of
     * either lying about the plan being active or pretending nothing happened.
     */
    public function pendingFor(int $userId): ?Subscription
    {
        return Subscription::query()
            ->with('plan')
            ->where('user_id', $userId)
            ->where('status', SubscriptionStatus::Pending)
            ->latest('id')
            ->first();
    }

    /**
     * The checkout this customer opened for this exact price in the last
     * half hour, if nothing has been paid on it — rebuilt as the same intent.
     *
     * Half an hour, not longer: well inside the gateway's own expiry for an
     * unauthorised subscription, so what we hand back can still be paid.
     */
    private function reusableCheckout(User $user, Plan $plan, PlanPrice $price, ?Subscription $continues): ?CheckoutIntent
    {
        /** @var Subscription|null $pending */
        $pending = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', SubscriptionStatus::Pending)
            ->where('plan_price_id', $price->id)
            ->whereNotNull('gateway_subscription_id')
            ->whereNull('last_payment_at')
            ->latest('id')
            ->first();

        if (! $pending instanceof Subscription) {
            return null;
        }

        $metadata = (array) $pending->metadata;
        $url = $metadata['checkout_url'] ?? null;
        $created = $metadata['checkout_created_at'] ?? null;

        if (! is_string($url) || $url === '' || ! is_string($created)) {
            return null;
        }

        if (CarbonImmutable::parse($created)->lt(CarbonImmutable::now()->subMinutes(30))) {
            return null;
        }

        // A continuation of a different plan is a different checkout.
        if (($metadata['continues_subscription'] ?? null) !== $continues?->uuid) {
            return null;
        }

        return new CheckoutIntent(
            gateway: (string) $pending->gateway,
            gatewaySubscriptionId: (string) $pending->gateway_subscription_id,
            keyId: (string) config('razorpay.key'),
            planCode: (string) $plan->code,
            amount: Money::normalise((string) $price->amount),
            currencyCode: (string) $price->currency_code,
            prefill: [
                'name' => $user->name,
                'email' => $user->email,
                'contact' => $user->phone,
            ],
            notes: ['user_uuid' => (string) $user->uuid],
            hostedUrl: $url,
        );
    }

    /**
     * Did WE take this subscription out of service?
     *
     * Only rows `retire()` marked — superseded, or an abandoned checkout we
     * replaced. A subscription that simply expired at Razorpay is not this:
     * events for it are ordinary and apply normally.
     */
    private function isRetired(Subscription $subscription): bool
    {
        $metadata = (array) $subscription->metadata;

        return $subscription->status === SubscriptionStatus::Expired
            && isset($metadata['retired_at']);
    }

    /**
     * An event for a subscription we retired. Never let it come back to life.
     *
     * Without this, `subscription.charged` for a superseded subscription ran
     * `renew()` — which sets the status back to ACTIVE — and the customer was
     * on two live plans again. That is the second half of the duplicate bug.
     *
     * Money that actually moved is still recorded: a payment row and an
     * invoice, because the customer was charged and the books must say so. But
     * no period is extended, the row stays expired, the gateway cancellation is
     * queued again in case the first one failed, and the payment is flagged for
     * a refund decision. Not refunded automatically — moving money back is a
     * call for a person, with the customer's history in front of them.
     */
    private function absorbEventForRetired(Subscription $subscription, WebhookEvent $event): void
    {
        $chargeTypes = [WebhookEventType::SubscriptionActivated, WebhookEventType::SubscriptionRenewed, WebhookEventType::PaymentCaptured];

        if (! in_array($event->type, $chargeTypes, true) || $event->gatewayPaymentId === null) {
            return;
        }

        DB::transaction(function () use ($subscription, $event): void {
            $this->recordPayment($subscription, $event);

            Payment::query()
                ->where('gateway_payment_id', $event->gatewayPaymentId)
                ->get()
                ->each(function (Payment $payment) use ($subscription): void {
                    $metadata = (array) $payment->metadata;
                    $metadata['refund_review'] = [
                        'reason' => 'charged on a subscription that had already been replaced',
                        'subscription_uuid' => (string) $subscription->uuid,
                        'superseded_by' => data_get($subscription->metadata, 'superseded_by'),
                        'flagged_at' => CarbonImmutable::now()->toIso8601String(),
                    ];
                    $payment->forceFill(['metadata' => $metadata])->save();
                });

            CancelGatewaySubscriptionJob::dispatch((int) $subscription->id, 'charged after being retired')->afterCommit();
        });

        Log::critical('Charge received on a retired subscription — customer may have been billed twice. Review for refund.', [
            'subscription_id' => $subscription->id,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'gateway_payment_id' => $event->gatewayPaymentId,
            'amount' => $event->amount,
            'superseded_by' => data_get($subscription->metadata, 'superseded_by'),
        ]);
    }

    /**
     * Refuse a second paid subscription, or return when a continuation starts.
     *
     * @return CarbonImmutable|null the continuation's start, or null for "now"
     *
     * @throws ConflictHttpException
     */
    private function guardSingleLive(?Subscription $current, ?Subscription $continues): ?CarbonImmutable
    {
        // A trial has no gateway subscription and no mandate: nothing to clash with.
        if (! $current instanceof Subscription || blank($current->gateway_subscription_id)) {
            if ($continues instanceof Subscription) {
                throw new ConflictHttpException((string) __('billing.errors.no_running_plan'));
            }

            return null;
        }

        if ($continues instanceof Subscription) {
            if ((int) $continues->id !== (int) $current->id || ! $current->cancel_at_period_end) {
                throw new ConflictHttpException((string) __('billing.errors.only_ending_plan'));
            }

            $end = $current->current_period_end;

            /*
             * The new subscription's first charge is the old one's last day.
             * Already past (or minutes away) means there is nothing left to
             * bridge — start now instead of asking Razorpay for a date it
             * will reject as being in the past.
             */
            return $end !== null && $end->gt(CarbonImmutable::now()->addMinutes(10)) ? $end : null;
        }

        throw new ConflictHttpException(match ($current->status) {
            SubscriptionStatus::PastDue => (string) __('billing.errors.past_due'),
            SubscriptionStatus::Paused => (string) __('billing.errors.paused'),
            default => $current->cancel_at_period_end
                ? (string) __('billing.errors.set_to_end')
                : (string) __('billing.errors.already_active'),
        });
    }

    /**
     * Take a subscription out of service — locally AND at the gateway.
     *
     * The gateway half is a queued job (see `CancelGatewaySubscriptionJob` on
     * why), dispatched after commit so a rolled-back transaction never cancels
     * a subscription it then failed to replace.
     */
    private function retire(Subscription $subscription, string $reason, ?Subscription $supersededBy = null): void
    {
        $metadata = (array) $subscription->metadata;
        $metadata['retired_reason'] = $reason;
        $metadata['retired_at'] = CarbonImmutable::now()->toIso8601String();

        if ($supersededBy instanceof Subscription) {
            $metadata['superseded_by'] = (string) $supersededBy->uuid;
        }

        $subscription->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => $subscription->ends_at ?? CarbonImmutable::now(),
            'next_billing_at' => null,
            'metadata' => $metadata,
        ])->save();

        if (filled($subscription->gateway_subscription_id)) {
            CancelGatewaySubscriptionJob::dispatch((int) $subscription->id, $reason)->afterCommit();
        }
    }

    /*
     * `resume()` lived here and called Razorpay's `/resume`, which only applies
     * to PAUSED subscriptions — so for a cancellation it failed every time.
     * Razorpay has no way to undo a scheduled cancellation; "keep my plan" is a
     * continuation subscription now. See `CustomerBillingService::renew()`.
     */

    /*
     * `reconcile()` lived here. It moved to `Billing\RenewalService`, which
     * does what it did — sync status and period from the gateway — and also
     * recovers charges this server never heard about, writes `next_billing_at`,
     * and keeps the dunning fields coherent. One engine for the CLI, the admin
     * panel and the scheduled sweep.
     */

    /* ------------------------------------------------------------------ */
    /* State transitions                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * The mandate is registered. NOTHING has been charged.
     *
     * Records the method so the UI can say "UPI Autopay set up, waiting for the
     * first payment", and leaves the status alone — it stays `pending`, which
     * grants nothing. Razorpay sends `subscription.activated` when the first
     * charge actually succeeds, and that is what promotes this row.
     */
    private function recordMandate(Subscription $subscription, WebhookEvent $event): void
    {
        $metadata = (array) $subscription->metadata;
        // In metadata rather than a column: it is informational, and adding a
        // column to subscriptions for it would mean a migration on a table that
        // is already correct.
        $metadata['mandate_registered_at'] ??= CarbonImmutable::now()->toIso8601String();

        $subscription->update([
            'mandate_method' => $event->method ?? $subscription->mandate_method,
            'metadata' => $metadata,
        ]);
    }

    /**
     * A plan change took effect at the gateway.
     *
     * Applied from the gateway's own `plan_id`, not from what we requested. For
     * an immediate upgrade Razorpay only reports the new plan once the prorated
     * difference has been captured, so this event arriving IS the confirmation
     * that the customer paid the difference. A failed proration charge means no
     * event and no local change — the user stays on what they are paying for.
     *
     * Also clears the pending-change note so the screen stops saying "moving
     * to Pro" once it has moved.
     */
    private function applyPlanChange(Subscription $subscription, WebhookEvent $event): void
    {
        if ($event->gatewayPlanId === null) {
            return;
        }

        /** @var PlanPrice|null $price */
        $price = PlanPrice::query()
            ->where('gateway', $event->gateway)
            ->where('gateway_plan_id', $event->gatewayPlanId)
            ->first();

        if (! $price instanceof PlanPrice) {
            // A plan id we do not know. Logged, not thrown — throwing makes
            // Razorpay retry forever, and reconciliation will catch real drift.
            Log::warning('subscription.updated names an unknown plan.', [
                'subscription_id' => $subscription->id,
                'gateway_plan_id' => $event->gatewayPlanId,
            ]);

            return;
        }

        $metadata = (array) $subscription->metadata;
        unset($metadata['pending_plan_code'], $metadata['pending_plan_effective'], $metadata['pending_plan_requested_at']);

        $subscription->update([
            'plan_id' => $price->plan_id,
            'plan_price_id' => $price->id,
            'metadata' => $metadata,
        ]);
    }

    private function activate(Subscription $subscription, WebhookEvent $event): void
    {
        /*
         * Retire every OTHER live row for this user — the trial they were on, a
         * checkout they abandoned, or the plan this one continues.
         *
         * At Razorpay TOO. This used to be a bare `update(['status' => expired])`,
         * which retired the row in our table and left its Razorpay subscription
         * running — mandate intact, renewing every cycle. That is how a customer
         * ended up with two subscriptions that both charged them. `retire()`
         * queues the gateway cancellation; for the plan being continued, which
         * Razorpay is already ending at cycle end, the job sees "already
         * cancelled" and stops.
         */
        $others = Subscription::query()
            ->where('user_id', $subscription->user_id)
            ->whereKeyNot($subscription->getKey())
            ->nonTerminal()
            ->get();

        foreach ($others as $other) {
            $this->retire($other, reason: 'superseded by a newer subscription', supersededBy: $subscription);
        }

        $subscription->update([
            'status' => SubscriptionStatus::Active,
            'current_period_start' => $event->currentPeriodStart,
            'current_period_end' => $event->currentPeriodEnd,
            'failed_payment_count' => 0,
            'grace_ends_at' => null,
            'mandate_method' => $event->method,
            'last_payment_at' => $event->occurredAt ?? CarbonImmutable::now(),
            'next_billing_at' => $event->nextChargeAt ?? $event->currentPeriodEnd,
        ]);
    }

    private function renew(Subscription $subscription, WebhookEvent $event): void
    {
        /*
         * Idempotency guard: if the period we are being told about is one we
         * have already recorded, this is a replay. Extending again would give
         * the customer a free month per duplicate delivery.
         */
        if ($event->currentPeriodEnd !== null
            && $subscription->current_period_end !== null
            && $this->sameMoment($subscription->current_period_end, $event->currentPeriodEnd)) {
            return;
        }

        /*
         * Never move the period BACKWARDS.
         *
         * Webhooks are not delivered in order, and renewal recovery may post a
         * charge older than one already applied. Either way, an event for an
         * earlier cycle than the one on record must not rewind
         * `current_period_end` — the customer would lose days they paid for.
         * The payment itself is still recorded: `recordPayment` runs after
         * this regardless, so the money and its invoice are not lost.
         */
        if ($event->currentPeriodEnd !== null
            && $subscription->current_period_end !== null
            && $event->currentPeriodEnd->lt($subscription->current_period_end)) {
            return;
        }

        $changes = [
            'status' => SubscriptionStatus::Active,
            'current_period_start' => $event->currentPeriodStart,
            'current_period_end' => $event->currentPeriodEnd,
            'failed_payment_count' => 0,
            'grace_ends_at' => null,
            'last_payment_at' => $event->occurredAt ?? CarbonImmutable::now(),
            /*
             * Razorpay's `charge_at` when the event carries it; otherwise the
             * period end, which is when a mandate renewal is attempted.
             * Nothing wrote this column before, so the Upcoming Payments
             * screen — which filters on it — was empty.
             */
            'next_billing_at' => $event->nextChargeAt ?? $event->currentPeriodEnd,
        ];

        // A downgrade scheduled for the cycle end lands HERE, on the first
        // renewal after it was requested. Applying it any earlier would cut the
        // account cap while the user was still paying the higher rate.
        $metadata = (array) $subscription->metadata;

        if (isset($metadata['pending_plan_code'])) {
            $pending = Plan::query()->where('code', $metadata['pending_plan_code'])->first();

            if ($pending instanceof Plan) {
                $changes['plan_id'] = $pending->id;
                $changes['plan_price_id'] = PlanPrice::query()
                    ->where('plan_id', $pending->id)
                    ->where('gateway', $subscription->gateway)
                    ->where('is_active', true)
                    ->value('id');
            }

            unset($metadata['pending_plan_code']);
            $changes['metadata'] = $metadata;
        }

        $subscription->update($changes);
    }

    private function markPastDue(Subscription $subscription, WebhookEvent $event): void
    {
        $graceDays = (int) config('razorpay.grace_days', 7);

        $subscription->update([
            'status' => SubscriptionStatus::PastDue,
            'failed_payment_count' => (int) $subscription->failed_payment_count + 1,
            // Set on the FIRST failure only — retries must not keep pushing the
            // deadline out, or a permanently failing card never locks.
            'grace_ends_at' => $subscription->grace_ends_at
                ?? CarbonImmutable::now()->addDays($graceDays),
            // The next RETRY, when Razorpay says. Keeps the at-risk row on the
            // Upcoming Payments screen with a real date instead of a stale one.
            'next_billing_at' => $event->nextChargeAt ?? $subscription->next_billing_at,
        ]);
    }

    private function cancelLocal(Subscription $subscription): void
    {
        $subscription->update([
            'status' => SubscriptionStatus::Cancelled,
            // Keep the date the customer asked; this webhook is when it took effect.
            'cancelled_at' => $subscription->cancelled_at ?? CarbonImmutable::now(),
            'ends_at' => CarbonImmutable::now(),
            'next_billing_at' => null,
        ]);
    }

    private function setStatus(Subscription $subscription, SubscriptionStatus $status): void
    {
        $subscription->update(['status' => $status]);
    }

    /**
     * The user killed the mandate at their bank or in their UPI app.
     *
     * No further charge is possible, so this is a cancellation whatever the
     * subscription currently says. Missing this leaves them `active` forever
     * while paying nothing.
     */
    private function revokeMandate(Subscription $subscription): void
    {
        $subscription->update([
            'mandate_revoked_at' => CarbonImmutable::now(),
            'status' => SubscriptionStatus::Cancelled,
            'cancelled_at' => CarbonImmutable::now(),
            'cancel_at_period_end' => true,
        ]);

        // Told explicitly, because the cancellation happened somewhere this
        // product cannot see. Without this the first the user hears of it is
        // their account locking a month later.
        $subscription->user?->notify(new MandateRevokedNotice($subscription));
    }

    private function recordPayment(Subscription $subscription, WebhookEvent $event): void
    {
        if ($event->gatewayPaymentId === null) {
            return;
        }

        $status = match ($event->type) {
            WebhookEventType::PaymentFailed, WebhookEventType::SubscriptionPaymentFailed => PaymentStatus::Failed,
            WebhookEventType::PaymentRefunded => PaymentStatus::Refunded,
            default => PaymentStatus::Captured,
        };

        // updateOrCreate on the gateway payment id — the same payment arrives
        // on both `payment.captured` and `subscription.charged`.
        $payment = Payment::updateOrCreate(
            ['gateway_payment_id' => $event->gatewayPaymentId],
            [
                'user_id' => $subscription->user_id,
                'subscription_id' => $subscription->id,
                'gateway' => $event->gateway,
                'amount' => $event->amount ?? Money::ZERO,
                'currency_code' => $event->currencyCode ?? 'INR',
                'status' => $status,
                'method' => $event->method,
                'failure_code' => $event->failureCode,
                'failure_message' => $event->failureMessage,
                /*
                 * The moment the money moved, not the moment we heard. Equal
                 * on a live webhook; days apart on a recovered renewal — and
                 * this date is printed on the invoice.
                 */
                'paid_at' => $status === PaymentStatus::Captured
                    ? ($event->occurredAt ?? CarbonImmutable::now())
                    : null,
            ],
        );

        if ($status === PaymentStatus::Captured) {
            /*
             * afterCommit, so the worker can never read a payment row that the
             * surrounding transaction has not written yet. IssueInvoiceJob is
             * itself idempotent on payment_id, so a duplicate dispatch from a
             * replayed webhook returns the existing invoice rather than burning
             * a second number out of the invoice series.
             */
            IssueInvoiceJob::dispatch((int) $payment->id)->afterCommit();
        }

        if ($status === PaymentStatus::Failed) {
            $subscription->user?->notify(new PaymentFailedNotice($subscription, $event->failureMessage));
        }
    }

    private function locateSubscription(WebhookEvent $event): ?Subscription
    {
        if ($event->gatewaySubscriptionId === null) {
            return null;
        }

        return Subscription::query()
            ->where('gateway', $event->gateway)
            ->where('gateway_subscription_id', $event->gatewaySubscriptionId)
            ->first();
    }

    /**
     * A Pro user with 35 accounts cannot silently land on Basic (20).
     *
     * The exception carries the empty, unused accounts so the client can offer
     * a two-tap cleanup rather than leaving the user to work it out.
     */
    private function guardDowngrade(User $user, Plan $newPlan): void
    {
        $current = Account::query()->where('user_id', $user->id)->count();

        if ($current <= (int) $newPlan->max_accounts) {
            return;
        }

        $suggested = Account::query()
            ->where('user_id', $user->id)
            ->where('is_main', false)
            ->where('current_balance', '0.0000')
            ->orderBy('sort_order')
            ->limit($current - (int) $newPlan->max_accounts)
            ->get()
            ->map(fn (Account $a): array => [
                'uuid' => (string) $a->uuid,
                'name' => (string) $a->name,
                'balance' => (string) $a->current_balance,
            ])
            ->all();

        throw new DowngradeBlockedException($current, (int) $newPlan->max_accounts, $suggested);
    }

    private function sameMoment(mixed $a, CarbonImmutable $b): bool
    {
        $left = Dates::toMoment($a);

        return $left !== null && $left->equalTo($b);
    }
}
