<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PushPlatform;
use App\Models\PushToken;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Registering and retiring FCM tokens.
 *
 * ── Re-registration MOVES a token; it never duplicates it ───────────────────
 *
 * FCM issues one token per app install per browser profile — NOT per user. If
 * two people sign in on the same laptop, the second registration presents the
 * same token string. `updateOrCreate` on the token re-points the row at the new
 * owner, which is the only correct behaviour: leaving it on the first user
 * would send them the second user's transfer notifications. That is a data
 * leak, not an inconvenience, which is why `token` is globally unique rather
 * than unique per user.
 *
 * ── Registering clears a previous failure ───────────────────────────────────
 *
 * A token marked dead can come back: the user reinstalls, or re-grants
 * permission, and FCM hands out the same string. Re-registration is the
 * evidence it is alive again, so `failed_at` is reset — otherwise the row stays
 * poisoned and the user never works out why notifications stopped.
 */
final readonly class PushTokenService
{
    public function register(
        User $user,
        string $token,
        ?string $deviceType = null,
        ?string $deviceName = null,
    ): PushToken {
        $platform = PushPlatform::fromDeviceType($deviceType);

        /*
         * Nothing changed, and we heard about it recently: answer without a write.
         *
         * Clients re-send their token on launch, and a client bug once sent it
         * in a tight loop — each request an UPDATE on `push_tokens`, which is
         * what turned a misbehaving phone into a crashed server. A token that
         * already belongs to this user, on this platform, is healthy, and was
         * touched in the last ten minutes needs no work at all. Anything that
         * DOES differ — another account signing in on the same device, a token
         * marked dead, a new platform — still falls through to the upsert.
         */
        $existing = PushToken::query()->where('token', $token)->first();

        if ($existing instanceof PushToken
            && (int) $existing->user_id === (int) $user->id
            && $existing->platform === $platform
            && $existing->failed_at === null
            && $existing->last_used_at !== null
            && $existing->last_used_at->gt(Carbon::now()->subMinutes(10))) {
            return $existing;
        }

        return PushToken::updateOrCreate(
            ['token' => $token],
            [
                'user_id' => $user->id,
                'platform' => $platform,
                'device_name' => $deviceName !== null ? mb_substr($deviceName, 0, 120) : null,
                // Alive again — see the docblock.
                'failed_at' => null,
                'failure_reason' => null,
                'last_used_at' => Carbon::now(),
            ],
        );
    }

    /**
     * Remove one token. Used when the user turns notifications off, and on
     * sign-out.
     *
     * Scoped to the owner: a token string is a credential for pushing to that
     * device, and letting anyone delete one by guessing it is a denial of
     * service on somebody else's notifications.
     */
    public function forget(User $user, string $token): void
    {
        PushToken::query()
            ->ownedBy((int) $user->id)
            ->where('token', $token)
            ->delete();
    }

    /** Every token for this user. Used on logout-all and account deletion. */
    public function forgetAll(User $user): void
    {
        PushToken::query()->ownedBy((int) $user->id)->delete();
    }
}
