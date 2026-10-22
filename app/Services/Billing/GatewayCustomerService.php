<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\PaymentGateway;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One gateway customer per user, created before they are ever charged.
 *
 * ── What this can and cannot guarantee ──────────────────────────────────────
 *
 * It CAN guarantee that a Razorpay customer exists for this person, with their
 * name, email, phone and our user uuid in its notes, before checkout opens —
 * so every payment Razorpay later records can be traced to a known customer,
 * and support can find them in the Razorpay Dashboard by email.
 *
 * It CANNOT force a subscription onto that customer. Razorpay's
 * create-subscription API rejects a `customer_id` field outright; it attaches
 * the customer itself when the mandate is authorised, matching on the details
 * entered at checkout. Checkout is prefilled with the same email and phone, so
 * in practice it lands on this customer — and `recordAttached()` checks, and
 * logs loudly when it does not.
 *
 * @see https://razorpay.com/docs/api/payments/subscriptions/create-subscription/
 */
final readonly class GatewayCustomerService
{
    /**
     * The user's gateway customer id, creating it on first use.
     *
     * Locked per user so two checkouts started at once — a double tap, or the
     * phone and the browser — do not both reach the gateway. `fail_existing: 0`
     * on the gateway side would converge them anyway; the lock saves the call.
     */
    public function ensure(User $user, PaymentGateway $gateway): ?string
    {
        /*
         * NEVER blocks checkout.
         *
         * The customer record is a convenience — Razorpay attaches its own at
         * mandate authorisation regardless. A validation quirk in somebody's
         * name or phone ("The name format is invalid") used to fail the whole
         * checkout, which turned a cosmetic field into a lost sale. Now a
         * failure is logged and checkout carries on without one; the next
         * checkout tries again.
         */
        try {
            return $this->ensureOrFail($user, $gateway);
        } catch (Throwable $e) {
            Log::warning('Could not create the gateway customer — continuing checkout without one.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function ensureOrFail(User $user, PaymentGateway $gateway): string
    {
        if (filled($user->gateway_customer_id)) {
            return (string) $user->gateway_customer_id;
        }

        return Cache::lock("billing:customer:{$user->id}", 15)->block(10, function () use ($user, $gateway): string {
            // Re-read inside the lock: the other request may have just written it.
            $user->refresh();

            if (filled($user->gateway_customer_id)) {
                return (string) $user->gateway_customer_id;
            }

            $customerId = $gateway->createCustomer($user);

            $user->forceFill(['gateway_customer_id' => $customerId])->save();

            return $customerId;
        });
    }

    /**
     * Record the customer Razorpay actually attached to a subscription.
     *
     * Called when a webhook or a renewal sync reports `customer_id`. If it is
     * not the customer we created, that is not an error the customer caused —
     * they typed a different email or phone at checkout — but it does mean
     * there are now two Razorpay customers for one person, and somebody
     * reconciling the Dashboard against our records needs to know.
     */
    public function recordAttached(Subscription $subscription, ?string $gatewayCustomerId): void
    {
        if (blank($gatewayCustomerId) || $subscription->gateway_customer_id === $gatewayCustomerId) {
            return;
        }

        $subscription->forceFill(['gateway_customer_id' => $gatewayCustomerId])->save();

        $user = $subscription->user()->first();

        if (! $user instanceof User) {
            return;
        }

        if (blank($user->gateway_customer_id)) {
            // A subscription that predates this service. Adopt what the gateway
            // chose, so the next checkout reuses it instead of creating another.
            $user->forceFill(['gateway_customer_id' => $gatewayCustomerId])->save();

            return;
        }

        if ($user->gateway_customer_id !== $gatewayCustomerId) {
            Log::warning('Razorpay attached a different customer than the one created at checkout.', [
                'user_id' => $user->id,
                'subscription_id' => $subscription->id,
                'created_customer' => $user->gateway_customer_id,
                'attached_customer' => $gatewayCustomerId,
            ]);
        }
    }
}
