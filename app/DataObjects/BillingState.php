<?php

declare(strict_types = 1);

namespace App\DataObjects;

use Carbon\CarbonImmutable;
use App\Models\Subscription;

/**
 * Where a customer stands, and the ONE thing they can do about it.
 *
 * ── Why the server decides the action ───────────────────────────────────────
 *
 * The phone and the browser used to each read raw fields — status,
 * `cancel_at_period_end`, `is_pending` — and work out for themselves which
 * buttons to show. They worked it out differently, and both got cases wrong: a
 * past-due customer had no way to pay, an expired one could only "subscribe"
 * as if new, and Resume called an API that cannot resume a cancellation.
 *
 * Now there is one answer, computed here, rendered by both:
 *
 *   none               auto-renews on `renews_on` — nothing to do
 *   resume             ends on `ends_on` — "Keep my plan" continues it, no gap
 *   pay_now            a charge failed — `pay_url` pays the current invoice
 *   complete_checkout  a checkout was started — `pay_url` finishes it
 *   renew              the plan ended — renew `renew_plan_code` (or another)
 *   subscribe          never subscribed (or trialing) — choose a plan
 */
final readonly class BillingState
{
    public const NONE = 'none';

    public const RESUME = 'resume';

    public const PAY_NOW = 'pay_now';

    public const COMPLETE_CHECKOUT = 'complete_checkout';

    public const RENEW = 'renew';

    public const SUBSCRIBE = 'subscribe';

    public function __construct(
        /** The subscription the screen should describe — live, pending, or the one that ended. */
        public ?Subscription $subscription,
        public string $action,
        public string $message,
        public ?string $payUrl = null,
        /** Rupees as a string. Never a float. */
        public ?string $amountDue = null,
        public ?string $renewalAmount = null,
        public ?string $currencyCode = null,
        public ?string $renewPlanCode = null,
        public ?CarbonImmutable $renewsOn = null,
        public ?CarbonImmutable $endsOn = null,
        /** A continuation is authorised and will take over on this date. */
        public ?CarbonImmutable $continuesOn = null,
        public bool $autoRenew = false,
        /** Dates have passed and we are confirming with Razorpay — say so, do not show a stale date as fact. */
        public bool $syncing = false,
        /** The open invoice's gateway order, so it can be paid in on-page checkout. */
        public ?string $payOrderId = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $date = static fn (?CarbonImmutable $d): ?string => $d?->format('d-m-Y');

        return [
            'action' => $this->action,
            'message' => $this->message,
            'pay_url' => $this->payUrl,
            'amount_due' => $this->amountDue,
            'renewal_amount' => $this->renewalAmount,
            'currency_code' => $this->currencyCode,
            'renew_plan_code' => $this->renewPlanCode,
            'renews_on' => $date($this->renewsOn),
            'ends_on' => $date($this->endsOn),
            'continues_on' => $date($this->continuesOn),
            'auto_renew' => $this->autoRenew,
            'syncing' => $this->syncing,
        ];
    }
}
