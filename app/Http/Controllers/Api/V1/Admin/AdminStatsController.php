<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Entry;
use App\Models\Subscription;
use App\Models\User;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The numbers on the admin landing page.
 *
 * ── Cached for five minutes, on purpose ─────────────────────────────────────
 *
 * Every figure here is a `COUNT(*)` over a table that only grows. They are not
 * decisions — nobody acts differently because signups today is 7 rather than 6 —
 * so serving them a few minutes stale costs nothing, while recomputing them on
 * every dashboard load means a handful of full scans each time an admin
 * refreshes, forever.
 *
 * The cache store is the database in this deployment, so this is one cheap
 * keyed read standing in front of several expensive aggregates.
 *
 * @tags Admin / Stats
 */
#[Group('Admin / Stats', weight: 72)]
final class AdminStatsController extends Controller
{
    use ApiResponser;

    private const CACHE_KEY = 'admin:stats';

    private const CACHE_SECONDS = 300;

    public function __invoke(): JsonResponse
    {
        $stats = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function (): array {
            $today = Carbon::today();

            return [
                'users' => [
                    'total' => User::query()->count(),
                    'suspended' => User::query()->where('is_suspended', true)->count(),
                    'new_today' => User::query()->where('created_at', '>=', $today)->count(),
                    'new_this_month' => User::query()
                        ->where('created_at', '>=', $today->copy()->startOfMonth())
                        ->count(),
                    /*
                     * "Verified" is the honest denominator for anything else on
                     * this page: registration alone starts no trial and grants
                     * no entitlements, so an unverified row is an address
                     * somebody typed, not a user.
                     */
                    'verified' => User::query()->whereNotNull('email_verified_at')->count(),
                ],

                'subscriptions' => [
                    'trialing' => $this->countByStatus(SubscriptionStatus::Trialing),
                    'active' => $this->countByStatus(SubscriptionStatus::Active),
                    'past_due' => $this->countByStatus(SubscriptionStatus::PastDue),
                    'cancelled' => $this->countByStatus(SubscriptionStatus::Cancelled),
                ],

                'entries' => [
                    'total' => Entry::query()->count(),
                    'today' => Entry::query()->where('created_at', '>=', $today)->count(),
                ],

                'generated_at' => Carbon::now()->format('d-m-Y H:i:s'),
            ];
        });

        return $this->success($stats);
    }

    private function countByStatus(SubscriptionStatus $status): int
    {
        return Subscription::query()->where('status', $status)->count();
    }
}
