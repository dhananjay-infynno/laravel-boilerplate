<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Enums\PushPlatform;
use App\Models\PushToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Firebase Cloud Messaging, HTTP v1.
 *
 * ── Authentication is OAuth2, not a server key ──────────────────────────────
 *
 * The legacy `Authorization: key=AAAA…` endpoint was switched off by Google in
 * 2024. v1 wants a bearer token minted from a service account: sign a JWT with
 * the account's private key, exchange it at Google's token endpoint, cache the
 * result for its lifetime.
 *
 * That exchange is done here by hand rather than by pulling in the Google API
 * client — it is forty lines of JWT signing against a dependency that drags in
 * a large tree, and the tree would be carried by every queue worker.
 *
 * ── A dead token is a NORMAL result, not an error ───────────────────────────
 *
 * Tokens rotate constantly: reinstalls, cleared browser data, revoked
 * permission. FCM answers `UNREGISTERED` or `INVALID_ARGUMENT`, and the only
 * correct response is to mark the row failed and move on. Retrying is
 * guaranteed to fail again, and throwing would fail the whole notification for
 * a user whose other three devices were reachable.
 */
final class FcmClient
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** Google issues one-hour tokens; expire ours early to avoid a race at the edge. */
    private const TOKEN_CACHE_SECONDS = 3300;

    private const CACHE_KEY = 'fcm:access_token';

    /**
     * Send one message to one token.
     *
     * Returns true on delivery to FCM — NOT on delivery to the device, which
     * nobody can confirm. A false return means the token is dead and has been
     * marked; the caller should not retry it.
     *
     * @param  array<string, string>  $data  Every value must be a STRING. FCM
     *                                       rejects the whole message if any
     *                                       data value is a number or a bool,
     *                                       and the error does not say which
     *                                       key was at fault.
     */
    public function send(PushToken $token, string $title, string $body, array $data = []): bool
    {
        return $this->sendDetailed($token, $title, $body, $data)['ok'];
    }

    /**
     * The same send, with the reason it failed.
     *
     * `send()` deliberately answers only true or false, because a notification
     * channel has nothing useful to do with the detail. `fcm:test` does: the
     * difference between `SENDER_ID_MISMATCH`, `UNREGISTERED` and a 401 is the
     * difference between three completely different fixes, and none of them are
     * guessable from "no notification arrived".
     *
     * @param  array<string, string>  $data
     * @return array{ok: bool, status: int|null, reason: string|null, detail: string|null}
     */
    public function sendDetailed(PushToken $token, string $title, string $body, array $data = []): array
    {
        if (! config('fcm.enabled')) {
            // Not configured. Logged at debug rather than silently swallowed,
            // so "why is nothing arriving in development" has an answer.
            Log::debug('FCM disabled; notification not sent.', ['title' => $title]);

            return ['ok' => false, 'status' => null, 'reason' => 'FCM_DISABLED', 'detail' => null];
        }

        $projectId = (string) config('fcm.project_id');

        if ($projectId === '') {
            throw new RuntimeException('FCM_PROJECT_ID is not set. See config/fcm.php.');
        }

        $response = Http::withToken($this->accessToken())
            ->timeout((int) config('fcm.timeout', 10))
            ->post(
                "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send",
                ['message' => $this->buildMessage($token, $title, $body, $data)],
            );

        if ($response->successful()) {
            // Cheap, and it makes a dormant device visible in Settings without
            // a separate heartbeat.
            $token->forceFill(['last_used_at' => Carbon::now()])->saveQuietly();

            return ['ok' => true, 'status' => $response->status(), 'reason' => null, 'detail' => null];
        }

        // NOT `$body` — that is the notification text, and shadowing it here
        // would send the user Google's error message as their notification.
        $error = $response->json();

        $this->handleFailure($token, $error, $response->status());

        return [
            'ok' => false,
            'status' => $response->status(),
            'reason' => (string) (data_get($error, 'error.details.0.errorCode')
                ?? data_get($error, 'error.status')
                ?? "http_{$response->status()}"),
            'detail' => (string) data_get($error, 'error.message'),
        ];
    }

    /**
     * The FCM message body.
     *
     * ── `data` values must all be strings ───────────────────────────────────
     *
     * A hard v1 requirement. `['count' => 3]` fails the entire send with a
     * generic 400, so everything is cast at the boundary rather than trusted.
     *
     * ── Web gets `webpush.fcm_options.link`, not `notification.click_action` ─
     *
     * They are different fields on different platforms and the wrong one is
     * ignored without complaint, producing a notification that opens the app
     * root instead of the transfer it is about.
     *
     * @param  array<string, string>  $data
     * @return array<string, mixed>
     */
    private function buildMessage(PushToken $token, string $title, string $body, array $data): array
    {
        $platform = $token->platform;

        $stringData = [];

        foreach ($data as $key => $value) {
            $stringData[$key] = (string) $value;
        }

        $message = [
            'token' => $token->token,
            'notification' => ['title' => $title, 'body' => $body],
            'data' => $stringData,
        ];

        if ($platform === PushPlatform::Android) {
            $message['android'] = [
                // Transfers expire; a notification that arrives an hour late
                // because the device was dozing has missed its purpose.
                'priority' => 'high',
                'notification' => [
                    /*
                     * COLLAPSED PER TRANSFER, not globally.
                     *
                     * "Accepted" superseding "received" for the same transfer
                     * is right. Two different transfers collapsing into one is
                     * money the user never hears about.
                     */
                    'tag' => $stringData['transfer_uuid'] ?? null,
                    'channel_id' => 'transfers',
                ],
            ];
        }

        if ($platform === PushPlatform::Ios) {
            /*
             * Relayed by FCM to Apple, which needs an APNs auth key uploaded to
             * the Firebase project. Without it these are accepted here and
             * dropped there — see PushPlatform::needsApns().
             */
            $message['apns'] = [
                'headers' => ['apns-priority' => '10'],
                'payload' => ['aps' => ['sound' => 'default', 'badge' => 1]],
            ];
        }

        if ($platform === PushPlatform::Web) {
            $link = $stringData['route'] ?? (string) config('fcm.default_route');

            $message['webpush'] = [
                'headers' => ['Urgency' => 'high'],
                'notification' => ['icon' => '/icon-192.png'],
                // MUST be absolute, and must be on the same origin as the
                // service worker or the browser refuses to open it.
                'fcm_options' => ['link' => rtrim((string) config('app.web_url'), '/').$link],
            ];
        }

        return $message;
    }

    /**
     * Decide whether a failure kills the token or is worth retrying.
     *
     * @param  array<string, mixed>|null  $body
     */
    private function handleFailure(PushToken $token, ?array $body, int $status): bool
    {
        $reason = data_get($body, 'error.details.0.errorCode')
            ?? data_get($body, 'error.status')
            ?? "http_{$status}";

        /*
         * UNREGISTERED     the app was uninstalled, or the browser revoked it
         * INVALID_ARGUMENT the token is malformed — usually a stale format
         *
         * Both are permanent. Marking the row stops every future send wasting
         * a request on it, and stops the failure count looking like an outage.
         */
        if (in_array($reason, ['UNREGISTERED', 'INVALID_ARGUMENT'], true) || $status === 404) {
            $token->forceFill([
                'failed_at' => Carbon::now(),
                'failure_reason' => mb_substr((string) $reason, 0, 60),
            ])->saveQuietly();

            return false;
        }

        // Everything else — a 429, a 503, an expired credential — is ours or
        // Google's, and the token is probably fine. Logged, not marked.
        Log::warning('FCM send failed.', [
            'push_token_id' => $token->id,
            'platform' => $token->platform->value,
            'status' => $status,
            'reason' => $reason,
        ]);

        return false;
    }

    /**
     * Try to authenticate, ignoring the cache. Null means it worked.
     *
     * Exists for `php artisan fcm:check`. Every other check that command makes
     * is inference from the shape of a file; this is the one that proves the
     * credential is live — it catches a key deleted in the console (which looks
     * perfectly valid on disk), a disabled service account, and a machine clock
     * skewed far enough that Google rejects the JWT as already expired.
     *
     * The cache is cleared first on purpose. Checking a setup by reading back a
     * token minted an hour ago, possibly before the thing you just changed,
     * answers a question nobody asked.
     */
    public function probeCredentials(): ?string
    {
        Cache::forget(self::CACHE_KEY);

        try {
            $this->accessToken();

            return null;
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * A cached OAuth2 access token for the service account.
     */
    private function accessToken(): string
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $credentials = $this->credentials();

        $assertion = $this->signedAssertion(
            (string) ($credentials['client_email'] ?? ''),
            (string) ($credentials['private_key'] ?? ''),
        );

        $response = Http::asForm()->timeout((int) config('fcm.timeout', 10))->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        $accessToken = $response->json('access_token');

        if (! $response->successful() || ! is_string($accessToken)) {
            throw new RuntimeException(
                'Could not obtain an FCM access token. Check the service account JSON: '
                .$response->body()
            );
        }

        Cache::put(self::CACHE_KEY, $accessToken, self::TOKEN_CACHE_SECONDS);

        return $accessToken;
    }

    /**
     * The service account, from a file path or an inline JSON string.
     *
     * @return array<string, mixed>
     */
    private function credentials(): array
    {
        $source = (string) config('fcm.credentials');

        if ($source === '') {
            throw new RuntimeException('FCM_CREDENTIALS is not set. See config/fcm.php.');
        }

        // Inline JSON, for hosts with env vars and no writable disk.
        $raw = str_starts_with(trim($source), '{')
            ? $source
            : (is_readable($source) ? (string) file_get_contents($source) : '');

        if ($raw === '') {
            throw new RuntimeException(
                "FCM credentials not readable at {$source}. Firebase console -> Project settings"
                .' -> Service accounts -> Generate new private key.'
            );
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! isset($decoded['client_email'], $decoded['private_key'])) {
            throw new RuntimeException(
                'The FCM credentials file is not a Firebase service account JSON.'
            );
        }

        return $decoded;
    }

    /**
     * A signed JWT assertion — RS256, as Google requires.
     *
     * Hand-rolled rather than pulled from a library: it is one `openssl_sign`
     * call and three base64url encodings, against a dependency tree every queue
     * worker would otherwise carry.
     */
    private function signedAssertion(string $clientEmail, string $privateKey): string
    {
        if ($clientEmail === '' || $privateKey === '') {
            throw new RuntimeException('The service account JSON is missing client_email or private_key.');
        }

        $now = time();

        $header = ['alg' => 'RS256', 'typ' => 'JWT'];

        $claims = [
            'iss' => $clientEmail,
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            // Google's maximum. Ours is cached for less than this anyway.
            'exp' => $now + 3600,
        ];

        $payload = $this->base64Url(json_encode($header, JSON_THROW_ON_ERROR))
            .'.'
            .$this->base64Url(json_encode($claims, JSON_THROW_ON_ERROR));

        $signature = '';

        if (! openssl_sign($payload, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException(
                'Could not sign the FCM assertion. Is the private key in the service account intact?'
                .' A key pasted through an .env file often loses its newlines.'
            );
        }

        return $payload.'.'.$this->base64Url($signature);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
