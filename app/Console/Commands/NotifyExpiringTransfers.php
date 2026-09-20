<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\EntryStatus;
use App\Enums\EntryType;
use App\Models\Entry;
use App\Notifications\Transfer\TransferExpiring;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Warns a recipient that a pending transfer lapses in 24 hours.
 *
 * Scheduled hourly. Pairs with `transfers:expire-stale`, which does the
 * expiring itself every fifteen minutes — this is the one warning before it.
 *
 * ── The window, and why the marker is also needed ───────────────────────────
 *
 * "Expires within 24 hours" would match the same transfer on all 24 runs and
 * send 24 notifications. So the window is one hour wide — between 23 and 24
 * hours out — and a transfer crosses it exactly once.
 *
 * Exactly once, assuming every run happens on time. A missed run (deploy,
 * restarted worker) lets one slip through unwarned; an overlapping run sends it
 * twice. `expiry_warned_at` makes the second impossible, which is the one that
 * matters: telling someone about their money twice makes them go looking for a
 * transfer that does not exist.
 */
final class NotifyExpiringTransfers extends Command
{
    protected $signature = 'transfers:notify-expiring';

    protected $description = 'Warn recipients about external transfers expiring within 24 hours';

    public function handle(): int
    {
        $now = Carbon::now();

        $transfers = Entry::query()
            ->with(['user', 'counterpartyUser'])
            ->where('type', EntryType::ExternalTransfer)
            ->where('status', EntryStatus::Pending)
            ->whereNull('expiry_warned_at')
            ->whereNotNull('expires_at')
            ->whereNotNull('counterparty_user_id')
            /*
             * The one-hour band. The near edge is 23 hours rather than now, so
             * a transfer about to lapse is left alone — a warning that arrives
             * after the thing has already expired is worse than none.
             */
            ->whereBetween('expires_at', [
                $now->copy()->addHours(23),
                $now->copy()->addHours(24),
            ])
            ->get();

        if ($transfers->isEmpty()) {
            $this->info('No transfers entering their final day.');

            return self::SUCCESS;
        }

        foreach ($transfers as $transfer) {
            /*
             * Marked BEFORE notifying, deliberately.
             *
             * If the notify throws — queue outage, dead connection — the worst
             * case is a warning nobody receives, rather than one they receive
             * on every run for the next day. On a money app, silence is the
             * cheaper failure.
             *
             * `saveQuietly` because this is bookkeeping about a notification,
             * not a change to the entry; it must not fire model events that
             * anything downstream might treat as a ledger edit.
             */
            $transfer->forceFill(['expiry_warned_at' => $now])->saveQuietly();

            $transfer->counterpartyUser?->notify(new TransferExpiring($transfer));
        }

        $this->info("Warned {$transfers->count()} recipient(s).");

        return self::SUCCESS;
    }
}
