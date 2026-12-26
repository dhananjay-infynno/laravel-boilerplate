<?php

declare(strict_types = 1);

namespace App\Services\Billing;

use Throwable;
use App\Models\User;
use App\Models\PlanPrice;
use Carbon\CarbonImmutable;
use App\Models\Subscription;
use App\DataObjects\BillingState;
use App\Enums\SubscriptionStatus;
use Illuminate\Support\Facades\Log;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The customer's side of billing: where they stand, and acting on it.
 *
 * Built to behave the way Claude's and Cursor's subscriptions do:
 *
 *   - One subscription per customer, renewed automatically by its mandate.
 *   - Cancel keeps everything until the end of the paid period.
 *   - Before it ends, "Keep my plan" continues it with no gap.
 *   - A failed renewal is fixed by paying THAT renewal — never by starting a
 *     second subscription beside it.
 *   - After it ends, "Renew" brings the same plan back in one tap.
 *
 * `state()` decides which of those applies; `renew()` carries it out. Both
 * apps render `state()` rather than reasoning about raw statuses, so they can
 * no longer disagree about what a customer is allowed to do.
 */
final readonly class CustomerBillingService
{
    /** A checkout older than this is not offered back — Razorpay has expired it (`expire_by`). */
    private const CHECKOUT_REUSE_HOURS = 23;

    public function __construct(
        private SubscriptionService $subscriptions,
        private RenewalService $renewals,
    ) {}

    public function state(User $user): BillingState
    {
        $this->refreshIfStale($user);

        $userId = (int) $user->id;
        $current = $this->subscriptions->currentFor($userId);
        $pending = $this->pendingCheckout($userId);

        if ($current instanceof Subscription) {
            return match ($current->status) {
                SubscriptionStatus::Trialing => $this->trialState($current, $pending),
                SubscriptionStatus::PastDue => $this->pastDueState($current),
                SubscriptionStatus::Paused => new BillingState($current, BillingState::NONE, (string) __('billing.state.paused')),
                default => $current->cancel_at_period_end
                    ? $this->endingState($current, $pending)
                    : $this->activeState($current),
            };
        }

        if ($pending instanceof Subscription && $this->isReusable($pending)) {
            return $this->completeCheckoutState($pending);
        }

        $ended = Subscription::query()
            ->with('plan')
            ->where('user_id', $userId)
            ->whereIn('status', [SubscriptionStatus::Cancelled, SubscriptionStatus::Expired])
            ->whereNotNull('gateway_subscription_id')
            ->whereNotNull('last_payment_at')
            ->latest('id')
            ->first();

        if ($ended instanceof Subscription && $ended->plan !== null) {
            $endedOn = $ended->ends_at ?? $ended->current_period_end;

            return new BillingState(
                subscription: $ended,
                action: BillingState::RENEW,
                message: $endedOn !== null
                    ? (string) __('billing.state.ended_on', ['plan' => $ended->plan->name, 'date' => $this->day($endedOn)])
                    : (string) __('billing.state.ended', ['plan' => $ended->plan->name]),
                renewalAmount: $this->priceOf($ended),
                currencyCode: $this->currencyOf($ended),
                renewPlanCode: $this->renewablePlanCode($ended),
                endsOn: $endedOn,
            );
        }

        return new BillingState(null, BillingState::SUBSCRIBE, (string) __('billing.state.choose'));
    }

    /**
     * Do the one thing `state()` says the customer can do.
     *
     * Returns everything the app needs to open Razorpay's page — the same shape
     * as a checkout intent, plus `mode` saying which kind of page it is.
     *
     * @return array<string, mixed>
     */
    public function renew(User $user, ?string $planCode = null): array
    {
        $state = $this->state($user);

        return match ($state->action) {
            BillingState::PAY_NOW => $this->payNow($state),
            BillingState::COMPLETE_CHECKOUT => $planCode !== null && $planCode !== $state->subscription?->plan?->code
                // A different plan than the checkout they abandoned: start that one.
                ? $this->checkout($user, $planCode)
                : $this->intentFromUrl('checkout', (string) $state->payUrl, $state),
            BillingState::RESUME => $this->continuePlan($user, $state, $planCode),
            BillingState::RENEW, BillingState::SUBSCRIBE => $this->checkout(
                $user,
                $planCode ?? $state->renewPlanCode
                    ?? throw new UnprocessableEntityHttpException((string) __('billing.errors.choose_plan')),
            ),
            default => throw new ConflictHttpException(
                $state->renewsOn !== null
                    ? (string) __('billing.errors.renews_automatically', ['date' => $state->renewsOn->format('d-m-Y')])
                    : (string) __('billing.errors.nothing_to_renew')
            ),
        };
    }

    /* ── States ──────────────────────────────────────────────────────── */

    private function activeState(Subscription $current): BillingState
    {
        $renewsOn = $current->next_billing_at ?? $current->current_period_end;
        $syncing = $renewsOn !== null && $renewsOn->isPast();
        $amount = $this->priceOf($current);
        $currency = $this->currencyOf($current);
        $method = $this->methodLabel($current->mandate_method);

        return new BillingState(
            subscription: $current,
            action: BillingState::NONE,
            message: $syncing
                ? (string) __('billing.state.syncing')
                : ($renewsOn !== null
                    ? $this->renewsMessage($this->day($renewsOn), $amount !== null ? $this->money($amount, $currency) : null, $method)
                    : (string) __('billing.state.active')),
            renewalAmount: $amount,
            currencyCode: $currency,
            renewsOn: $syncing ? null : $renewsOn,
            autoRenew: true,
            syncing: $syncing,
        );
    }

    private function endingState(Subscription $current, ?Subscription $pending): BillingState
    {
        $endsOn = $current->current_period_end;
        $continuation = $pending !== null
            && data_get($pending->metadata, 'continues_subscription') === (string) $current->uuid
            ? $pending
            : null;

        // The continuation is authorised: the plan carries on, nothing to do.
        if ($continuation !== null && data_get($continuation->metadata, 'mandate_registered_at') !== null) {
            $startsOn = $continuation->next_billing_at ?? $endsOn;

            return new BillingState(
                subscription: $current,
                action: BillingState::NONE,
                message: $startsOn !== null
                    ? (string) __('billing.state.continues_on', ['date' => $this->day($startsOn)])
                    : (string) __('billing.state.continues'),
                renewalAmount: $this->priceOf($continuation),
                currencyCode: $this->currencyOf($continuation),
                renewsOn: $startsOn,
                continuesOn: $startsOn,
                autoRenew: true,
            );
        }

        // Started "keep my plan" but did not finish authorising it.
        if ($continuation !== null && $this->isReusable($continuation)) {
            return new BillingState(
                subscription: $current,
                action: BillingState::COMPLETE_CHECKOUT,
                message: $endsOn !== null
                    ? (string) __('billing.state.finish_autopay', ['date' => $this->day($endsOn)])
                    : (string) __('billing.state.finish_autopay_nodate'),
                payUrl: (string) data_get($continuation->metadata, 'checkout_url'),
                renewalAmount: $this->priceOf($continuation),
                currencyCode: $this->currencyOf($continuation),
                endsOn: $endsOn,
            );
        }

        return new BillingState(
            subscription: $current,
            action: BillingState::RESUME,
            message: $endsOn !== null
                ? (string) __('billing.state.ends_on', ['date' => $this->day($endsOn)])
                : (string) __('billing.state.ending'),
            renewalAmount: $this->priceOf($current),
            currencyCode: $this->currencyOf($current),
            renewPlanCode: $this->renewablePlanCode($current),
            endsOn: $endsOn,
        );
    }

    private function pastDueState(Subscription $current): BillingState
    {
        $invoice = (array) data_get($current->metadata, 'open_invoice', []);
        $amount = $invoice['amount_due'] ?? $this->priceOf($current);
        $currency = $invoice['currency_code'] ?? $this->currencyOf($current);
        $graceEnds = $current->grace_ends_at;

        return new BillingState(
            subscription: $current,
            action: BillingState::PAY_NOW,
            message: $this->pastDueMessage(
                $amount !== null ? $this->money((string) $amount, $currency) : null,
                $graceEnds !== null && $graceEnds->isFuture() ? $this->day($graceEnds) : null,
            ),
            payUrl: $invoice['url'] ?? null,
            payOrderId: isset($invoice['order_id']) && is_string($invoice['order_id']) ? $invoice['order_id'] : null,
            amountDue: $amount,
            currencyCode: $currency,
            endsOn: $graceEnds,
        );
    }

    private function trialState(Subscription $trial, ?Subscription $pending): BillingState
    {
        if ($pending instanceof Subscription && $this->isReusable($pending)) {
            return $this->completeCheckoutState($pending);
        }

        $endsOn = $trial->trial_ends_at;

        return new BillingState(
            subscription: $trial,
            action: BillingState::SUBSCRIBE,
            message: $endsOn !== null && $endsOn->isFuture()
                ? (string) __('billing.state.trial_on', ['date' => $this->day($endsOn)])
                : (string) __('billing.state.trial_ended'),
            endsOn: $endsOn,
        );
    }

    private function completeCheckoutState(Subscription $pending): BillingState
    {
        return new BillingState(
            subscription: $pending,
            action: BillingState::COMPLETE_CHECKOUT,
            message: (string) __('billing.state.complete', ['plan' => $pending->plan?->name ?? __('billing.state.a_plan')]),
            payUrl: (string) data_get($pending->metadata, 'checkout_url'),
            renewalAmount: $this->priceOf($pending),
            currencyCode: $this->currencyOf($pending),
            renewPlanCode: $pending->plan?->code,
        );
    }

    /* ── Actions ─────────────────────────────────────────────────────── */

    /**
     * Pay the CURRENT subscription's failed renewal.
     *
     * Not a new subscription — that was the old behaviour, and it left the
     * customer with two mandates. Paying this invoice settles the cycle at
     * Razorpay, moves a halted subscription back to active on its own, and
     * the webhook brings it back here.
     *
     * @return array<string, mixed>
     */
    private function payNow(BillingState $state): array
    {
        $url = $state->payUrl;

        // We have not fetched the invoice yet (no sync since it failed). Ask now.
        $orderId = $state->payOrderId;

        if ($url === null && $state->subscription !== null) {
            $result = $this->renewals->renew($state->subscription);
            $url = $result->openInvoice['short_url'] ?? null;
            $orderId = $result->openInvoice['order_id'] ?? null;

            if ($url === null && $result->changed()) {
                // The sync found it already paid — nothing is owed any more.
                throw new ConflictHttpException((string) __('billing.errors.just_paid'));
            }
        }

        if ($url === null) {
            throw new ConflictHttpException((string) __('billing.errors.no_link_yet'));
        }

        return array_replace($this->intentFromUrl('pay_invoice', $url, $state), [
            'razorpay_order_id' => is_string($orderId) && $orderId !== '' ? $orderId : null,
        ]);
    }

    /**
     * "Keep my plan" — a continuation starting when the current one ends.
     *
     * @return array<string, mixed>
     */
    private function continuePlan(User $user, BillingState $state, ?string $planCode): array
    {
        $current = $state->subscription
            ?? throw new ConflictHttpException((string) __('billing.errors.no_plan_to_continue'));

        $intent = $this->subscriptions->checkout(
            $user,
            $planCode ?? $state->renewPlanCode ?? (string) $current->plan?->code,
            continues: $current,
        );

        return $intent->toArray() + [
            'mode' => 'continue',
            'starts_on' => $current->current_period_end?->format('d-m-Y'),
            'amount_due' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function checkout(User $user, string $planCode): array
    {
        return $this->subscriptions->checkout($user, $planCode)->toArray() + [
            'mode' => 'checkout',
            'starts_on' => null,
            'amount_due' => null,
        ];
    }

    /**
     * The intent shape for a page we already have the URL of.
     *
     * Same keys as `CheckoutIntent::toArray()`, so both apps open it with the
     * launcher they already use for checkout.
     *
     * @return array<string, mixed>
     */
    private function intentFromUrl(string $mode, string $url, BillingState $state): array
    {
        return [
            'gateway' => $state->subscription?->gateway,
            'razorpay_subscription_id' => $state->subscription?->gateway_subscription_id,
            'key_id' => (string) config('razorpay.key'),
            'plan_code' => $state->subscription?->plan?->code,
            'amount' => $state->amountDue ?? $state->renewalAmount,
            'currency_code' => $state->currencyCode,
            'prefill' => [],
            'notes' => [],
            'hosted_url' => $url,
            // Only an invoice payment has one — see payNow().
            'razorpay_order_id' => null,
            'mode' => $mode,
            'starts_on' => null,
            'amount_due' => $state->amountDue,
        ];
    }

    /* ── Keeping the state honest ───────────────────────────────────── */

    /**
     * Ask Razorpay before showing a date that has already passed.
     *
     * "Next due 2 Oct" on 6 Oct is what happens when nothing told us about the
     * renewal — no webhook reached this server, no scheduler ran. Rather than
     * display a stale date as fact, the first look at the billing screen after
     * a due date (or with a payment outstanding, or a checkout in progress)
     * syncs that subscription from Razorpay.
     *
     * Throttled per subscription — once a minute while something is in flight,
     * once every ten minutes otherwise — so a busy screen never turns into a
     * request per page view against Razorpay.
     */
    private function refreshIfStale(User $user): void
    {
        $now = CarbonImmutable::now();

        $rows = Subscription::query()
            ->where('user_id', $user->id)
            ->nonTerminal()
            ->whereNotNull('gateway_subscription_id')
            ->where(function ($q) use ($now): void {
                $q->where('current_period_end', '<=', $now)
                    ->orWhere('next_billing_at', '<=', $now)
                    ->orWhere('status', SubscriptionStatus::PastDue->value)
                    ->orWhere(fn ($p) => $p->where('status', SubscriptionStatus::Pending->value)
                        ->where('created_at', '>=', $now->subDay()));
            })
            ->get();

        foreach ($rows as $row) {
            $inFlight = in_array($row->status, [SubscriptionStatus::Pending, SubscriptionStatus::PastDue], true);

            if (! Cache::add("billing:state-sync:{$row->id}", 1, $inFlight ? 60 : 600)) {
                continue;
            }

            try {
                $this->renewals->renew($row);
            } catch (Throwable $e) {
                // The screen still renders from what we have; `syncing` says so.
                Log::warning('Billing state sync failed.', [
                    'subscription_id' => $row->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    private function pendingCheckout(int $userId): ?Subscription
    {
        return Subscription::query()
            ->with('plan')
            ->where('user_id', $userId)
            ->where('status', SubscriptionStatus::Pending)
            ->whereNotNull('gateway_subscription_id')
            ->latest('id')
            ->first();
    }

    /** Fresh enough that Razorpay still accepts payment on its link. */
    private function isReusable(Subscription $pending): bool
    {
        $created = data_get($pending->metadata, 'checkout_created_at');

        return filled(data_get($pending->metadata, 'checkout_url'))
            && is_string($created)
            && CarbonImmutable::parse($created)->gt(CarbonImmutable::now()->subHours(self::CHECKOUT_REUSE_HOURS));
    }

    /** The plan to bring back, if it is still sold. */
    private function renewablePlanCode(Subscription $subscription): ?string
    {
        $plan = $subscription->plan;

        if ($plan === null || ! $plan->is_active) {
            return null;
        }

        $sold = PlanPrice::query()
            ->where('plan_id', $plan->id)
            ->where('is_active', true)
            ->whereNotNull('gateway_plan_id')
            ->exists();

        return $sold ? (string) $plan->code : null;
    }

    private function priceOf(Subscription $subscription): ?string
    {
        $price = $subscription->plan_price_id !== null
            ? PlanPrice::query()->find($subscription->plan_price_id)
            : null;

        return $price instanceof PlanPrice ? (string) $price->amount : null;
    }

    private function currencyOf(Subscription $subscription): string
    {
        $price = $subscription->plan_price_id !== null
            ? PlanPrice::query()->find($subscription->plan_price_id)
            : null;

        return $price instanceof PlanPrice ? (string) $price->currency_code : 'INR';
    }

    private function methodLabel(?string $method): ?string
    {
        return match ($method) {
            'upi', 'upi_autopay' => (string) __('billing.method.upi_autopay'),
            'card' => (string) __('billing.method.card'),
            'emandate', 'netbanking' => (string) __('billing.method.bank_mandate'),
            null, '' => null,
            default => $method,
        };
    }

    /**
     * The customer-facing sentences are in the request's language; dates are
     * `dd-mm-yyyy`, the app-wide format, so no month name needs translating.
     */
    private function day(\DateTimeInterface $date): string
    {
        return $date->format('d-m-Y');
    }

    private function renewsMessage(string $date, ?string $amount, ?string $method): string
    {
        $key = 'billing.state.renews_on' . ($amount !== null ? '_amount' : '') . ($method !== null ? '_method' : '');

        return (string) __($key, ['date' => $date, 'amount' => $amount, 'method' => $method]);
    }

    private function pastDueMessage(?string $amount, ?string $graceUntil): string
    {
        $key = 'billing.state.past_due' . ($amount !== null ? '_amount' : '') . ($graceUntil !== null ? '_grace' : '');

        return (string) __($key, ['amount' => $amount, 'date' => $graceUntil]);
    }

    /** `₹99.00` — for people, never computed with. */
    private function money(string $amount, ?string $currency): string
    {
        return ($currency === null || $currency === 'INR' ? '₹' : $currency . ' ') . $amount;
    }
}
