<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The canonical internal event set — `docs/03-BILLING.md` §11.
 *
 * Razorpay's vocabulary is translated into this ONCE, at the edge, in
 * RazorpayGateway::parseWebhook(). SubscriptionService handles only these, so
 * adding a second provider means writing one more translator rather than a
 * second set of handlers.
 */
enum WebhookEventType: string
{
    /**
     * Mandate registered — NOTHING has been charged yet.
     *
     * With UPI Autopay these are two separate moments: the customer approves
     * the mandate in their UPI app, and the first debit happens after. This
     * event is the first of those. It records the mandate and MUST NOT grant
     * the plan; a first charge that then fails would otherwise leave the user
     * showing as active on a subscription they never paid for.
     */
    case SubscriptionAuthenticated = 'subscription.authenticated';

    /** Mandate registered and first charge succeeded. This is what grants. */
    case SubscriptionActivated = 'subscription.activated';

    /**
     * A plan change has actually taken effect at the gateway.
     *
     * For an immediate upgrade Razorpay sends this only after the prorated
     * difference has been charged — "if the charge fails, the Subscription is
     * not updated". So this is the event that moves `plan_id` locally.
     */
    case SubscriptionUpdated = 'subscription.updated';

    /** A renewal charge succeeded — extend the period. */
    case SubscriptionRenewed = 'subscription.renewed';

    /** A charge failed — start dunning and the grace clock. */
    case SubscriptionPaymentFailed = 'subscription.payment_failed';

    case SubscriptionCancelled = 'subscription.cancelled';

    case SubscriptionPaused = 'subscription.paused';

    case SubscriptionResumed = 'subscription.resumed';

    /** Fixed-cycle subscription finished, or retries exhausted. */
    case SubscriptionExpired = 'subscription.expired';

    /**
     * The user killed the mandate at their bank or in their UPI app.
     *
     * The one everybody forgets. With UPI Autopay a customer can cancel
     * WITHOUT ever opening this product — miss this and they stay `active`
     * forever while paying nothing.
     */
    case MandateRevoked = 'mandate.revoked';

    case PaymentCaptured = 'payment.captured';

    case PaymentFailed = 'payment.failed';

    case PaymentRefunded = 'payment.refunded';

    /** Received, recorded, no handler. Never an error. */
    case Unknown = 'unknown';
}
