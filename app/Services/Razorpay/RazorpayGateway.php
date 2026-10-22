<?php

declare(strict_types=1);

namespace App\Services\Razorpay;

use App\Contracts\PaymentGateway;
use App\DataObjects\CheckoutIntent;
use App\DataObjects\GatewayInvoice;
use App\DataObjects\GatewaySubscription;
use App\DataObjects\WebhookEvent;
use App\Enums\SubscriptionStatus;
use App\Enums\WebhookEventType;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Razorpay Subscriptions with UPI Autopay / card e-mandate.
 *
 * Implemented against the REST API with Laravel's HTTP client rather than the
 * razorpay/razorpay SDK: one fewer dependency, and the request/response shapes
 * stay visible at the call site, which matters when debugging a webhook at 2am.
 *
 * VERIFY PARAMETER NAMES AGAINST https://razorpay.com/docs/api/subscriptions/
 * before changing anything here. Gateway payload shapes are exactly the kind of
 * detail that is easy to get plausibly wrong.
 *
 * AMOUNTS: Razorpay works in PAISE as integers. Conversion happens ONLY through
 * Money::toPaise(). A stray `* 100` elsewhere is the classic first-day bug and
 * it overcharges by 100x.
 */
final class RazorpayGateway implements PaymentGateway
{
    private const BASE_URL = 'https://api.razorpay.com/v1';

    public function code(): string
    {
        return 'razorpay';
    }

    public function supportsCurrency(string $currencyCode): bool
    {
        // India only for now. Razorpay International exists but needs separate
        // approval — see docs/03-BILLING.md §11.
        return strtoupper($currencyCode) === 'INR';
    }

    /**
     * POST /v1/customers, idempotently.
     *
     * `fail_existing: 0` makes Razorpay return the existing customer for this
     * email/contact rather than erroring, so a retry after a timeout — or two
     * checkouts racing — converges on one customer instead of minting two.
     *
     * Empty fields are dropped rather than sent as null: Razorpay validates
     * `contact` when the key is present, and a customer with no phone on file
     * would otherwise fail checkout before it started.
     *
     * @see https://razorpay.com/docs/api/customers/create/
     */
    public function createCustomer(User $user): string
    {
        /*
         * Every field is OPTIONAL at Razorpay, and every field is validated
         * strictly when present. So each one is cleaned to Razorpay's rules,
         * and dropped entirely when it cannot be made valid — a customer with
         * no name beats a checkout that fails on "The name format is invalid".
         */
        $response = $this->client()->post('/customers', array_filter([
            'name' => $this->customerName($user),
            'email' => $this->customerEmail($user),
            'contact' => $this->customerContact($user),
            'fail_existing' => 0,
            'notes' => ['user_uuid' => (string) $user->uuid],
        ], static fn ($value): bool => $value !== null));

        $this->assertOk($response->json(), $response->status(), 'create customer');

        return (string) $response->json('id');
    }

    /**
     * A name Razorpay will accept, or null to send none.
     *
     * Razorpay's rules: 3–50 characters; letters, numbers, spaces and
     * ' - . _ ( ) @ / only; must start AND end with a letter, number, `.` or
     * `)`. Real names break this constantly — "DJ" (too short, which is what
     * failed for dj@yopmail.com), "A & B Traders", an emoji, Devanagari.
     *
     * Transliterated to ASCII first (Str::ascii — "Jösé" → "Jose"), then
     * anything still outside the set becomes a space, then the edges are
     * trimmed to a legal first/last character. Falls back to the email's
     * local part; null if even that cannot be made valid, because `name` is
     * optional and a nameless customer is better than a failed checkout.
     *
     * @see https://razorpay.com/docs/api/customers/create/
     */
    private function customerName(User $user): ?string
    {
        foreach ([(string) $user->name, Str::before((string) $user->email, '@')] as $candidate) {
            $clean = Str::ascii($candidate);
            $clean = (string) preg_replace("/[^A-Za-z0-9'\\-._()@\\/ ]+/", ' ', $clean);
            $clean = (string) preg_replace('/\s+/', ' ', $clean);
            $clean = mb_substr(trim($clean), 0, 50);
            // Legal edges: letter, number, `.` or `)`.
            $clean = (string) preg_replace('/^[^A-Za-z0-9.)]+|[^A-Za-z0-9.)]+$/', '', $clean);

            if (mb_strlen($clean) >= 3) {
                return $clean;
            }
        }

        return null;
    }

