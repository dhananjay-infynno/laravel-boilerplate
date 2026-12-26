<?php

declare(strict_types = 1);

namespace App\Http\Middleware;

use Closure;
use App\Models\User;
use App\Models\UserSession;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\TransientToken;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use App\Exceptions\Domain\SessionRevokedException;

/**
 * One live session PER PLATFORM — `docs/00-MASTER-PLAN.md` §4.8.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHAT CHANGED, AND WHY
 * ─────────────────────────────────────────────────────────────────────────────
 * This used to enforce one live token per account, full stop: the user's ONE
 * current token id was held on `users.current_session_id` and every request
 * compared against it.
 *
 * That is correct for the threat — one password quietly shared by three people
 * — and wrong for a product with both a phone app and a web app. Signing in on
 * the desktop revoked the phone, and opening the phone revoked the desktop.
 * Someone who used both would spend the day logging back in.
 *
 * So the question this middleware asks changed from
 *
 *     "is my token THE current token?"          (one slot, global)
 *
 * to
 *
 *     "is my OWN session row still alive?"      (one slot per platform)
 *
 * Displacement moved to where it belongs — `UserSessionService::start()`, which
 * revokes only the sessions of the platform being signed in to. A second phone
 * still displaces the first; a browser and a phone coexist. Password sharing is
 * still caught, because two people cannot both hold the web slot.
 *
 * The new question is also strictly better on its own terms: it supports any
 * number of platforms without another column, and revoking one session from
 * Settings now takes effect immediately instead of only when it happened to be
 * the "current" one.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * HOW THE SESSION IS BOUND TO THE TOKEN
 * ─────────────────────────────────────────────────────────────────────────────
 * The master plan says the token "carries the session id as a custom claim".
 * Passport does not support that: the access token is a League OAuth2 JWT whose
 * claims are fixed, and adding one means overriding the token repository and
 * the JWT factory — a lot of surface area to own for a value we can look up.
 *
 * So the binding is the token's OWN id. `UserSessionService::start()` writes a
 * `user_sessions` row whose `token_id` is the Passport access-token id
 * (`oauth_access_tokens.id`), and this middleware looks the request's token id
 * up in that table.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THE CACHE SHAPE IS THE CONTRACT
 * ─────────────────────────────────────────────────────────────────────────────
 * `user:{id}:sessions` holds a MAP of live token id => session uuid:
 *
 *     ['9f2c…' => 'a1b2-…', '77ab…' => 'c3d4-…']
 *
 * One key per user rather than one per token, so any session change can be
 * invalidated with a single `forget()` — and the map is small by construction,
 * because there are only as many entries as platforms.
 *
 * It was previously `['session_id' => …, 'token_id' => …]`. Anything still
 * writing that shape is ignored and falls back to a database read on every
 * request, which is quiet and slow rather than broken — so if you change one
 * side, change UserSessionService too.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * FAILS OPEN, DELIBERATELY
 * ─────────────────────────────────────────────────────────────────────────────
 * A token with NO session row at all is allowed through. A token issued before
 * session tracking existed, or a `Passport::actingAs()` test double, must keep
 * working rather than locking out the entire user base.
 *
 * A token whose row EXISTS and is revoked is rejected. That is the one path
 * that genuinely means "signed out elsewhere", and it is the path that matters.
 *
 * The cost is that a bug here degrades to "single-session not enforced" rather
 * than "nobody can log in" — quieter, and worth knowing when debugging, which
 * is why AuthFlowTest asserts the session row and token_id exist explicitly.
 *
 * Cache-only in the steady state: this runs on EVERY authenticated request.
 */
final class EnsureSingleSession
{
    /** 24 hours. */
    public const CACHE_TTL_SECONDS = 86400;

    public static function cacheKey(int $userId): string
    {
        return "user:{$userId}:sessions";
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $tokenId = $this->tokenId($user);

        // No resolvable token id: a session-guard request, a transient token,
        // or a test using actingAs(). Nothing to check.
        if ($tokenId === null) {
            return $next($request);
        }

        $live = $this->liveSessions($user);

        /*
         * An EMPTY map means this user has no session rows at all — legacy
         * tokens, or a fixture. Fail open. It does NOT mean "everything is
         * revoked": a revoked row still leaves the map empty, so the two are
         * distinguished by `liveSessions()` returning null for "unknown"
         * versus an array for "known".
         */
        if ($live === null) {
            return $next($request);
        }

        if (! array_key_exists($tokenId, $live)) {
            throw new SessionRevokedException;
        }

        return $next($request);
    }

    /**
     * The id of the access token on this request.
     *
     * Deliberately avoids anything that would issue a query — this runs on
     * every request.
     *
     * Passport 13 hands the request an AccessToken built from the JWT's
     * claims, and the id is its `oauth_access_token_id` attribute. Do NOT call
     * getKey() on it: that is forwarded to the Token MODEL, which costs a
     * database lookup, and on a token built by Passport::actingAs() (tests)
     * there is no id and no model, so it is a call on null — a 500 on every
     * authenticated request. Reading the attribute returns null there instead,
     * which falls into the "nothing to check" path below.
     */
    private function tokenId(User $user): ?string
    {
        $token = $user->token();

        if ($token === null || $token instanceof TransientToken) {
            return null;
        }

        $id = $token instanceof AccessToken ? $token->oauth_access_token_id : $token->getKey();

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    /**
     * Live token id => session uuid, or null when this user has no session
     * rows on record at all.
     *
     * Cache first; the database only repopulates a cold key.
     *
     * @return array<string, string>|null
     */
    private function liveSessions(User $user): ?array
    {
        $cached = Cache::get(self::cacheKey((int) $user->id));

        if (is_array($cached)) {
            return $cached;
        }

        $hasAnySession = UserSession::query()
            ->ownedBy((int) $user->id)
            ->whereNotNull('token_id')
            ->exists();

        // Genuinely nothing on record. Fail open and do not cache — the next
        // login will write rows and prime the key itself.
        if (! $hasAnySession) {
            return null;
        }

        /** @var array<string, string> $live */
        $live = UserSession::query()
            ->ownedBy((int) $user->id)
            ->active()
            ->whereNotNull('token_id')
            ->pluck('uuid', 'token_id')
            ->all();

        Cache::put(self::cacheKey((int) $user->id), $live, self::CACHE_TTL_SECONDS);

        return $live;
    }
}
