<?php

declare(strict_types = 1);

namespace App\Services\Billing;

use Throwable;
use App\Models\User;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use App\Models\Subscription;
use App\Enums\WebhookEventType;
use App\DataObjects\WebhookEvent;
use App\Enums\SubscriptionStatus;
use App\DataObjects\RenewalResult;
use App\DataObjects\GatewayInvoice;
use App\Services\Admin\AuditLogger;
use Illuminate\Support\Facades\Log;
use App\Services\EntitlementService;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Cache;
use App\Services\PaymentGatewayManager;
use App\DataObjects\GatewaySubscription;
use Illuminate\Database\Eloquent\Builder;
use App\Exceptions\Billing\RenewalNotPossible;
use App\Notifications\Billing\PaymentLinkNotice;
use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * Renewal — the ONE place a subscription's renewal is brought up to date.
 *
 * Called by `php artisan billing:renew`, by the admin panel's Renew button, and
 * by the scheduled `billing:reconcile` sweep. Three entry points, one engine,
 * so they cannot disagree about what renewing means.
 *
 * ── What "renew" means here, precisely ──────────────────────────────────────
 *
 * Razorpay owns the billing cycle. It charges the UPI Autopay mandate or the
 * card on its own schedule, and there is NO API to make it charge on demand —
 * "Attempt Charge" is a Dashboard button. So renewing is never "take money
 * now". It is:
 *
 *   1. RECOVER — list the subscription's invoices at Razorpay. Every PAID one
 *      whose payment we have no row for is a renewal this server missed
 *      (webhook dropped, worker down, server down past Razorpay's 24-hour
 *      retry window). Each is posted through `SubscriptionService::applyWebhook`
 *      exactly as the live webhook would have been — payment row, invoice,
 *      receipt, period advanced, dunning cleared — with the date the money
 *      actually moved.
 *
 *   2. SYNC — bring status, period and next charge date into line with what
 *      Razorpay says now.
 *
 *   3. ASK — if a cycle is still unpaid (payment failed, subscription halted),
 *      surface Razorpay's link for that invoice and, when asked to, send it to
 *      the customer. Paying it is what reactivates a halted subscription.
 *
 * ── What it will never do ───────────────────────────────────────────────────
 *
 * Extend access without money. Every period this service advances is one
 * Razorpay reports as paid. That is the rule the whole billing design rests on
 * — entitlements come only from gateway truth — and a renew button that could
 * add a month on its own would be a way to hand out free months that looks
 * identical, afterwards, to a real renewal.
 *
 * ── Safe to run any number of times ─────────────────────────────────────────
 *
 * Payments are keyed on the gateway payment id, the period guard in
 * `SubscriptionService::renew()` refuses to re-apply a period it has recorded,
 * and `IssueInvoiceJob` is idempotent on payment id. Running renew twice, or
 * racing a late webhook, converges on one payment, one invoice, one period.
 */
