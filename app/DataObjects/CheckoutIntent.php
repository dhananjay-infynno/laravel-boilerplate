<?php

declare(strict_types=1);

namespace App\DataObjects;

/**
 * Everything the client needs to open the gateway's checkout.
 *
 * Deliberately contains NO secret: `keyId` is the publishable key, safe to ship
 * to a phone. The key secret never leaves the server.
 */
final readonly class CheckoutIntent
{
    /**
     * @param  array<string, mixed>  $prefill  Name/email/contact, to save typing
     * @param  array<string, mixed>  $notes    Round-tripped back on the webhook
     */
    public function __construct(
        public string $gateway,
        public string $gatewaySubscriptionId,
        public string $keyId,
        public string $planCode,
        public string $amount,
        public string $currencyCode,
        public array $prefill = [],
        public array $notes = [],
        /**
         * Razorpay's HOSTED checkout page for this subscription.
         *
         * The mobile app opens this in a browser session rather than embedding
         * a native checkout SDK. That keeps the payment surface — card numbers,
         * UPI PINs, bank redirects — entirely inside Razorpay's own page, so
         * this codebase never touches it and never widens PCI scope.
         *
         * Nullable because it is the gateway's field, not ours: if Razorpay
         * ever omits it the client falls back to the native SDK path rather
         * than showing a broken screen.
         */
        public ?string $hostedUrl = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'gateway' => $this->gateway,
            'razorpay_subscription_id' => $this->gatewaySubscriptionId,
            'key_id' => $this->keyId,
            'plan_code' => $this->planCode,
            'amount' => $this->amount,
            'currency_code' => $this->currencyCode,
            'prefill' => $this->prefill,
            'notes' => $this->notes,
            'hosted_url' => $this->hostedUrl,
        ];
    }
}
