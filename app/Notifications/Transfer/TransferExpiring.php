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
        return 'Transfer expires tomorrow';
    }

    protected function body(): string
    {
        return sprintf(
            '%s from %s is still waiting on you. It lapses in 24 hours if nobody answers.',
            $this->amount(),
            $this->senderName(),
        );
    }

    protected function type(): string
    {
        return 'transfer.expiring';
    }

    private function senderName(): string
    {
        return (string) ($this->transfer->user?->name ?: 'someone');
    }
}
