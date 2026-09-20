<?php

declare(strict_types=1);

namespace App\Channels;

use App\Models\PushToken;
use App\Models\User;
use App\Services\Push\FcmClient;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The `fcm` notification channel.
 *
 * A notification opts in by implementing `toFcm($notifiable): array` returning
 * `['title' => …, 'body' => …, 'data' => […]]`.
 *
 * ── One notification, every live device ─────────────────────────────────────
 *
 * A person has a phone and one or two browsers, and a transfer that needs
 * answering should reach all of them. Sending to the "current" device would
 * mean the notification arrives on whichever one they used last, which is
 * rarely the one in their hand.
 *
 * ── A failing token never fails the notification ────────────────────────────
 *
 * `FcmClient::send` marks a dead token and returns false. Letting that throw
 * would abort the loop, so a user with one stale browser token would stop
 * receiving anything anywhere — and the queue would retry a send that is
 * guaranteed to fail again.
 */
final readonly class FcmChannel
{
    public function __construct(private FcmClient $client) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toFcm')) {
            return;
        }

        /** @var array{title?: string, body?: string, data?: array<string, string>} $payload */
        $payload = $notification->toFcm($notifiable);

        $title = (string) ($payload['title'] ?? '');
        $body = (string) ($payload['body'] ?? '');

        if ($title === '' && $body === '') {
            return;
        }

        $tokens = PushToken::query()
            ->ownedBy((int) $notifiable->id)
            ->live()
            ->get();

        foreach ($tokens as $token) {
            try {
                // Deliberately ignoring the RESULT — see the docblock. The
                // client has already recorded whatever went wrong.
                $this->client->send($token, $title, $body, $payload['data'] ?? []);
            } catch (Throwable $exception) {
                /*
                 * A THROW here is a configuration fault, not a dead token: a
                 * missing service account JSON, a private key that lost its
                 * newlines coming through .env, a wrong project id.
                 *
                 * It must not escape. `via()` returns ['database', 'fcm'], and
                 * both run inside ONE queued job — so an exception on this
                 * channel fails a job that has already written the database
                 * notification, and the retry writes it a second time. The user
                 * would see the transfer listed twice in the app because push
                 * was misconfigured, which is a bizarre thing to have to debug.
                 *
                 * Logged at error, so it is loud in the log and silent in the UI.
                 */
                Log::error('FCM send threw; check config/fcm.php and the service account.', [
                    'push_token_id' => $token->id,
                    'notification' => $notification::class,
                    'message' => $exception->getMessage(),
                ]);

                // The fault is global, not per-token. Trying the next device
                // would produce one identical log line per registered device.
                return;
            }
        }
    }
}
