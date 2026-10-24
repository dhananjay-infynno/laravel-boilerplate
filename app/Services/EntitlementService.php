<?php

declare(strict_types=1);

namespace App\Services;

use App\DataObjects\Entitlements;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * The single place that decides what a user may do — `docs/03-BILLING.md` §10.
 *
 * Cached, because EnsureCanWrite consults it on EVERY mutating request. At the
 * target load an uncached database read here is thousands of extra queries per
 * second that all re-derive a value which changes about once a month.
 *
 * A 15-minute TTL sits under the explicit invalidation so that a missed
 * `forget()` self-heals rather than leaving someone locked out (or, worse, let
 * in) indefinitely.
 *
 * `final` on purpose: tests seed the cache key rather than mocking, which
 * exercises the real resolution path instead of a stand-in that can drift.
 */
final class EntitlementService
{
    private const TTL_SECONDS = 900;

    public function for(int $userId): Entitlements
    {
        $cached = Cache::get(self::cacheKey($userId));

        if ($cached instanceof Entitlements) {
            return $cached;
        }

        $entitlements = $this->resolve($userId);

        Cache::put(self::cacheKey($userId), $entitlements, self::TTL_SECONDS);

        return $entitlements;
    }

    public function forget(int $userId): void
    {
        Cache::forget(self::cacheKey($userId));
    }

    public static function cacheKey(int $userId): string
    {
        return "user:{$userId}:entitlements";
    }

    /**
     * Derive from the subscription. Read the status table in
     * `docs/03-BILLING.md` §5 alongside this.
     */
    private function resolve(int $userId): Entitlements
    {
        /** @var Subscription|null $subscription */
        /*
         * `governing()`, NOT `nonTerminal()`.
         *
         * A `pending` row is a checkout nobody has paid for. Including it here
         * meant tapping Subscribe granted the new plan's account limit before
         * Razorpay had taken anything — and a failed payment left it granted.
         * Entitlements come from verified webhooks only.
         */
        $subscription = Subscription::query()
            ->with('plan')
            ->where('user_id', $userId)
            ->governing()
            ->latest('id')
            ->first();

        if (! $subscription instanceof Subscription || $subscription->plan === null) {
            return Entitlements::none();
        }

        $status = $subscription->status;
        $canWrite = $this->canWrite($subscription, $status);

        return new Entitlements(
            maxAccounts: $canWrite ? (int) $subscription->plan->max_accounts : 0,
            canWrite: $canWrite,
            canExternalTransfer: $canWrite && (bool) $subscription->plan->feature('external_transfers', true),
            // Always true — see Entitlements::toArray().
            canExport: true,
            planCode: (string) $subscription->plan->code,
            status: $status,
            trialEndsAt: $this->moment($subscription->trial_ends_at),
            currentPeriodEnd: $this->moment($subscription->current_period_end),
            graceEndsAt: $this->moment($subscription->grace_ends_at),
            canAttach: $canWrite && (bool) $subscription->plan->feature('attachments', false),
        );
    }

    private function canWrite(Subscription $subscription, SubscriptionStatus $status): bool
    {
        $now = CarbonImmutable::now();

        return match ($status) {
            // Trial: writable until it expires. The nightly sweep flips the
            // row, but the date is checked here too so a missed sweep does not
            // hand out free months.
            SubscriptionStatus::Trialing => $this->isFuture($subscription->trial_ends_at, $now),

            /*
             * Active — unless its scheduled cancellation date has passed.
             *
             * Cancelling keeps the row `active` until Razorpay's
             * `subscription.cancelled` webhook lands at period end. If that
             * webhook is lost, the date is the backstop: a plan the customer
             * asked to end does not keep granting access because a message
             * went missing. A plan that RENEWS is never cut off by date here —
             * a late renewal webhook must not lock out somebody who paid.
             */
            SubscriptionStatus::Active => ! $subscription->cancel_at_period_end
                || $this->isFuture($subscription->current_period_end, $now),

            // Cancelled but paid through the period — they keep what they paid for.
            SubscriptionStatus::Cancelled => $this->isFuture($subscription->current_period_end, $now),

            // Grace period. A UPI mandate failing for a day is routine in this
            // market — bank downtime, month-end balance — and locking out a
            // paying customer over it costs more in churn than the charge.
            //
            // FAILS OPEN when grace_ends_at is null: a webhook that set
            // past_due without a grace date must not silently lock someone out.
            SubscriptionStatus::PastDue => $subscription->grace_ends_at === null
                || $this->isFuture($subscription->grace_ends_at, $now),

            // Unreachable — `governing()` filters these out before we get here.
            // Spelled out anyway so adding a case to the enum breaks the build
            // rather than silently defaulting someone into write access.
            SubscriptionStatus::Pending,
            SubscriptionStatus::Paused,
            SubscriptionStatus::Expired => false,
        };
    }

    private function isFuture(mixed $value, CarbonImmutable $now): bool
    {
        $moment = $this->moment($value);

        return $moment !== null && $moment->greaterThan($now);
    }

    /**
     * Normalise whatever the cast handed back into a CarbonImmutable.
     *
     * Since the models moved to `immutable_datetime` this receives a
     * CarbonImmutable and the first branch handles it. The int and string
     * branches are KEPT deliberately: they cost nothing, and they mean a row
     * written before the cast change — or a raw value from a query builder that
     * bypasses casting — still resolves instead of throwing.
     */
    private function moment(mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (is_int($value) || ctype_digit((string) $value)) {
            return CarbonImmutable::createFromTimestamp((int) $value);
        }

        return CarbonImmutable::parse((string) $value);
    }
}
