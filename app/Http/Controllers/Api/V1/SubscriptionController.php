<?php

declare(strict_types = 1);

namespace App\Http\Controllers\Api\V1;

use Closure;
use App\Models\Plan;
use App\Models\Invoice;
use App\Models\Payment;
use App\Enums\ErrorCode;
use App\Models\Subscription;
use App\Traits\ApiResponser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Support\Facades\Auth;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Cache;
use App\Http\Requests\Billing\Checkout;
use App\Services\PaymentGatewayManager;
use App\Http\Requests\Billing\ChangePlan;
use App\Services\Billing\InvoiceRenderer;
use App\Http\Resources\Billing\PlanResource;
use App\Http\Requests\Billing\VerifyCheckout;
use App\Http\Resources\Billing\InvoiceResource;
use App\Http\Resources\Billing\PaymentResource;
use App\Http\Requests\Billing\RenewSubscription;
use App\Services\Billing\CustomerBillingService;
use App\Http\Requests\Billing\CancelSubscription;
use App\Http\Resources\Billing\SubscriptionResource;

/**
 * Billing.
 *
 * None of these routes sit behind `can.write`: an expired user MUST be able to
 * reach checkout, and gating the way out of the paywall behind the paywall is a
 * dead end nobody notices until a customer emails about it.
 *
 * @tags Billing
 */
