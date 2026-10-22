<?php

declare(strict_types=1);

namespace App\Notifications\Transfer;

/**
 * A pending transfer lapses in 24 hours.
 *
 * Sent to the RECIPIENT, because they are the only one who can act. The sender
 * gets nothing here: telling them their request is about to expire invites them
 * to chase someone, and there is nothing they can do from the app either way.
 *
 * `transfers:expire-stale` runs every fifteen minutes and flips anything past
 * its date; this is the one warning before that happens.
 */
final class TransferExpiring extends TransferNotification
{
    protected function title(): string
    {
        return (string) __('notifications.transfer.expiring.title');
    }

    protected function body(): string
    {
        return (string) __('notifications.transfer.expiring.body', [
            'amount' => $this->amount(),
            'name' => $this->senderName(),
        ]);
    }

    protected function type(): string
    {
        return 'transfer.expiring';
    }

    private function senderName(): string
    {
        return (string) ($this->transfer->user?->name ?: __('notifications.transfer.someone'));
    }
}
