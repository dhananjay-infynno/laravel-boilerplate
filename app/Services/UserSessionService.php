<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SessionPlatform;
use App\Http\Middleware\EnsureSingleSession;
use App\Models\User;
use App\Models\UserSession;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\PersonalAccessTokenResult;

/**
 * The WRITE side of the session contract.
 *
 * Read EnsureSingleSession's docblock before changing anything here — the two
 * must agree exactly, and a mismatch silently disables session enforcement
 * rather than failing loudly.
 *
 * The contract:
 *   - `user_sessions.token_id` = the Passport access-token id
 *   - one LIVE row per platform: a phone and a browser coexist, a second phone
 *     displaces the first (see SessionPlatform)
 *   - cache key `user:{id}:sessions` holds a MAP of live token id => session
 *     uuid, and the middleware reads nothing else
 *
 * `users.current_session_id` still exists and is still written, but it is now
 * only "the most recent login", used for display and for the `session_id` in
 * the auth payload. It is NOT what authorises a request — one column cannot
 * hold two live sessions, which is exactly why the middleware stopped reading
 * it.
 */
final readonly class UserSessionService
{
    /**
     * Start a session for a freshly-issued token, displacing the previous
     * session ON THE SAME PLATFORM ONLY.
     *
     * The token must already exist when this is called — start() revokes the
     * displaced tokens, so issuing afterwards would revoke the new one too.
     *
     * ── The platform comes from the client, and that is fine ────────────────
     *
     * `X-Device-Type: web` is what buys a caller the web slot instead of the
     * mobile one. A malicious client could lie about it — and gain nothing:
     * the worst it can do is displace a session belonging to the same account,
     * which is to say its own. It cannot read anything, and it cannot create a
     * third slot, because there are only two.
     */
    public function start(
        User $user,
        PersonalAccessTokenResult $token,
        ?Request $request = null,
        string $displacedReason = 'new_login',
    ): UserSession {
        $request ??= request();

        /*
         * `accessTokenId` is already in memory from the OAuth server response.
         *
         * `$token->token->id` is the same value but routes through
         * PersonalAccessTokenResult::getToken(), which runs a SELECT — a
         * pointless query on the login hot path.
         */
        $tokenId = (string) $token->accessTokenId;
        $deviceType = $this->header($request, 'X-Device-Type');
        $platform = SessionPlatform::fromDeviceType($deviceType);

        return DB::transaction(function () use (
            $user, $tokenId, $request, $displacedReason, $deviceType, $platform
        ): UserSession {
            $this->displacePlatform($user, $platform, $displacedReason, exceptTokenId: $tokenId);

            $session = UserSession::create([
                'user_id' => $user->id,
                'token_id' => $tokenId,
                'device_name' => $this->header($request, 'X-Device-Name'),
                'device_type' => $deviceType,
                'app_version' => $this->header($request, 'X-App-Version'),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
                'last_activity_at' => Carbon::now(),
            ]);

            // Most recent login, for display. NOT what authorises requests.
            $user->forceFill(['current_session_id' => $session->uuid])->save();

            $this->forgetCache((int) $user->id);

            return $session;
        });
    }

    /**
     * End the session behind the current token. Used by logout.
     *
     * Only THIS token's session. Signing out of the web app must not sign the
     * user out of their phone — that is the whole point of the per-platform
     * model, and blanking every row here would undo it.
     */
    public function end(User $user, ?string $tokenId, string $reason = 'logout'): void
    {
        if ($tokenId === null) {
            return;
        }

        /** @var UserSession|null $session */
        $session = UserSession::query()
            ->ownedBy((int) $user->id)
            ->where('token_id', $tokenId)
            ->active()
            ->first();

        if ($session !== null) {
            $session->update(['revoked_at' => Carbon::now(), 'revoked_reason' => $reason]);
        }

        $this->revokeTokenById($user, $tokenId);

        // Only if the session being ended was the one on display.
        if ($session !== null && $user->current_session_id === $session->uuid) {
            $user->forceFill(['current_session_id' => null])->save();
        }

        $this->forgetCache((int) $user->id);
    }

    /**
     * Revoke everything. Used by logout-all, password reset, admin
     * force-logout and account deletion.
     */
    public function endAll(User $user, string $reason = 'logout'): void
    {
        DB::transaction(function () use ($user, $reason): void {
            $this->revokeAllTokens($user);
            $this->revokeAllSessions($user, $reason);

            $user->forceFill(['current_session_id' => null])->save();
        });

        $this->forgetCache((int) $user->id);
    }

    /**
     * Revoke one session by uuid.
     *
     * Returns false when it is not theirs — the caller surfaces that as a 404,
     * not a 403, because confirming existence would leak another user's
     * session ids.
     */
    public function revoke(User $user, string $sessionUuid, string $reason = 'logout'): bool
    {
        /** @var UserSession|null $session */
        $session = UserSession::query()
            ->ownedBy((int) $user->id)
            ->where('uuid', $sessionUuid)
            ->first();

        if ($session === null) {
            return false;
        }

        if (is_string($session->token_id) && $session->token_id !== '') {
            $this->revokeTokenById($user, $session->token_id);
        }

        $session->update(['revoked_at' => Carbon::now(), 'revoked_reason' => $reason]);

        if ($user->current_session_id === $session->uuid) {
            $user->forceFill(['current_session_id' => null])->save();
        }

        /*
         * UNCONDITIONAL, and it did not used to be.
         *
         * The cache now holds every live session, not just the current one, so
         * revoking any of them invalidates it. Forgetting only when the
         * revoked session happened to be `current_session_id` meant revoking a
         * device from Settings did nothing for up to 24 hours — the middleware
         * kept reading a cached map that still listed it.
         */
        $this->forgetCache((int) $user->id);

        return true;
    }

    /**
     * Write the map EnsureSingleSession reads: live token id => session uuid.
     *
     * Rebuilt from the database rather than patched, so it cannot drift from
     * what is actually there. Any other shape is ignored by the middleware,
     * which then falls back to a database read on every single request —
     * quiet, and slow.
     */
    public function primeCache(int $userId): void
    {
        Cache::put(
            EnsureSingleSession::cacheKey($userId),
            UserSession::query()
                ->ownedBy($userId)
                ->active()
                ->whereNotNull('token_id')
                ->pluck('uuid', 'token_id')
                ->all(),
            EnsureSingleSession::CACHE_TTL_SECONDS,
        );
    }

    public function forgetCache(int $userId): void
    {
        Cache::forget(EnsureSingleSession::cacheKey($userId));
    }

    /**
     * Revoke the live sessions on ONE platform, and their tokens with them.
     *
     * Token revocation is driven off the session rows rather than "every token
     * this user has", which is what it used to be. A token with no session row
     * — issued before session tracking existed — is therefore left alone, and
     * so is the other platform's live token. That second part is the change.
     */
    private function displacePlatform(
        User $user,
        SessionPlatform $platform,
        string $reason,
        ?string $exceptTokenId = null,
    ): void {
        $query = UserSession::query()
            ->ownedBy((int) $user->id)
            ->active()
            ->onPlatform($platform);

        if ($exceptTokenId !== null) {
            $query->where('token_id', '!=', $exceptTokenId);
        }

        $displaced = $query->get();

        if ($displaced->isEmpty()) {
            return;
        }

        $tokenIds = $displaced
            ->pluck('token_id')
            ->filter(fn ($id): bool => is_string($id) && $id !== '')
            ->all();

        if ($tokenIds !== []) {
            DB::table('oauth_access_tokens')
                ->where('user_id', $user->id)
                ->whereIn('id', $tokenIds)
                ->update(['revoked' => true]);
        }

        UserSession::query()
            ->whereIn('id', $displaced->pluck('id')->all())
            ->update(['revoked_at' => Carbon::now(), 'revoked_reason' => $reason]);
    }

    private function revokeAllTokens(User $user, ?string $exceptTokenId = null): void
    {
        $query = DB::table('oauth_access_tokens')
            ->where('user_id', $user->id)
            ->where('revoked', false);

        if ($exceptTokenId !== null) {
            $query->where('id', '!=', $exceptTokenId);
        }

        $query->update(['revoked' => true]);
    }

    private function revokeTokenById(User $user, string $tokenId): void
    {
        DB::table('oauth_access_tokens')
            ->where('user_id', $user->id)
            ->where('id', $tokenId)
            ->update(['revoked' => true]);
    }

    private function revokeAllSessions(User $user, string $reason, ?string $exceptTokenId = null): void
    {
        $query = UserSession::query()->ownedBy((int) $user->id)->active();

        if ($exceptTokenId !== null) {
            $query->where('token_id', '!=', $exceptTokenId);
        }

        $query->update(['revoked_at' => Carbon::now(), 'revoked_reason' => $reason]);
    }

    private function header(Request $request, string $name): ?string
    {
        $value = $request->header($name);

        return is_string($value) && $value !== '' ? mb_substr($value, 0, 120) : null;
    }
}
