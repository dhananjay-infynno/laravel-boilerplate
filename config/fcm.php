<?php

declare(strict_types=1);

/**
 * Firebase Cloud Messaging — the HTTP v1 API.
 *
 * ── The legacy server key does NOT work ─────────────────────────────────────
 *
 * Most tutorials still show `Authorization: key=AAAA...` against
 * `fcm.googleapis.com/fcm/send`. Google turned that endpoint off in 2024. The
 * v1 API authenticates with a Google service account and a short-lived OAuth2
 * access token, which is what `FcmClient` mints.
 *
 * So the credential you need is the SERVICE ACCOUNT JSON — Firebase console ->
 * Project settings -> Service accounts -> Generate new private key. Not the
 * "Server key" on the Cloud Messaging tab.
 */
/**
 * Find the service account without insisting on a particular filename.
 *
 * Firebase names the download `<project>-firebase-adminsdk-<hash>.json`. Every
 * guide then says "rename it to service-account.json", and the step gets
 * skipped — at which point the file is present, correct, and unreadable by the
 * app, with the only symptom being that notifications stop arriving.
 *
 * So: an explicit `FCM_CREDENTIALS` wins, then the conventional name, then the
 * file Firebase actually gave you. Exactly one adminsdk file is required — with
 * two, guessing which key to authenticate with is worse than saying so.
 */
$credentials = (static function (): string {
    $configured = env('FCM_CREDENTIALS');

    if (is_string($configured) && trim($configured) !== '') {
        return $configured;
    }

    $conventional = storage_path('app/firebase/service-account.json');

    if (is_readable($conventional)) {
        return $conventional;
    }

    $found = glob(storage_path('app/firebase/*firebase-adminsdk*.json')) ?: [];

    return count($found) === 1 ? $found[0] : $conventional;
})();

return [
    'enabled' => env('FCM_ENABLED', false),

    /** Firebase project id. Appears in the service account JSON as `project_id`. */
    'project_id' => env('FCM_PROJECT_ID'),

    /*
     * Absolute path to the service account JSON, OR the JSON itself.
     *
     * A path is right for a normal server; the inline form exists for hosts
     * that only offer environment variables and no writable disk. Keep the file
     * OUT of the repository — it is a credential that can send notifications to
     * every user you have.
     */
    'credentials' => $credentials,

    /*
     * Seconds. FCM is normally fast; a long timeout here would hold a queue
     * worker open while a user waits for a transfer to be accepted.
     */
    'timeout' => (int) env('FCM_TIMEOUT', 10),

    /**
     * Where a notification tap should land when the payload carries no route.
     * The clients read `data.route`; this is only the fallback.
     */
    'default_route' => '/external-transfers',
];
