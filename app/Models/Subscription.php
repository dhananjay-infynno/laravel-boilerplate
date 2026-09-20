<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\Traits\BaseModel;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A user has at most one non-terminal subscription at a time — enforced in
 * SubscriptionService and checked by the hourly reconcile job.
 *
 * A `trialing` row has no gateway and no plan_price_id: it is never charged.
 *
 * @property SubscriptionStatus $status
 */
class Subscription extends Model
{
    use BaseModel, HasFactory, HasUuid;

    protected $fillable = [
        'user_id', 'plan_id', 'plan_price_id', 'gateway', 'gateway_subscription_id',
        'gateway_customer_id', 'gateway_mandate_id', 'mandate_method',
        'mandate_max_amount', 'mandate_revoked_at', 'status',
        'current_period_start', 'current_period_end', 'trial_ends_at',
        'cancel_at_period_end', 'cancelled_at', 'ends_at', 'grace_ends_at',
        'failed_payment_count', 'last_payment_at', 'next_billing_at', 'metadata',
    ];

    /** BaseModel reads this off OTHER instances, so it must be public. */
    public array $queryable = ['id', 'uuid', 'created_at'];

    protected $exactFilters = [
        'status', 'gateway', 'gateway_subscription_id', 'mandate_method', 'plan_id',
    ];

    protected $defaultSort = '-created_at';

    protected $relationship = [
        'plan' => ['model' => Plan::class],
        'plan_price' => ['model' => PlanPrice::class],
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'mandate_max_amount' => 'decimal:2',
            'mandate_revoked_at' => 'immutable_datetime',
            'current_period_start' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'trial_ends_at' => 'immutable_datetime',
            'cancel_at_period_end' => 'boolean',
            'cancelled_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'grace_ends_at' => 'immutable_datetime',
            'failed_payment_count' => 'integer',
            'last_payment_at' => 'immutable_datetime',
            'next_billing_at' => 'immutable_datetime',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function planPrice(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Anything the reconcile job still needs to watch.
     *
     * `cancelled` counts: entitlements survive until current_period_end.
     * `pending` counts too: a checkout that was opened and never confirmed is
     * precisely what reconciliation is for — the webhook may simply have been
     * dropped.
     *
     * This is NOT the scope for "what plan is the user on". See `governing`.
     */
    public function scopeNonTerminal(Builder $query): Builder
    {
        return $query->whereIn('status', SubscriptionStatus::nonTerminal());
    }

    /**
     * The row that decides what the user may do and which plan the UI shows.
     *
     * Non-terminal MINUS pending. A `pending` row is an unpaid checkout, and
     * treating it as current is how a failed payment ended up displaying the
     * new plan as active — see the docblock on `SubscriptionStatus::Pending`.
     *
     * Both `EntitlementService` and `SubscriptionService::currentFor()` go
     * through here so they cannot drift apart.
     */
    public function scopeGoverning(Builder $query): Builder
    {
        return $query->whereIn('status', SubscriptionStatus::governing());
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }
}