    /** Razorpay caps email at 64 characters; anything else is left to its own validation. */
    private function customerEmail(User $user): ?string
    {
        $email = trim((string) $user->email);

        return $email !== '' && mb_strlen($email) <= 64 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? $email
            : null;
    }

    /**
     * Digits and a leading `+` only, 8–15 characters including country code.
     *
     * `mobile_no` is stored as typed — "98765 43210", "098765-43210" — with the
     * country code in a separate column, so it is rebuilt here. Null when it
     * cannot be made valid; contact is optional at Razorpay.
     */
    private function customerContact(User $user): ?string
    {
        $raw = (string) ($user->phone ?: $user->mobile_no);

        if (trim($raw) === '') {
            return null;
        }

        $hasPlus = str_starts_with(trim($raw), '+');
        $digits = (string) preg_replace('/\D+/', '', $raw);
        $country = (string) preg_replace('/\D+/', '', (string) $user->country_code);

        // A local number with a separate country code: "+91" + "9876543210".
        if (! $hasPlus && $country !== '' && ! str_starts_with($digits, $country)) {
            $digits = $country.ltrim($digits, '0');
        }

        $contact = ($hasPlus || $country !== '' ? '+' : '').$digits;
        $length = strlen($digits);

        return $length >= 8 && strlen($contact) <= 15 ? $contact : null;
    }

    public function createPlan(Plan $plan, PlanPrice $price): string
    {
        $response = $this->client()->post('/plans', [
            'period' => $this->period($plan->interval->value),
            'interval' => max(1, (int) $plan->interval_count),
            'item' => [
                'name' => $plan->name,
                'description' => $plan->description ?? $plan->name,
                'amount' => Money::toPaise((string) $price->amount),
                'currency' => strtoupper((string) $price->currency_code),
            ],
            'notes' => ['plan_code' => (string) $plan->code],
        ]);

        $this->assertOk($response->json(), $response->status(), 'create plan');

        return (string) $response->json('id');
    }

