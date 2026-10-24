<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\User;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer, as staff sees them.
 *
 * ── Deliberately hand-written, not `ResourceFilterable` ─────────────────────
 *
 * The shared trait serialises `$queryable + $fillable`, which on `User` is
 * thirty-odd columns including billing address and
 * `registration_source`. That is the right default for a user reading their own
 * record and the wrong one for a support agent reading somebody else's: the
 * list grows every time a column is added, and nobody re-reviews what staff can
 * see when it does.
 *
 * So this is an explicit allow-list. Adding a field here is a decision someone
 * makes on purpose.
 *
 * @property User $resource
 */
#[SchemaName('AdminUser')]
final class AdminUserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->resource;

        return [
            // The public identifier. The internal id never leaves the API.
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            // Deprecated alias of `phone`, for an admin build that predates the
            // single phone column. Remove once no such build is deployed.
            'mobile_no' => $user->phone,
            'status' => $user->status?->value,
            'is_suspended' => (bool) $user->is_suspended,
            'suspended_reason' => $user->suspended_reason,
            'email_verified_at' => $user->email_verified_at?->format('d-m-Y H:i:s'),
            'last_login_at' => $user->last_login_at?->format('d-m-Y H:i:s'),
            'created_at' => $user->created_at?->format('d-m-Y H:i:s'),

            /*
             * Counts rather than contents.
             *
             * Enough to answer "has this person actually used it" and "is the
             * account worth chasing" without opening anybody's cashbook. Only
             * present when the query asked for them, so a detail screen and a
             * list can share this resource without the list silently running
             * two subqueries per row.
             */
            'accounts_count' => $this->whenCounted('accounts'),
            'entries_count' => $this->whenCounted('entries'),

            'subscription' => $this->whenLoaded('activeSubscription', function () use ($user) {
                $subscription = $user->activeSubscription;

                if ($subscription === null) {
                    return null;
                }

                return [
                    'uuid' => $subscription->uuid,
                    'status' => $subscription->status?->value,
                    'plan' => $subscription->relationLoaded('plan')
                        ? $subscription->plan?->name
                        : null,
                    'trial_ends_at' => $subscription->trial_ends_at?->format('d-m-Y'),
                    'current_period_end' => $subscription->current_period_end?->format('d-m-Y'),
                ];
            }),

            'roles' => $this->whenLoaded(
                'roles',
                fn () => $user->roles->pluck('name')->all(),
            ),
        ];
    }
}
