<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\DataObjects\RenewalResult;
use App\Exceptions\Billing\RenewalNotPossible;
use App\Services\Billing\RenewalService;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Billing, as support sees it.
 *
 * ── Read-only, plus one action ──────────────────────────────────────────────
 *
 * Nothing here writes a subscription state by hand. Entitlements are granted
 * ONLY by a verified gateway webhook — that rule is the foundation of the whole
 * billing design, and an admin screen that can set `status = active` is a way
 * to give somebody a paid plan they never paid for, by accident or otherwise.
 *
 * The single write is `reconcile()`, which re-reads the truth FROM the gateway
 * and applies it. That is not an override: it is asking the same question the
 * hourly sweep asks, now, for one customer — which is what you want when a
 * webhook was dropped and somebody is locked out of an account they have paid
 * for.
 *
 * ── Why this is the module support needs most ──────────────────────────────
 *
 * "I paid and I am still locked out" is the ticket a paid product generates,
 * and until now staff could not see a single invoice, payment or webhook event
 * — the answer lived only in the Razorpay dashboard, cross-referenced by hand.
 */
final readonly class AdminBillingService
{
    public function __construct(
        private AuditLogger $audit,
        private RenewalService $renewals,
    ) {}

    /**
     * Everything billing-related for one customer.
     *
     * One call rather than three: a support agent opening this screen needs
     * all of it, and three round trips is three chances to see a half-loaded
     * page while somebody is on the phone.
     *
     * @return array{subscriptions: Collection<int, Subscription>, invoices: Collection<int, Invoice>, payments: Collection<int, Payment>}
     */
    public function forUser(User $user): array
    {
        return [
            /*
             * ALL subscriptions, not just the governing one.
             *
             * The history is the answer to most billing questions: an upgrade
             * leaves a cancelled row behind, and a customer who "was charged
             * twice" usually has two rows with one of them terminal.
             */
            'subscriptions' => Subscription::query()
                ->where('user_id', $user->id)
                ->with('plan:id,code,name')
                ->orderByDesc('id')
                ->limit(20)
                ->get(),

            'invoices' => Invoice::query()
                ->where('user_id', $user->id)
                ->orderByDesc('issued_at')
                ->limit(50)
                ->get(),

            'payments' => Payment::query()
                ->where('user_id', $user->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
        ];
    }

    /**
     * Payments across every customer, for finding a specific charge.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Payment>
     */
    public function payments(array $filters): CursorPaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return Payment::query()
            ->with('user:id,uuid,first_name,last_name,email')
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            // UPI, card, netbanking — the first thing asked when a cohort of
            // charges starts failing, because the answer is usually one method.
            ->when($filters['method'] ?? null, fn (Builder $q, $method) => $q->where('method', $method))
            ->when($search !== '', function (Builder $query) use ($search): void {
                /*
                 * Grouped, so the OR cannot escape the status filter beside it
                 * — otherwise "failed payments matching X" quietly returns
                 * every payment matching X, in any state.
                 */
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('gateway_payment_id', $search)
                        ->orWhere('gateway_order_id', $search)
                        ->orWhereHas(
                            'user',
                            fn (Builder $user) => $user->where('email', 'like', "{$search}%"),
                        );
                });
            })
            ->orderByDesc('id')
            ->cursorPaginate(min((int) ($filters['per_page'] ?? 25), 100));
    }

    /**
     * Gateway webhook deliveries.
     *
     * The first place to look when a payment succeeded and nothing happened:
     * either the event never arrived, or it arrived and failed to process, and
     * those have completely different fixes.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, PaymentEvent>
     */
    public function events(array $filters): CursorPaginator
    {
        return PaymentEvent::query()
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when(
                $filters['event_type'] ?? null,
                fn (Builder $q, $type) => $q->where('event_type', $type),
            )
            ->orderByDesc('id')
            ->cursorPaginate(min((int) ($filters['per_page'] ?? 50), 200));
    }

    /**
     * Subscriptions due to be charged.
     *
     * ── What this is actually for ───────────────────────────────────────────
     *
     * Renewals on UPI Autopay fail far more often than card renewals — a
     * mandate gets revoked in the bank's app, a balance is short on the day.
     * The rows worth attention are the ones renewing soon that ALREADY have a
     * failed attempt behind them, and those are invisible on every other
     * screen: the customer still shows as active, because they are, until the
     * grace period runs out.
     *
     * Ordered by due date so the next few days lead.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Subscription>
     */
    public function upcoming(array $filters): CursorPaginator
    {
        $days = max(1, min((int) ($filters['days'] ?? 30), 180));

        return Subscription::query()
            ->with(['user:id,uuid,first_name,last_name,email', 'plan:id,code,name'])
            ->whereNotNull('next_billing_at')
            /*
             * `nonTerminal`, so cancelled and expired rows do not appear with
             * a stale renewal date on them — a subscription that has ended
             * keeps whatever `next_billing_at` it had when it stopped.
             */
            ->nonTerminal()
            ->where('next_billing_at', '<=', now()->addDays($days))
            ->when(
                ! empty($filters['at_risk']),
                /*
                 * "At risk" is a failed attempt OR a revoked mandate. Both mean
                 * the next charge probably will not go through, and both are
                 * recoverable if somebody notices before the grace period ends.
                 */
                fn (Builder $q) => $q->where(function (Builder $inner): void {
                    $inner->where('failed_payment_count', '>', 0)
                        ->orWhereNotNull('mandate_revoked_at');
                }),
            )
            ->orderBy('next_billing_at')
            ->orderBy('id')
            ->cursorPaginate(min((int) ($filters['per_page'] ?? 25), 100));
    }

    /**
     * Renew one subscription from the gateway, and optionally ask for payment.
     *
     * A thin wrapper over `Billing\RenewalService`, which the CLI and the
     * scheduled sweep also use — so the button in the panel cannot do something
     * different from `php artisan billing:renew`. What this adds is the staff
     * context: the actor is passed through and the run is audited.
     *
     * Renewing never grants a period Razorpay has not been paid for. See the
     * service docblock.
     *
     * @throws ConflictHttpException when the subscription cannot be renewed
     */
    public function renew(User $actor, Subscription $subscription, bool $sendLink = false): RenewalResult
    {
        try {
            return $this->renewals->renew(
                $subscription,
                dryRun: false,
                sendLink: $sendLink,
                // A person pressing "Send link" means it. The 24h cooldown is
                // for the cron, not for a support agent on the phone.
                forceLink: $sendLink,
                actor: $actor,
            );
        } catch (RenewalNotPossible $e) {
            throw new ConflictHttpException($e->getMessage(), $e);
        }
    }
}