    public function createSubscription(User $user, PlanPrice $price, ?CarbonImmutable $startAt = null): CheckoutIntent
    {
        $plan = $price->plan;

        if (! $plan instanceof Plan || blank($price->gateway_plan_id)) {
            // The plan was never synced to Razorpay. Failing loudly here beats
            // a confusing checkout error in front of a paying customer.
            throw new RuntimeException("Plan {$price->plan_id} has no Razorpay plan id. Run plans:sync-gateway.");
        }

        $now = CarbonImmutable::now();

        /*
         * `expire_by`: an unpaid checkout dies at Razorpay after a day.
         *
         * Razorpay's default is 30 YEARS. Every abandoned checkout used to stay
         * payable that long — so a link found in an old email and paid next
         * year would start a second live subscription beside whatever the
         * customer holds by then. A day is plenty to finish paying.
         *
         * Left off for a continuation that starts within the day, where an
         * expiry before the start date is not a combination worth risking.
         */
        $expireBy = $startAt === null || $startAt->gt($now->addHours(25))
            ? $now->addDay()->getTimestamp()
            : null;

        $response = $this->client()->post('/subscriptions', array_filter([
            'plan_id' => $price->gateway_plan_id,
            'total_count' => $this->totalCount($plan->interval->value),
            'quantity' => 1,
            'customer_notify' => 1,
            // A continuation: authorised now, first charge when the old one ends.
            'start_at' => $startAt?->getTimestamp(),
            'expire_by' => $expireBy,
            /*
             * The mandate ceiling, NOT the plan price — see config/razorpay.php.
             * Authorising Rs 2,000 once means a later upgrade never sends the
             * user back through mandate registration.
             */
            'addons' => [],
            'notes' => [
                'user_uuid' => (string) $user->uuid,
                'plan_code' => (string) $plan->code,
            ],
            // Null-only filter: `start_at`/`expire_by` drop out when unset, while
            // `quantity: 1`, `customer_notify: 1` and the empty `addons` stay.
        ], static fn ($value): bool => $value !== null));

        $this->assertOk($response->json(), $response->status(), 'create subscription');

        return new CheckoutIntent(
            gateway: $this->code(),
            gatewaySubscriptionId: (string) $response->json('id'),
            // Publishable key — safe to send to the phone. The secret never does.
            keyId: (string) config('razorpay.key'),
            planCode: (string) $plan->code,
            amount: Money::normalise((string) $price->amount),
            currencyCode: (string) $price->currency_code,
            prefill: [
                'name' => $user->name,
                'email' => $user->email,
                'contact' => $user->phone ?? $user->mobile_no,
            ],
            notes: ['user_uuid' => (string) $user->uuid],
            /*
             * Razorpay returns `short_url` on a subscription: a hosted checkout
             * page carrying the mandate registration flow, including UPI Autopay.
             *
             * This is what the mobile app opens. Keeping the payment surface on
             * Razorpay's own page means no card number or UPI PIN ever passes
             * through this application, which is the difference between being
             * in PCI scope and being out of it.
             */
            hostedUrl: $response->json('short_url'),
        );
    }

    public function changePlan(Subscription $subscription, PlanPrice $newPrice, bool $atCycleEnd): void
    {
        $response = $this->client()->patch("/subscriptions/{$subscription->gateway_subscription_id}", [
            'plan_id' => $newPrice->gateway_plan_id,
            // Upgrades apply now (prorated); downgrades wait for the cycle end,
            // because the customer paid for the higher tier through the period.
            'schedule_change_at' => $atCycleEnd ? 'cycle_end' : 'now',
            'quantity' => 1,
        ]);

        $this->assertOk($response->json(), $response->status(), 'change plan');
    }

    public function cancelSubscription(Subscription $subscription, bool $atPeriodEnd): void
    {
        $response = $this->client()->post("/subscriptions/{$subscription->gateway_subscription_id}/cancel", [
            'cancel_at_cycle_end' => $atPeriodEnd ? 1 : 0,
        ]);

        $this->assertOk($response->json(), $response->status(), 'cancel subscription');
    }

    public function resumeSubscription(Subscription $subscription): void
    {
        $response = $this->client()->post("/subscriptions/{$subscription->gateway_subscription_id}/resume", [
            'resume_at' => 'now',
        ]);

        $this->assertOk($response->json(), $response->status(), 'resume subscription');
    }

    public function fetchSubscription(string $gatewaySubscriptionId): GatewaySubscription
    {
        $response = $this->client()->get("/subscriptions/{$gatewaySubscriptionId}");

        $this->assertOk($response->json(), $response->status(), 'fetch subscription');

        $data = $response->json();

        return new GatewaySubscription(
            gatewaySubscriptionId: (string) $data['id'],
            status: $this->mapStatus((string) ($data['status'] ?? '')),
            currentPeriodStart: $this->moment($data['current_start'] ?? null),
            currentPeriodEnd: $this->moment($data['current_end'] ?? null),
            endedAt: $this->moment($data['ended_at'] ?? null),
            gatewayPlanId: $data['plan_id'] ?? null,
            paidCount: (int) ($data['paid_count'] ?? 0),
            raw: $data,
            nextChargeAt: $this->moment($data['charge_at'] ?? null),
            gatewayCustomerId: $data['customer_id'] ?? null,
        );
    }

