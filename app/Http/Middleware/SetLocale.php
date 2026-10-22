<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Language;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answer in the language the customer is looking at.
 *
 * In order:
 *
 *   1. `X-Locale`        — the language the app or web is rendering right now.
 *                          Both clients send it on every call, so an error toast
 *                          is always in the same language as the screen it
 *                          appears on, even in the second between switching
 *                          language and the server hearing about it.
 *   2. the user's saved language (`users.locale`) — for callers that send no
 *                          header: API clients, and anything signed in elsewhere.
 *   3. `Accept-Language` — a browser or device preference, before sign-in.
 *   4. English.
 *
 * Every candidate goes through `Language::resolve()`, which only ever returns a
 * code that is translated AND switched on by the operator. That matters for
 * more than politeness: the locale becomes part of a file path inside the
 * translator, so a raw header must never reach `App::setLocale()`.
 *
 * Previously this read a header called `locale` that neither client sent, and
 * dereferenced `Auth::user()` before authentication had run — so every message
 * came back in English whatever anyone asked for.
 */
final class SetLocale
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = Language::resolve($request->header('X-Locale') ?? $request->header('locale'))
            ?? Language::resolve($this->savedLocale($request))
            ?? Language::resolve($request->header('Accept-Language'))
            ?? Language::fallback();

        App::setLocale($locale);

        $response = $next($request);

        $response->headers->set('Content-Language', $locale);

        return $response;
    }

    /**
     * The signed-in user's language, without requiring them to be signed in.
     *
     * This runs before `auth:api`, so it asks the api guard directly; a missing
     * or bad token is simply "no saved language", never an error here — the
     * auth middleware further down is what refuses the request.
     */
    private function savedLocale(Request $request): ?string
    {
        if ($request->bearerToken() === null) {
            return null;
        }

        try {
            $locale = $request->user('api')?->locale;
        } catch (\Throwable) {
            return null;
        }

        return is_string($locale) ? $locale : null;
    }
}
