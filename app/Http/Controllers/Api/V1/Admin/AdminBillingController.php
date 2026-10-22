<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminBillingService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Billing visibility for support.
 *
 * Read-only apart from `reconcile`, which re-reads the gateway rather than
 * setting anything by hand — see `AdminBillingService` for why that line
 * matters.
 *
 * ── Money is a STRING all the way out ───────────────────────────────────────
 *
 * Every amount below is cast with `(string)` and never touched by arithmetic.
 * The columns are `DECIMAL`, the clients format strings, and a float anywhere
 * in this path is how a support screen ends up disagreeing with an invoice by
 * a paisa — on the one screen whose entire job is to settle that argument.
 *
 * @tags Admin / Billing
 */
#[Group('Admin / Billing', weight: 75)]
final class AdminBillingController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly AdminBillingService $billing,
    ) {}

    /** Subscriptions, invoices and payments for one customer. */
    public function forUser(string $uuid): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        $data = $this->billing->forUser($user);

        return $this->success([
            'subscriptions' => $data['subscriptions']
                ->map(fn (Subscription $s): array => [
                    'uuid' => $s->uuid,
                    'status' => $s->status?->value,
                    'plan' => $s->plan?->name,
                    'plan_code' => $s->plan?->code,
                    'gateway' => $s->gateway,
                    'gateway_subscription_id' => $s->gateway_subscription_id,
                    'mandate_method' => $s->mandate_method,
                    'trial_ends_at' => $s->trial_ends_at?->format('d-m-Y'),
                    'current_period_end' => $s->current_period_end?->format('d-m-Y'),
                    'cancel_at_period_end' => (bool) $s->cancel_at_period_end,
                    'failed_payment_count' => (int) $s->failed_payment_count,
                    'created_at' => $s->created_at?->format('d-m-Y H:i:s'),
                ])->all(),

            'invoices' => $data['invoices']
                ->map(fn (Invoice $i): array => [
                    'uuid' => $i->uuid,
                    'invoice_number' => $i->invoice_number,
                    'status' => $i->status,
                    'amount' => (string) $i->amount,
                    'total_amount' => (string) $i->total_amount,
                    'currency_code' => $i->currency_code,
                    'issued_at' => $i->issued_at?->format('d-m-Y'),
                    'paid_at' => $i->paid_at?->format('d-m-Y'),
                    // The same signed page the customer gets — so support sees
                    // exactly the document the customer is looking at.
                    'download_url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                        'billing.invoices.download.signed',
                        now()->addMinutes(30),
                        ['invoice' => $i->uuid],
                    ),
                ])->all(),

            'payments' => $data['payments']
                ->map(fn (Payment $p): array => $this->payment($p))->all(),
        ]);
    }

    /**
     * Every payment, for finding one charge.
     */
    #[QueryParameter('search', description: 'Gateway payment id, order id, or customer email.')]
    #[QueryParameter('status', description: 'captured | failed | refunded …')]
    #[QueryParameter('method', description: 'upi | card | netbanking …')]
    public function payments(Request $request): JsonResponse
    {
        $page = $this->billing->payments($request->only(['search', 'status', 'method', 'per_page']));

        $rows = collect($page->items())->map(function (Payment $payment): array {
            $row = $this->payment($payment);

            $row['user'] = $payment->user === null ? null : [
                'uuid' => $payment->user->uuid,
                'name' => $payment->user->name,
                'email' => $payment->user->email,
            ];

            return $row;
        })->all();

        return $this->success($rows, null, 200, [
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /**
     * Subscriptions due to renew.
     */
    #[QueryParameter('days', description: 'Window ahead, default 30, max 180.')]
    #[QueryParameter('at_risk', description: 'Only those with a failed payment or a revoked mandate.')]
    public function upcoming(Request $request): JsonResponse
    {
        $page = $this->billing->upcoming($request->only(['days', 'at_risk', 'per_page']));

        $rows = collect($page->items())->map(fn (Subscription $s): array => [
            'uuid' => $s->uuid,
            'status' => $s->status?->value,
            'plan' => $s->plan?->name,
            'next_billing_at' => $s->next_billing_at?->format('d-m-Y'),
            'current_period_end' => $s->current_period_end?->format('d-m-Y'),
            'mandate_method' => $s->mandate_method,
            'mandate_revoked_at' => $s->mandate_revoked_at?->format('d-m-Y'),
            'failed_payment_count' => (int) $s->failed_payment_count,
            'cancel_at_period_end' => (bool) $s->cancel_at_period_end,
            'user' => $s->user === null ? null : [
                'uuid' => $s->user->uuid,
                'name' => $s->user->name,
                'email' => $s->user->email,
            ],
        ])->all();

        return $this->success($rows, null, 200, [
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /**
     * Webhook deliveries from the gateway.
     */
    #[QueryParameter('status', description: 'pending | processed | failed')]
    #[QueryParameter('event_type', description: 'e.g. subscription.charged')]
    public function events(Request $request): JsonResponse
    {
        $page = $this->billing->events($request->only(['status', 'event_type', 'per_page']));

        $rows = collect($page->items())->map(fn (PaymentEvent $event): array => [
            'event_id' => $event->event_id,
            'event_type' => $event->event_type,
            'gateway' => $event->gateway,
            'status' => $event->status,
            'attempts' => (int) $event->attempts,
            'error' => $event->error,
            'processed_at' => $event->processed_at?->format('d-m-Y H:i:s'),
            'created_at' => $event->created_at?->format('d-m-Y H:i:s'),
            /*
             * The payload is NOT returned.
             *
             * It is the raw gateway body — it carries card metadata, contact
             * details and the signature. Support needs to know an event
             * arrived and whether it processed; reading the envelope is a
             * different level of access and belongs behind its own permission
             * if it is ever genuinely needed.
             */
        ])->all();

        return $this->success($rows, null, 200, [
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /**
     * Renew one subscription from the gateway.
     *
     * Recovers every charge Razorpay made that we never recorded, syncs the
     * status and dates, and reports any cycle still unpaid with its payment
     * link. With `send_link`, emails and texts that link to the customer.
     *
     * Sets nothing by hand. Every period it advances is one Razorpay reports as
     * paid — the same engine as `php artisan billing:renew`.
     */
    #[BodyParameter('send_link', description: 'Also send the customer the payment link for an unpaid cycle — by email, in-app notification and push.', type: 'boolean')]
    public function renew(string $uuid, Request $request): JsonResponse
    {
        $subscription = Subscription::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->billing->renew($actor, $subscription, $request->boolean('send_link'));

        return $this->success($result->toArray(), match (true) {
            $result->recovered !== [] => 'Renewed — '.$result->summary().'.',
            $result->linkSent => 'Payment link sent to the customer.',
            $result->openInvoice !== null => 'This cycle is unpaid at Razorpay. Send the customer the payment link.',
            $result->changed() => 'Updated from the gateway — '.$result->summary().'.',
            default => 'Already in step with Razorpay — nothing to renew.',
        });
    }

    /**
     * The old name for the same action, kept so a panel tab left open across
     * the deploy does not start throwing 404s. Never sends a link.
     *
     * @deprecated use `renew`
     */
    public function reconcile(string $uuid, Request $request): JsonResponse
    {
        $request->merge(['send_link' => false]);

        return $this->renew($uuid, $request);
    }

    /**
     * @return array<string, mixed>
     */
    private function payment(Payment $payment): array
    {
        return [
            'uuid' => $payment->uuid,
            'gateway_payment_id' => $payment->gateway_payment_id,
            'gateway_order_id' => $payment->gateway_order_id,
            // String, never a float. See the class docblock.
            'amount' => (string) $payment->amount,
            'refunded_amount' => (string) $payment->refunded_amount,
            'currency_code' => $payment->currency_code,
            'status' => $payment->status,
            'method' => $payment->method,
            'method_detail' => $payment->method_detail,
            'failure_code' => $payment->failure_code,
            'failure_message' => $payment->failure_message,
            'paid_at' => $payment->paid_at?->format('d-m-Y H:i:s'),
            'created_at' => $payment->created_at?->format('d-m-Y H:i:s'),
        ];
    }
}
