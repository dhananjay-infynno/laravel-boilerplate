<?php

declare(strict_types=1);

namespace App\Channels;

use App\Models\Notification as NotificationModel;
use App\Models\User;
use Illuminate\Notifications\Channels\DatabaseChannel as BaseDatabaseChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * The `database` channel, rewritten for THIS repository's notifications table.
 *
 * ── Why the stock channel cannot be used here ───────────────────────────────
 *
 * Laravel's `DatabaseChannel` writes exactly six columns — `id`, `type`,
 * `data`, `read_at`, `notifiable_id`, `notifiable_type` — because that is what
 * `notifications:table` generates. This project's table is not that table. The
 * boilerplate added:
 *
 *     user_id      NOT NULL, FK to users
 *     sent_by      nullable, FK to users
 *     title        nullable
 *     description  nullable
 *
 * `user_id` has no default, so every single database notification died on
 * insert:
 *
 *     SQLSTATE[HY000]: General error: 1364 Field 'user_id' doesn't have a
 *     default value
 *
 * Six notifications used this channel — the four transfer ones plus
 * `ExportReady`, `DunningReminder`, `MandateRevoked` and `TrialEndingSoon` —
 * and not one of them could ever have been stored.
 *
 * ── It would not have worked even if the insert had succeeded ───────────────
 *
 * `NotificationService` reads the list with `where('user_id', Auth::id())`, and
 * `MarkNotificationsAsRead` marks by the same column. A row written by the
 * stock channel has `user_id` NULL, so it matches nothing: the in-app list
 * would have stayed empty and the bug would have looked like a frontend
 * problem. Which makes the crash the good outcome — it is at least visible.
 *
 * ── The mapping ─────────────────────────────────────────────────────────────
 *
 * A notification's payload may name any of the real columns; whatever is left
 * over becomes `data`. That means the notifications already in this repo work
 * unchanged: `ExportReady::toArray` returns `type`, `export_uuid`, `row_count`,
 * so `type` lands in its column and the other two in `data`, which is exactly
 * where the resource expects them.
 *
 * `notifiable` defaults to the recipient, matching Laravel, but a notification
 * can point it at the SUBJECT instead — the transfer ones aim it at the `Entry`
 * so a row knows what it is about, not merely who it reached.
 */
final class DatabaseChannel extends BaseDatabaseChannel
{
    /**
     * Payload keys that are columns rather than `data`.
     *
     * @var list<string>
     */
    private const COLUMNS = [
        'title',
        'description',
        'type',
        'sent_by',
        'notifiable_type',
        'notifiable_id',
    ];

    public function send($notifiable, Notification $notification): ?NotificationModel
    {
        /*
         * `user_id` is a NOT NULL foreign key to `users`, so a notifiable that
         * is not a user has nowhere to go. Anonymous notifiables and other
         * models are skipped rather than crashing a queued job — nothing in
         * this app sends one, and if something starts to, a warning in the log
         * beats a failing job with no explanation.
         */
        if (! $notifiable instanceof User) {
            Log::warning('Database notification skipped: notifiable is not a User.', [
                'notification' => $notification::class,
                'notifiable' => is_object($notifiable) ? $notifiable::class : gettype($notifiable),
            ]);

            return null;
        }

        /** @var array<string, mixed> $payload */
        $payload = $this->getData($notifiable, $notification);

        $columns = [];

        foreach (self::COLUMNS as $column) {
            if (array_key_exists($column, $payload)) {
                $columns[$column] = $payload[$column];
                unset($payload[$column]);
            }
        }

        return NotificationModel::query()->create([
            'id' => $notification->id,
            'user_id' => $notifiable->getKey(),
            'sent_by' => $columns['sent_by'] ?? null,
            'title' => $columns['title'] ?? null,
            'description' => $columns['description'] ?? null,

            /*
             * Falls back to the class name, which is what Laravel stores. Every
             * notification in this repo sets it to something a client can
             * switch on — `transfer.received`, `export_completed` — and that is
             * the better habit: a class name in a database column is a rename
             * away from breaking a client that has already shipped.
             */
            'type' => $columns['type'] ?? $notification::class,

            // Defaults to the recipient, as Laravel does. Notifications that
            // care about the subject override it.
            'notifiable_type' => $columns['notifiable_type'] ?? $notifiable::class,
            'notifiable_id' => $columns['notifiable_id'] ?? $notifiable->getKey(),

            // Whatever was not a column. Also the replacement bag for the
            // resource's `__($title, $data)` translation lookup.
            'data' => $payload,
            'read_at' => null,
        ]);
    }
}
