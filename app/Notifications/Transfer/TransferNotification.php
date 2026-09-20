<?php

declare(strict_types=1);

namespace App\Notifications\Transfer;

use App\Models\Entry;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * The shared shape for every external-transfer notification.
 *
 * ── Four events push, and only four ─────────────────────────────────────────
 *
 *   Received   somebody needs to accept or decline it
 *   Accepted   money has actually moved out of the sender's account
 *   Declined   it has not, and the sender was expecting it to
 *   Expiring   24 hours left before it lapses unanswered
 *
 * Cancelled and Expired deliberately do NOT push. Both mean the transfer has
 * stopped needing anyone, and a notification about something that no longer
 * requires you is how people learn to swipe the app's notifications away
 * without reading them — at which point the four above stop working too.
 *
 * ── The amount is a STRING, all the way to the notification text ────────────
 *
 * `Money::format` never sees a float. A notification saying ₹1,234.0999999 is
 * a support ticket, and on a money app it is one that makes people doubt the
 * ledger itself.
 *
 * ── `data` is what the tap uses ─────────────────────────────────────────────
 *
 * `route` is a path both clients understand, so tapping the notification opens
 * the transfer rather than the app's front door. Every value is a string
 * because FCM rejects the whole message otherwise — see FcmClient.
 */
abstract class TransferNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(protected readonly Entry $transfer)
    {
        // `mail` is the slow queue and these are not emails; `default` keeps
        // them behind billing but ahead of nothing else.
        $this->onQueue('default');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        /*
         * `database` ALWAYS, `fcm` only when configured.
         *
         * The in-app list is the record — it works with notifications denied,
         * on a browser with no service worker, and after the OS has cleared the
         * tray. Push is the nudge on top of it, never the only copy.
         */
        return config('fcm.enabled')
            ? ['database', 'fcm']
            : ['database'];
    }

    /** @return array{title: string, body: string, data: array<string, string>} */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => $this->body(),
            'data' => [
                'type' => $this->type(),
                'transfer_uuid' => (string) $this->transfer->uuid,
                'route' => '/external-transfers',
            ],
        ];
    }

    /**
     * The in-app row.
     *
     * `title`, `description`, `type`, `sent_by` and `notifiable_*` are real
     * COLUMNS on this project's `notifications` table — not the six-column one
     * `notifications:table` generates. `App\Channels\DatabaseChannel` maps them;
     * anything else here would end up in `data`.
     *
     * `notifiable` points at the Entry rather than the recipient, so the row
     * records what it is about and not merely who it reached. `user_id` is the
     * recipient, and the channel sets it from the notifiable.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'description' => $this->body(),
            'type' => $this->type(),
            'sent_by' => $this->actorId(),
            'notifiable_type' => Entry::class,
            'notifiable_id' => $this->transfer->id,
            'transfer_uuid' => (string) $this->transfer->uuid,
        ];
    }

    /**
     * Who caused this, if it was a person.
     *
     * Null by default: `TransferExpiring` is fired by a scheduled command, and
     * attributing a clock to a user would put a name on the notification that
     * nobody chose to send.
     */
    protected function actorId(): ?int
    {
        return null;
    }

    /** Formatted for display. Never parsed, never arithmetic. */
    protected function amount(): string
    {
        return Money::format((string) $this->transfer->amount);
    }

    abstract protected function title(): string;

    abstract protected function body(): string;

    abstract protected function type(): string;
}
