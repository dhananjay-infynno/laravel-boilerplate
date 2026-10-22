<?php

declare(strict_types=1);

namespace App\DataObjects;

use App\Enums\WebhookEventType;
use Carbon\CarbonImmutable;

/**
 * A provider webhook, translated into OUR vocabulary.
 *
 * SubscriptionService only ever sees this — never a Razorpay payload. That is
 * what lets a second gateway plug into the same handlers rather than forcing a
 * parallel set.
 */
final readonly class WebhookEvent
{
    /**
     * @param  string  $eventId  The provider's id. UNIQUE — this is the replay defence.
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $eventId,
        public WebhookEventType $type,
        public string $gateway,
        public ?string $gatewaySubscriptionId = null,
        public ?string $gatewayPaymentId = null,
        public ?string $amount = null,
        public ?string $currencyCode = null,
        public ?string $method = null,
        public ?CarbonImmutable $currentPeriodStart = null,
        public ?CarbonImmutable $currentPeriodEnd = null,
        /**
         * The gateway's plan id AS THE GATEWAY NOW HAS IT.
         *
         * Carried so a plan change is applied from what the provider says is
         * true, not from what we asked for. On `subscription.updated` after an
         * upgrade, this is the proof the proration charge succeeded and the new
         * plan is live.
         */
        public ?string $gatewayPlanId = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        public array $raw = [],
        /** When the gateway will next try to charge — `next_billing_at`. */
        public ?CarbonImmutable $nextChargeAt = null,
        /**
         * When the money actually moved, if it is known.
         *
         * Null on a live webhook, where "now" is accurate to the second. Set by
         * renewal recovery, which may be posting a charge from days ago — and
         * that date is printed on the invoice, so "the day we noticed" would
         * be a false statement on it.
         */
        public ?CarbonImmutable $occurredAt = null,
        public ?string $gatewayCustomerId = null,
    ) {}

    /** Events we receive but have no handler for — recorded, then ignored. */
    public function isIgnorable(): bool
    {
        return $this->type === WebhookEventType::Unknown;
    }
}
