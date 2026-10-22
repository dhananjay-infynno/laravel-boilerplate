<?php

declare(strict_types=1);

namespace App\DataObjects;

use Carbon\CarbonImmutable;

/**
 * One billing cycle, as the gateway records it.
 *
 * ── Why renewal is built on these and not on the subscription ───────────────
 *
 * A subscription tells you where it is NOW: status, current period, paid count.
 * It cannot tell you which cycles were charged while this server was not
 * listening. The invoice list can — every cycle Razorpay billed is one of
 * these, with the payment that settled it and the exact period it covered.
 *
 * So recovering from an outage is: list them, find the paid ones whose
 * `gatewayPaymentId` we have no row for, and post each through the same path a
 * live `subscription.charged` webhook would have taken.
 *
 * Amounts are a string in RUPEES, converted from paise at the gateway boundary
 * by `Money::fromPaise()`. Nothing past this object sees paise.
 */
final readonly class GatewayInvoice
{
    public function __construct(
        public string $gatewayInvoiceId,
        public string $gatewaySubscriptionId,
        /** `issued` | `paid` | `partially_paid` | `expired` | `cancelled` | … */
        public string $status,
        public string $amount,
        public string $amountPaid,
        public string $amountDue,
        public string $currencyCode,
        public ?string $gatewayPaymentId,
        public ?string $gatewayCustomerId,
        public ?CarbonImmutable $billingStart,
        public ?CarbonImmutable $billingEnd,
        public ?CarbonImmutable $issuedAt,
        public ?CarbonImmutable $paidAt,
        /** The customer-facing payment link. Paying it moves a halted subscription back to active. */
        public ?string $shortUrl,
        public array $raw = [],
    ) {}

    public function isPaid(): bool
    {
        return $this->status === 'paid' && $this->gatewayPaymentId !== null;
    }

    /**
     * Money is owed and the link can still take it.
     *
     * `partially_paid` counts — subscription invoices are not normally partial,
     * but if one is, the remainder is still due and the link still works.
     */
    public function isOpen(): bool
    {
        return in_array($this->status, ['issued', 'partially_paid'], true);
    }
}