final readonly class RenewalService
{
    /** Do not re-send the same unpaid invoice's link more often than this. */
    private const LINK_COOLDOWN_HOURS = 24;

    public function __construct(
        private PaymentGatewayManager $gateways,
        private SubscriptionService $subscriptions,
        private EntitlementService $entitlements,
        private GatewayCustomerService $customers,
        private AuditLogger $audit,
    ) {}

    /**
     * Subscriptions that may have a renewal this server has not seen.
     *
     * Compared as DATES, through the query builder. The query this replaces
     * compared `current_period_end` — a TIMESTAMP column — to an integer epoch.
     * MySQL reads the column as the number 20261005103000 and the epoch as
     * 1791…, so "period has ended" was never true and the hourly reconcile only
     * ever looked at rows with no period at all.
     *
     * @return Builder<Subscription>
     */
    public static function dueQuery(): Builder
    {
        $now = CarbonImmutable::now();

        return Subscription::query()
            ->nonTerminal()
            ->whereNotNull('gateway_subscription_id')
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('current_period_end')
                    ->orWhere('current_period_end', '<=', $now)
                    ->orWhere('next_billing_at', '<=', $now)
                    ->orWhere('status', SubscriptionStatus::PastDue->value);
            });
    }

    /**
     * Bring one subscription's renewal up to date.
     *
     * @param  bool  $dryRun  Read from the gateway and report; write nothing, send nothing.
     * @param  bool  $sendLink  Send the customer the payment link for an unpaid cycle (email, in-app, push).
     * @param  bool  $forceLink  Ignore the 24-hour resend cooldown.
     * @param  User|null  $actor  The staff member, when an admin pressed the button. Audited.
     *
     * @throws RenewalNotPossible
     */
    public function renew(
        Subscription $subscription,
        bool $dryRun = false,
        bool $sendLink = false,
        bool $forceLink = false,
        ?User $actor = null,
    ): RenewalResult {
        if (blank($subscription->gateway_subscription_id)) {
            throw RenewalNotPossible::notAtGateway();
        }

        /*
         * One renewal per subscription at a time.
         *
         * The hourly sweep and an admin pressing Renew can land together. Both
         * would converge on the same rows anyway — see the class docblock — but
         * both would also call Razorpay and both would send the payment link.
         */
        try {
            return Cache::lock("billing:renew:{$subscription->id}", 120)->block(
                5,
                fn (): RenewalResult => $this->run($subscription, $dryRun, $sendLink, $forceLink, $actor),
            );
        } catch (LockTimeoutException) {
            throw RenewalNotPossible::busy();
        }
    }

    private function run(
        Subscription $subscription,
        bool $dryRun,
        bool $sendLink,
        bool $forceLink,
        ?User $actor,
    ): RenewalResult {
        $subscription->refresh();

        $statusBefore = $subscription->status?->value;
        $periodEndBefore = $subscription->current_period_end;

        $gateway = $this->gateways->driver((string) $subscription->gateway);
        $gatewayId = (string) $subscription->gateway_subscription_id;

        $remote = $gateway->fetchSubscription($gatewayId);
        $invoices = $gateway->fetchSubscriptionInvoices($gatewayId);

        /* ── 1. Recover ─────────────────────────────────────────────────── */

        $missed = $this->missedCharges($invoices);
        $recovered = [];

        foreach ($missed as $invoice) {
            $recovered[] = [
                'gateway_invoice_id' => $invoice->gatewayInvoiceId,
                'gateway_payment_id' => (string) $invoice->gatewayPaymentId,
                'amount' => $invoice->amountPaid,
                'currency_code' => $invoice->currencyCode,
                'period_start' => $invoice->billingStart,
                'period_end' => $invoice->billingEnd,
                'paid_at' => $invoice->paidAt,
            ];

            if ($dryRun) {
                continue;
            }

            $this->subscriptions->applyWebhook(
                $this->asChargeEvent($subscription->refresh(), $invoice, $remote, $gateway->fetchPaymentMethod((string) $invoice->gatewayPaymentId)),
            );
        }

        /* ── 2. Sync ────────────────────────────────────────────────────── */

        if (! $dryRun) {
            $this->syncFromGateway($subscription->refresh(), $remote);
            $this->customers->recordAttached($subscription, $remote->gatewayCustomerId);
        }

        /* ── 3. Ask ─────────────────────────────────────────────────────── */

        /*
         * Only a subscription that has actually started can owe a renewal.
         *
         * Razorpay raises an invoice the moment a checkout is CREATED — the
         * first-payment invoice — and it sits `issued` for ever if the customer
         * walks away. Our `Pending` is exactly that state (`created` /
         * `authenticated` at Razorpay: never charged). Reporting its invoice as
         * an "unpaid cycle" and chasing the customer for it would be asking
         * somebody to pay for a checkout they abandoned. Nothing is owed.
         */
        $abandonedCheckout = $remote->status === SubscriptionStatus::Pending;

        $open = $abandonedCheckout ? null : $this->latestOpen($invoices);

        if (! $dryRun) {
            $this->rememberOpenInvoice($subscription, $open);
        }

        [$linkSent, $linkNote] = $abandonedCheckout && $sendLink
            ? [false, 'checkout was never completed — nothing is owed, no link to send']
            : $this->maybeSendLink($subscription, $open, $sendLink, $forceLink, $dryRun);

        if (! $dryRun) {
            $this->entitlements->forget((int) $subscription->user_id);
            $subscription->refresh();
        }

        $result = new RenewalResult(
            subscriptionUuid: (string) $subscription->uuid,
            dryRun: $dryRun,
            statusBefore: $statusBefore,
            statusAfter: $dryRun ? $remote->status->value : $subscription->status?->value,
            periodEndBefore: $periodEndBefore,
            periodEndAfter: $dryRun ? ($remote->currentPeriodEnd ?? $periodEndBefore) : $subscription->current_period_end,
            nextBillingAt: $dryRun ? $remote->nextChargeAt : $subscription->next_billing_at,
            recovered: $recovered,
            openInvoice: $open === null ? null : [
                'gateway_invoice_id' => $open->gatewayInvoiceId,
                'amount_due' => $open->amountDue,
                'currency_code' => $open->currencyCode,
                'short_url' => $open->shortUrl,
                'order_id' => filled($open->raw['order_id'] ?? null) ? (string) $open->raw['order_id'] : null,
                'issued_at' => $open->issuedAt,
            ],
            linkSent: $linkSent,
            linkNote: $linkNote,
        );

        if ($result->changed() || $linkSent) {
            Log::info('Subscription renewal applied.', [
                'subscription_id' => $subscription->id,
                'dry_run' => $dryRun,
                'summary' => $result->summary(),
            ]);
        }

        if ($actor instanceof User && ! $dryRun) {
            /*
             * Audited whether or not anything changed. "Somebody checked and it
             * was fine" is the evidence wanted when a customer escalates.
             */
            $this->audit->record($actor, 'billing.renewed', $subscription, [
                'user_id' => $subscription->user_id,
                'gateway_subscription_id' => $gatewayId,
                'recovered_payments' => array_column($recovered, 'gateway_payment_id'),
                'status_before' => $statusBefore,
                'status_after' => $result->statusAfter,
                'link_sent' => $linkSent,
            ]);
        }

        return $result;
    }

    /**
     * Paid invoices whose payment has no row here — renewals that were missed.
     *
     * One query for all of them, not one per invoice.
     *
     * @param  list<GatewayInvoice>  $invoices  oldest first
     * @return list<GatewayInvoice> oldest first
     */
    private function missedCharges(array $invoices): array
    {
        $paid = array_values(array_filter($invoices, static fn (GatewayInvoice $i): bool => $i->isPaid()));

        if ($paid === []) {
            return [];
        }

        /*
         * ANY row for the payment means it is not missed — whatever its status.
         *
         * Filtering to `captured` looked tidier and was wrong: a payment since
         * REFUNDED would count as missed, be re-posted as a charge, and
         * `recordPayment`'s updateOrCreate would flip it back to captured —
         * un-refunding it in our books and extending a period nobody paid for.
         *
         * The other half-recorded case — `payment.captured` arrived but
         * `subscription.charged` was lost, so the payment exists and the period
         * never moved — is handled by the sync step, which takes the period
         * from Razorpay directly.
         */
        $known = Payment::query()
            ->whereIn('gateway_payment_id', array_map(static fn (GatewayInvoice $i): string => (string) $i->gatewayPaymentId, $paid))
            ->pluck('gateway_payment_id')
            ->all();

        return array_values(array_filter(
            $paid,
            static fn (GatewayInvoice $i): bool => ! in_array($i->gatewayPaymentId, $known, true),
        ));
    }

    /**
     * Rebuild the `subscription.charged` (or first `activated`) event Razorpay
     * would have sent for this invoice.
     *
     * Posting it through `applyWebhook` rather than writing rows here is the
     * point: the state machine, the plan-downgrade-at-renewal rule, the
     * receipt, the invoice — all of it stays in one place and a recovered
     * renewal is indistinguishable from a live one.
     */
    private function asChargeEvent(
        Subscription $subscription,
        GatewayInvoice $invoice,
        GatewaySubscription $remote,
        ?string $method,
    ): WebhookEvent {
        // A checkout that was never activated locally: its first paid invoice
        // is the activation, which retires the trial it replaces.
        $type = $subscription->status === SubscriptionStatus::Pending
            ? WebhookEventType::SubscriptionActivated
            : WebhookEventType::SubscriptionRenewed;

        return new WebhookEvent(
            // Deterministic, so the same recovery can never be told apart from
            // itself in logs — and never collides with a real Razorpay event id.
            eventId: "renewal:{$invoice->gatewayInvoiceId}",
            type: $type,
            gateway: (string) $subscription->gateway,
            gatewaySubscriptionId: (string) $subscription->gateway_subscription_id,
            gatewayPaymentId: $invoice->gatewayPaymentId,
            amount: $invoice->amountPaid,
            currencyCode: $invoice->currencyCode,
            method: $method,
            currentPeriodStart: $invoice->billingStart,
            currentPeriodEnd: $invoice->billingEnd,
            gatewayPlanId: $remote->gatewayPlanId,
            raw: ['source' => 'renewal', 'invoice' => $invoice->raw],
            // Next charge is set from the live subscription in the sync step;
            // an old invoice cannot know it.
            nextChargeAt: null,
            occurredAt: $invoice->paidAt,
            gatewayCustomerId: $invoice->gatewayCustomerId,
        );
    }

    /**
     * Make the row say what Razorpay says now.
     *
     * Mirrors the webhook transitions rather than blindly copying the status,
     * so the dunning fields stay coherent: a subscription that turns out to be
     * past due gets a grace deadline (the webhook would have set one), and one
     * that turns out to be active has its failure count cleared.
     */
    private function syncFromGateway(Subscription $subscription, GatewaySubscription $remote): void
    {
        $changes = [
            'status' => $remote->status,
            'current_period_start' => $remote->currentPeriodStart ?? $subscription->current_period_start,
            'current_period_end' => $remote->currentPeriodEnd ?? $subscription->current_period_end,
            'ends_at' => $remote->endedAt,
            'next_billing_at' => $remote->nextChargeAt,
        ];

        if ($remote->status === SubscriptionStatus::Active) {
            $changes['failed_payment_count'] = 0;
            $changes['grace_ends_at'] = null;

            /*
             * Razorpay keeps reporting `charge_at` for a subscription whose
             * cancellation is scheduled — it stays `active` until cycle end.
             * No charge will happen, so no "next charge" date is shown.
             */
            if ($subscription->cancel_at_period_end) {
                $changes['next_billing_at'] = null;
            }
        }

        if ($remote->status === SubscriptionStatus::PastDue && $subscription->status !== SubscriptionStatus::PastDue) {
            // The `subscription.pending` / `halted` webhook was missed too.
            $changes['failed_payment_count'] = max(1, (int) $subscription->failed_payment_count);
            $changes['grace_ends_at'] = $subscription->grace_ends_at
                ?? CarbonImmutable::now()->addDays((int) config('razorpay.grace_days', 7));
        }

        /*
         * Authorised at Razorpay, not yet charged — a continuation waiting for
         * its start date, or a checkout whose first debit is in flight. The
         * `subscription.authenticated` webhook normally records this; when it
         * never arrived, the app would keep asking the customer to "finish
         * setting up" something they already finished.
         */
        if (($remote->raw['status'] ?? null) === 'authenticated') {
            $metadata = (array) $subscription->metadata;
            $metadata['mandate_registered_at'] ??= CarbonImmutable::now()->toIso8601String();
            $changes['metadata'] = $metadata;
        }

        $subscription->update($changes);
    }

    /**
     * Keep the unpaid cycle's pay link on the subscription.
     *
     * So the app can show "Payment failed — Pay ₹99 now" from our own table on
     * every screen load, instead of asking Razorpay each time somebody opens
     * the billing page. Cleared the moment nothing is owed.
     */
    private function rememberOpenInvoice(Subscription $subscription, ?GatewayInvoice $open): void
    {
        $subscription->refresh();
        $metadata = (array) $subscription->metadata;

        if ($open === null) {
            if (! array_key_exists('open_invoice', $metadata)) {
                return;
            }

            unset($metadata['open_invoice']);
        } else {
            $metadata['open_invoice'] = [
                'gateway_invoice_id' => $open->gatewayInvoiceId,
                'url' => $open->shortUrl,
                // The invoice's order: lets the web app take this payment in
                // Razorpay's on-page checkout instead of sending the customer
                // off to the hosted invoice page.
                'order_id' => filled($open->raw['order_id'] ?? null) ? (string) $open->raw['order_id'] : null,
                // String, from paise via Money::fromPaise. Never a float.
                'amount_due' => $open->amountDue,
                'currency_code' => $open->currencyCode,
                'issued_at' => $open->issuedAt?->toIso8601String(),
            ];
        }

        $subscription->forceFill(['metadata' => $metadata])->save();
    }

    /** The most recent invoice that still wants paying. @param list<GatewayInvoice> $invoices */
    private function latestOpen(array $invoices): ?GatewayInvoice
    {
        $open = array_values(array_filter($invoices, static fn (GatewayInvoice $i): bool => $i->isOpen()));

        return $open === [] ? null : $open[array_key_last($open)];
    }

    /**
     * Send the customer the link for an unpaid cycle, at most once a day.
     *
     * The cooldown is per invoice and lives in the subscription's metadata, so
     * an hourly cron with `--notify`, an admin pressing the button twice, and
     * the dunning emails cannot between them bury somebody in identical
     * messages about one bill.
     *
     * @return array{0: bool, 1: ?string} [sent, note]
     */
    private function maybeSendLink(
        Subscription $subscription,
        ?GatewayInvoice $open,
        bool $sendLink,
        bool $force,
        bool $dryRun,
    ): array {
        if (! $sendLink) {
            return [false, null];
        }

        if ($open === null) {
            return [false, 'nothing unpaid — no link needed'];
        }

        if ($dryRun) {
            return [false, 'would send payment link'];
        }

        $metadata = (array) $subscription->metadata;
        $sentAt = $metadata['payment_link_sent'][$open->gatewayInvoiceId] ?? null;

        if (! $force && is_string($sentAt)
            && CarbonImmutable::parse($sentAt)->gt(CarbonImmutable::now()->subHours(self::LINK_COOLDOWN_HOURS))) {
            return [false, 'link already sent within 24h'];
        }

        if ($open->shortUrl === null) {
            return [false, 'Razorpay gave no payment link for this invoice — use Attempt Charge in the Razorpay Dashboard'];
        }

        $user = $subscription->user()->first();

        if (! $user instanceof User) {
            return [false, 'subscription has no customer to send to'];
        }

        /*
         * Delivered by US — email, in-app, push — not by Razorpay.
         *
         * Razorpay's resend-invoice API refuses subscription invoices ("Operation
         * not allowed for Invoice in issued status"); it only works for
         * standalone invoices. The link is still Razorpay's own hosted page for
         * this invoice, so paying it settles the cycle at Razorpay exactly as an
         * auto-debit would have, and the webhook brings it back here.
         *
         * Queued. "Sent" here means handed to the mail queue — a worker on the
         * `mail` queue delivers it.
         */
        try {
            $subscription->loadMissing('plan:id,name');

            $user->notify(new PaymentLinkNotice(
                subscriptionUuid: (string) $subscription->uuid,
                planName: (string) ($subscription->plan?->name ?? 'FinTrack'),
                amountDue: $open->amountDue,
                currencyCode: $open->currencyCode,
                paymentUrl: $open->shortUrl,
            ));
        } catch (Throwable $e) {
            Log::warning('Could not send payment link.', [
                'subscription_id' => $subscription->id,
                'gateway_invoice_id' => $open->gatewayInvoiceId,
                'error' => $e->getMessage(),
            ]);

            return [false, 'payment link could not be sent — see log'];
        }

        $metadata['payment_link_sent'][$open->gatewayInvoiceId] = CarbonImmutable::now()->toIso8601String();
        $subscription->forceFill(['metadata' => $metadata])->save();

        return [true, null];
    }
}
