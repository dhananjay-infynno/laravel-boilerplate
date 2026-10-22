<?php

declare(strict_types=1);

namespace App\Enums;

enum SubscriptionStatus: string
{
    /**
     * Checkout was opened. Nothing has been paid, and NOTHING is granted.
     *
     * ── Why this case exists ────────────────────────────────────────────────
     *
     * Checkout used to write the new row as `trialing`. Entitlements resolve to
     * the newest non-terminal row, so the moment a user tapped Subscribe — before
     * Razorpay had taken a rupee — the app showed the new plan as their current
     * plan and handed out its account limit. A failed payment left it that way.
     *
     * A `pending` row is deliberately invisible to `Subscription::governing()`:
     * whatever the user had before (trial, or the plan they are upgrading from)
     * keeps governing until a verified webhook says otherwise. It is still
     * non-terminal, so the reconcile job watches it and activation retires it.
     */
    case Pending = 'pending';

    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            // In the request's language — shown to customers on the billing screens.
            self::Pending => (string) __('billing.status.pending'),
            self::Trialing => (string) __('billing.status.trialing'),
            self::Active => (string) __('billing.status.active'),
            self::PastDue => (string) __('billing.status.past_due'),
            self::Paused => (string) __('billing.status.paused'),
            self::Cancelled => (string) __('billing.status.cancelled'),
            self::Expired => (string) __('billing.status.expired'),
        };
    }

    /** A user may hold at most one non-terminal subscription at a time. */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Cancelled, self::Expired => true,
            // `pending` is not terminal — it is waiting. It can still become
            // active when the webhook lands, and until then the reconcile job
            // needs to keep an eye on it.
            self::Pending, self::Trialing, self::Active, self::PastDue, self::Paused => false,
        };
    }

    /**
     * Whether the ledger is writable in this state.
     *
     * `past_due` deliberately fails open — see 03-BILLING.md §5. A transient UPI
     * failure must not lock a paying customer out of their own book.
     */
    public function canWrite(): bool
    {
        return match ($this) {
            self::Trialing, self::Active, self::PastDue => true,
            // `pending` grants nothing. It is not even consulted in practice —
            // `governing()` skips these rows — but if one ever reached here the
            // answer must be no.
            self::Pending, self::Paused, self::Cancelled, self::Expired => false,
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** Waiting on a payment nobody has confirmed yet. Grants nothing. */
    public function isPending(): bool
    {
        return $this === self::Pending;
    }

    /**
     * The statuses that actually govern a user's access.
     *
     * Non-terminal MINUS pending. `Subscription::scopeGoverning()` and
     * EntitlementService both read this, so they can never disagree.
     *
     * @return array<int, self>
     */
    public static function governing(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $s): bool => ! $s->isTerminal() && ! $s->isPending(),
        ));
    }

    /** @return array<int, self> */
    public static function nonTerminal(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $s): bool => ! $s->isTerminal()));
    }
}