    /**
     * GET /v1/invoices?subscription_id=…
     *
     * Paged by `count`/`skip`; Razorpay caps a page at 100. A monthly plan
     * reaches 100 invoices after eight years, so the loop is a guard against
     * that rather than something that runs twice today. Bounded at 20 pages so
     * a misbehaving response can never spin forever inside a renewal lock.
     *
     * @see https://razorpay.com/docs/api/payments/subscriptions/fetch-invoices/
     */
    public function fetchSubscriptionInvoices(string $gatewaySubscriptionId): array
    {
        $invoices = [];

        for ($page = 0; $page < 20; $page++) {
            $response = $this->client()->get('/invoices', [
                'subscription_id' => $gatewaySubscriptionId,
                'count' => 100,
                'skip' => $page * 100,
            ]);

            $this->assertOk($response->json(), $response->status(), 'fetch subscription invoices');

            $items = (array) $response->json('items', []);

            foreach ($items as $item) {
                $invoices[] = $this->toInvoice((array) $item);
            }

            if (count($items) < 100) {
                break;
            }
        }

        /*
         * Oldest first, by the period each one covers.
         *
         * Razorpay returns newest first. Replaying missed renewals out of order
         * would advance the period to the latest cycle and then — on the older
         * one — have the period-end idempotency guard see a DIFFERENT end date
         * and move it backwards.
         */
        usort(
            $invoices,
            static fn (GatewayInvoice $a, GatewayInvoice $b): int => ($a->billingStart?->getTimestamp() ?? 0)
                <=> ($b->billingStart?->getTimestamp() ?? 0),
        );

        return $invoices;
    }