#[Group('Billing', weight: 60)]
final class SubscriptionController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentGatewayManager $gateways,
        private readonly CustomerBillingService $billing,
    ) {}

    /**
     * Where the customer stands, and the ONE thing they can do about it.
     *
     * Both apps render this rather than reasoning about raw statuses — see
     * `App\DataObjects\BillingState` for the actions. Syncs from Razorpay on
     * the way in when a due date has passed, so a stale "next due" date is
     * corrected the first time somebody looks at it.
     */
    public function state(): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        $state = $this->billing->state($user);

        return $this->success([
            'subscription' => $state->subscription instanceof Subscription
                ? new SubscriptionResource($state->subscription->loadMissing('plan'))
                : null,
        ] + $state->toArray());
    }

    /**
     * Pay, finish, continue or renew — whichever `state` says applies.
     *
     * Never creates a second live subscription: a failed renewal is paid on
     * the SAME subscription, and a new one is only made when nothing is live.
     * Returns the page to open, in the same shape as checkout, plus `mode`.
     */
    public function renew(RenewSubscription $request): JsonResponse
    {
        return $this->oneAtATime(function () use ($request): JsonResponse {
            $intent = $this->billing->renew($request->user(), $request->validated('plan_code'));

            return $this->success($intent, match ($intent['mode'] ?? null) {
                'pay_invoice' => (string) __('billing.opening_payment'),
                'continue' => (string) __('billing.continue_setup'),
                default => (string) __('billing.checkout_created'),
            });
        });
    }

    /**
     * List selectable plans.
     *
     * Public — the paywall renders before a user has decided anything, and
     * pricing is not a secret.
     */
    public function plans(): JsonResponse
    {
        $plans = Plan::query()
            ->selectable()
            ->with(['prices' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('sort_order')
            ->get();

        return $this->collection(PlanResource::collection($plans));
    }

    /**
     * The caller's current subscription.
     *
     * 200 with `data: null` rather than 404 — "you have no subscription" is a
     * valid state the paywall needs to render, not an error.
     *
     * ── Falls back to an unpaid checkout, and says so ───────────────────────
     *
     * A `pending` row never governs anything, so it is not what
     * `activeSubscription()` returns. But if it is all the user has, answering
     * "no subscription" is unhelpful — they just tapped Subscribe and are
     * waiting on a UPI mandate. The row is returned with `is_pending: true` and
     * `can_write: false`, so the screen shows "waiting for your payment to
     * confirm" and grants nothing on the strength of it.
     */
    public function current(): JsonResponse
    {
        $subscription = $this->activeSubscription()
            ?? $this->subscriptions->pendingFor((int) Auth::id());

        return $subscription instanceof Subscription
            ? $this->resource(new SubscriptionResource($subscription->load('plan')))
            : $this->success(null, (string) __('billing.no_subscription'));
    }

    /**
     * Open checkout.
     *
     * Returns everything the client SDK needs. Nothing is granted here: the row
     * is written `pending`, which `Subscription::governing()` ignores, so the
     * user's existing plan (or trial) keeps governing until a verified webhook
     * confirms the money moved.
     */
    public function checkout(Checkout $request): JsonResponse
    {
        return $this->oneAtATime(function () use ($request): JsonResponse {
            $intent = $this->subscriptions->checkout(
                $request->user(),
                (string) $request->validated('plan_code'),
            );

            return $this->success($intent->toArray(), (string) __('billing.checkout_created'), 201);
        });
    }

    /**
     * Confirm the client-side handshake.
     *
     * READ THIS BEFORE CHANGING IT.
     *
     * A valid signature here proves the client is not fabricating a payment. It
     * does NOT prove money moved, and this endpoint therefore grants NOTHING.
     * Entitlements are set by the webhook and only by the webhook.
     *
     * The response deliberately reports the subscription's CURRENT status,
     * which is `pending` until the webhook lands — the app shows "confirming
     * your payment" and re-fetches. Flipping it to active here to make the UI
     * feel snappier is exactly how a product ends up giving away subscriptions
     * to anyone who can POST a forged callback.
     */
    public function verify(VerifyCheckout $request): JsonResponse
    {
        /** @var array<string, string> $params */
        $params = $request->validated();

        $valid = $this->gateways->driver('razorpay')->verifyCheckoutSignature($params);

        if (! $valid) {
            return $this->error(
                (string) __('billing.verification_failed'),
                ErrorCode::ValidationFailed,
                422,
            );
        }

        $subscription = Subscription::query()
            ->where('user_id', Auth::id())
            ->where('gateway_subscription_id', $params['razorpay_subscription_id'])
            ->first();

        return $subscription instanceof Subscription
            ? $this->resource(new SubscriptionResource($subscription->load('plan')), (string) __('billing.verified'))
            : $this->success(null, (string) __('billing.verified'));
    }

    /**
     * Change plan. Direction decides timing — see ChangePlan.
     */
    public function changePlan(ChangePlan $request): JsonResponse
    {
        $subscription = $this->activeSubscription();

        if (! $subscription instanceof Subscription) {
            return $this->error((string) __('billing.no_subscription'), ErrorCode::NotFound, 404);
        }

        return $this->oneAtATime(function () use ($subscription, $request): JsonResponse {
            $updated = $this->subscriptions->changePlan(
                $subscription,
                (string) $request->validated('plan_code'),
            );

            return $this->resource(new SubscriptionResource($updated->load('plan')), (string) __('billing.plan_changed'));
        });
    }

    /**
     * Cancel — always from the NEXT cycle.
     *
     * The `at_period_end` flag is gone. It defaulted to true, but a client
     * could send `false` and end its own user's access mid-period, and there
     * was no reason for that to be reachable: the customer has paid for this
     * period, so they keep it. Everything stays working until
     * `current_period_end`, and nothing renews after it.
     *
     * `resume` undoes this right up until that date.
     */
    public function cancel(CancelSubscription $request): JsonResponse
    {
        $subscription = $this->activeSubscription();

        if (! $subscription instanceof Subscription) {
            return $this->error((string) __('billing.no_subscription'), ErrorCode::NotFound, 404);
        }

        return $this->oneAtATime(function () use ($subscription): JsonResponse {
            $updated = $this->subscriptions->cancel($subscription);

            return $this->resource(new SubscriptionResource($updated->load('plan')), (string) __('billing.cancelled'));
        });
    }

    /**
     * "Keep my plan" after cancelling.
     *
     * This called Razorpay's `/resume`, which only applies to PAUSED
     * subscriptions, so it failed for every cancellation. Razorpay cannot undo
     * a scheduled cancellation at all; keeping the plan is a continuation that
     * starts when the current period ends. Same engine as `renew`.
     */
    public function resume(RenewSubscription $request): JsonResponse
    {
        return $this->renew($request);
    }

    /**
     * Payment history.
     */
    public function payments(): JsonResponse
    {
        $payments = Payment::query()
            ->where('user_id', Auth::id())
            ->orderByDesc('id')
            ->paginate(20);

        return $this->collection(PaymentResource::collection($payments));
    }

    /**
     * Invoice history.
     */
    public function invoices(): JsonResponse
    {
        $invoices = Invoice::query()
            ->where('user_id', Auth::id())
            ->orderByDesc('id')
            ->paginate(20);

        return $this->collection(InvoiceResource::collection($invoices));
    }

    /**
     * An invoice, as printable HTML, for the app to turn into a PDF.
     *
     * The phone renders this with `expo-print` into a real PDF file on the
     * device and hands it to the share sheet — so the server needs no PDF
     * library, and Hindi and Gujarati are shaped by the phone's own fonts.
     *
     * Scoped by user_id in the query, not by an authorize() call after the
     * fact — an IDOR here leaks another customer's name, email and address.
     *
     * Rendered in the language of the request (the app's current language),
     * which is the language the customer is reading the app in.
     *
     * The web app asks for `?interactive=1` — the same page with its "Download
     * PDF" toolbar — and writes it into a new tab, which keeps the request on
     * the cookie-authenticated proxy instead of a link to the API host.
     *
     * @response array{data: array{html: string, file_name: string, invoice_number: string}}
     */
    public function downloadInvoice(Request $request, string $invoice, InvoiceRenderer $renderer): JsonResponse
    {
        $record = Invoice::query()->where('user_id', Auth::id())->where('uuid', $invoice)->first();

        if (! $record instanceof Invoice) {
            return $this->error((string) __('billing.invoice_not_found'), ErrorCode::NotFound, 404);
        }

        return $this->success([
            'html' => $renderer->html($record, interactive: $request->boolean('interactive'), locale: app()->getLocale()),
            'file_name' => $renderer->fileName($record),
            'invoice_number' => (string) $record->invoice_number,
        ]);
    }

    /**
     * The invoice as a web page, over a signed URL — no bearer token.
     *
     * The web app opens this in a new tab; the page carries a Download PDF
     * button and, when opened with `#print`, raises the print dialog itself so
     * the customer only has to pick "Save as PDF". A browser tab carries none
     * of the app's headers, so the signature IS the authentication: minted for
     * THIS invoice minutes ago, and the uuid cannot be swapped without breaking
     * it.
     *
     * Always in the invoice owner's language — nobody else can open it.
     */
    public function downloadInvoiceSigned(string $invoice, InvoiceRenderer $renderer): Response|JsonResponse
    {
        $record = Invoice::query()->where('uuid', $invoice)->first();

        if (! $record instanceof Invoice) {
            return $this->error((string) __('billing.invoice_not_found'), ErrorCode::NotFound, 404);
        }

        return response($renderer->html($record, interactive: true), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            // A customer document: never cached by a proxy, never indexed,
            // never framed by somebody else's page.
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * One billing action per customer at a time.
     *
     * Checkout, renew, change plan and cancel each talk to Razorpay, and a
     * double click, a second tab or a retry racing the first request would
     * otherwise run two of them side by side — two gateway subscriptions, two
     * upgrade charges. The second one is refused with 409 while the first is
     * still running; once it finishes, a repeat is answered from what it left
     * behind (checkout hands back the same open checkout, see
     * `SubscriptionService::reusableCheckout`).
     */
    private function oneAtATime(Closure $action): JsonResponse
    {
        $lock = Cache::lock('billing:user:' . Auth::id(), 60);

        if (! $lock->get()) {
            return $this->error((string) __('billing.errors.in_progress'), ErrorCode::DuplicateRequest, 409);
        }

        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    /**
     * The one subscription that currently governs access.
     *
     * `cancelled` is included on purpose: entitlements survive to
     * current_period_end, so it is still the row that matters.
     */
    private function activeSubscription(): ?Subscription
    {
        // Delegated so this and EntitlementService can never disagree about
        // which subscription is in charge.
        return $this->subscriptions->currentFor((int) Auth::id());
    }
}