    public function fetchPaymentMethod(string $gatewayPaymentId): ?string
    {
        $response = $this->client()->get("/payments/{$gatewayPaymentId}");

        // Informational only. A failure here must not abort a renewal that has
        // already established the money moved — the row is written without it.
        if (! $response->successful()) {
            return null;
        }

        $method = $response->json('method');

        return is_string($method) && $method !== '' ? $method : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toInvoice(array $data): GatewayInvoice
    {
        return new GatewayInvoice(
            gatewayInvoiceId: (string) ($data['id'] ?? ''),
            gatewaySubscriptionId: (string) ($data['subscription_id'] ?? ''),
            status: (string) ($data['status'] ?? ''),
            // Paise → rupees here and only here. See the class docblock.
            amount: Money::fromPaise((int) ($data['amount'] ?? 0)),
            amountPaid: Money::fromPaise((int) ($data['amount_paid'] ?? 0)),
            amountDue: Money::fromPaise((int) ($data['amount_due'] ?? 0)),
            currencyCode: strtoupper((string) ($data['currency'] ?? 'INR')),
            gatewayPaymentId: filled($data['payment_id'] ?? null) ? (string) $data['payment_id'] : null,
            gatewayCustomerId: filled($data['customer_id'] ?? null) ? (string) $data['customer_id'] : null,
            billingStart: $this->moment($data['billing_start'] ?? null),
            billingEnd: $this->moment($data['billing_end'] ?? null),
            issuedAt: $this->moment($data['issued_at'] ?? null),
            paidAt: $this->moment($data['paid_at'] ?? null),
            shortUrl: filled($data['short_url'] ?? null) ? (string) $data['short_url'] : null,
            raw: $data,
        );
    }

    public function refund(string $gatewayPaymentId, ?string $amount, string $reason): array
    {
        $payload = ['notes' => ['reason' => $reason]];

        if ($amount !== null) {
            $payload['amount'] = Money::toPaise($amount);
        }

        $response = $this->client()->post("/payments/{$gatewayPaymentId}/refund", $payload);

        $this->assertOk($response->json(), $response->status(), 'refund');

        return (array) $response->json();
    }

    /**
     * HMAC-SHA256 over the RAW body with the webhook secret.
     *
     * Uses the raw content, not the re-encoded array: re-encoding changes key
     * order and whitespace, and the signature would never match.
     *
     * hash_equals is timing-safe — a plain === here leaks the signature one
     * byte at a time.
     */
    public function verifyWebhookSignature(Request $request): bool
    {
        $signature = $request->header('X-Razorpay-Signature');
        $secret = (string) config('razorpay.webhook_secret');

        if (! is_string($signature) || $signature === '' || $secret === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * Translate a Razorpay payload into our canonical event.
     *
     * @param  array<string, mixed>  $payload
     */
    public function parseWebhook(array $payload): WebhookEvent
    {
        $event = (string) ($payload['event'] ?? '');
        $subscription = data_get($payload, 'payload.subscription.entity');
        $payment = data_get($payload, 'payload.payment.entity');

        return new WebhookEvent(
            // Razorpay sends `id` at the top level on newer accounts and
            // x-razorpay-event-id as a header on older ones. Fall back to a
            // deterministic composite so dedupe still works either way.
            eventId: (string) ($payload['id'] ?? $this->syntheticEventId($event, $subscription, $payment)),
            type: $this->mapEvent($event),
            gateway: $this->code(),
            gatewaySubscriptionId: $subscription['id'] ?? data_get($payment, 'subscription_id'),
            gatewayPaymentId: $payment['id'] ?? null,
            amount: isset($payment['amount']) ? Money::fromPaise((int) $payment['amount']) : null,
            currencyCode: $payment['currency'] ?? null,
            method: $payment['method'] ?? null,
            currentPeriodStart: $this->moment($subscription['current_start'] ?? null),
            currentPeriodEnd: $this->moment($subscription['current_end'] ?? null),
            // What plan Razorpay says the subscription is on RIGHT NOW. After
            // an immediate upgrade this only changes once the proration charge
            // has been captured, which is why it is what we apply.
            gatewayPlanId: $subscription['plan_id'] ?? null,
            failureCode: $payment['error_code'] ?? null,
            failureMessage: $payment['error_description'] ?? null,
            raw: $payload,
            nextChargeAt: $this->moment($subscription['charge_at'] ?? null),
            gatewayCustomerId: $subscription['customer_id'] ?? ($payment['customer_id'] ?? null),
        );
    }

    /**
     * Verify the post-checkout signature returned by the client SDK.
     *
     * For SUBSCRIPTIONS the signed string is `payment_id + "|" + subscription_id`
     * — note the order, which is the reverse of the one-time-payment flow
     * (`order_id|payment_id`). Getting it backwards produces a signature that
     * never validates and a "payment failed" screen after a successful payment.
     *
     * @param  array<string, string>  $params
     */
    public function verifyCheckoutSignature(array $params): bool
    {
        $paymentId = $params['razorpay_payment_id'] ?? null;
        $subscriptionId = $params['razorpay_subscription_id'] ?? null;
        $signature = $params['razorpay_signature'] ?? null;

        if (! is_string($paymentId) || ! is_string($subscriptionId) || ! is_string($signature)) {
            return false;
        }

        $expected = hash_hmac(
            'sha256',
            $paymentId.'|'.$subscriptionId,
            (string) config('razorpay.secret'),
        );

        return hash_equals($expected, $signature);
    }

    /**
     * Razorpay event -> our vocabulary.
     *
     * Anything unlisted becomes Unknown: recorded in payment_events, then
     * ignored. An unrecognised event is never an error — Razorpay adds new
     * ones, and throwing would make it retry forever.
     */
    private function mapEvent(string $event): WebhookEventType
    {
        return match ($event) {
            /*
             * `subscription.authenticated` is NOT an activation.
             *
             * It fires when the mandate is registered — the customer approved
             * the UPI Autopay request — which happens BEFORE the first debit.
             * Mapping it to Activated granted the plan the moment the mandate
             * was signed, so a first charge that then failed left the user
             * showing as active on a plan they had not paid for. That is the
             * "payment failed but the plan says active" bug.
             *
             * Razorpay sends `subscription.activated` when the subscription
             * actually reaches `active`, which is after the first successful
             * charge. That is the one that grants.
             */
            'subscription.authenticated' => WebhookEventType::SubscriptionAuthenticated,
            'subscription.activated' => WebhookEventType::SubscriptionActivated,
            'subscription.charged' => WebhookEventType::SubscriptionRenewed,
            'subscription.pending', 'subscription.halted' => WebhookEventType::SubscriptionPaymentFailed,
            'subscription.cancelled' => WebhookEventType::SubscriptionCancelled,
            'subscription.paused' => WebhookEventType::SubscriptionPaused,
            'subscription.resumed' => WebhookEventType::SubscriptionResumed,
            'subscription.completed' => WebhookEventType::SubscriptionExpired,
            /*
             * Sent when a plan change has actually taken effect — for an
             * immediate upgrade, only once the prorated difference has been
             * charged. This is what moves `plan_id` locally.
             */
            'subscription.updated' => WebhookEventType::SubscriptionUpdated,
            'token.cancelled', 'mandate.revoked' => WebhookEventType::MandateRevoked,
            'payment.captured' => WebhookEventType::PaymentCaptured,
            'payment.failed' => WebhookEventType::PaymentFailed,
            'refund.processed', 'refund.created' => WebhookEventType::PaymentRefunded,
            default => WebhookEventType::Unknown,
        };
    }

    private function mapStatus(string $status): SubscriptionStatus
    {
        return match ($status) {
            /*
             * Neither `created` nor `authenticated` has been charged.
             *
             * `created` = checkout opened. `authenticated` = the mandate is
             * registered but the first debit has not landed. Both used to map
             * to Trialing, which granted the plan — so the reconcile job would
             * happily re-grant a plan nobody had paid for even after the
             * webhook path was fixed.
             */
            'created', 'authenticated' => SubscriptionStatus::Pending,
            'active' => SubscriptionStatus::Active,
            'pending', 'halted' => SubscriptionStatus::PastDue,
            'paused' => SubscriptionStatus::Paused,
            'cancelled' => SubscriptionStatus::Cancelled,
            'completed', 'expired' => SubscriptionStatus::Expired,
            default => SubscriptionStatus::Expired,
        };
    }

    private function period(string $interval): string
    {
        return match ($interval) {
            'year' => 'yearly',
            'week' => 'weekly',
            'day' => 'daily',
            default => 'monthly',
        };
    }

    private function totalCount(string $interval): int
    {
        return (int) config("razorpay.total_count.{$interval}", 120);
    }

    private function moment(mixed $timestamp): ?CarbonImmutable
    {
        return $timestamp === null || $timestamp === 0
            ? null
            : CarbonImmutable::createFromTimestamp((int) $timestamp);
    }

    private function syntheticEventId(string $event, mixed $subscription, mixed $payment): string
    {
        return hash('sha256', implode('|', [
            $event,
            (string) ($subscription['id'] ?? ''),
            (string) ($payment['id'] ?? ''),
            (string) ($subscription['current_end'] ?? $payment['created_at'] ?? ''),
        ]));
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withBasicAuth((string) config('razorpay.key'), (string) config('razorpay.secret'))
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            // Retry only on transport failures. A 4xx is deterministic and
            // retrying it just burns time.
            ->retry(2, 200, throw: false);
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function assertOk(?array $body, int $status, string $operation): void
    {
        if ($status >= 200 && $status < 300) {
            return;
        }

        $description = data_get($body, 'error.description') ?? 'Unknown Razorpay error';

        throw new RuntimeException("Razorpay {$operation} failed ({$status}): {$description}");
    }
}
