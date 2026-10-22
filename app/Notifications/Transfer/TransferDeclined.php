<?php

declare(strict_types=1);

namespace App\Notifications\Transfer;

/**
 * Your transfer was declined.
 *
 * Sent to the SENDER, and the second sentence is the point of it: a decline
 * moves no money, so their balance is unchanged. Someone who assumes a declined
 * transfer left and came back will go looking for two entries that do not
 * exist.
 */
final class TransferDeclined extends TransferNotification
{
    protected function title(): string
    {
        return (string) __('notifications.transfer.declined.title');
    }

    protected function body(): string
    {
        return (string) __('notifications.transfer.declined.body', [
            'name' => $this->recipientName(),
            'amount' => $this->amount(),
        ]);
    }

    protected function type(): string
    {
        return 'transfer.declined';
    }

    /** The recipient declined; this goes to the sender. See TransferAccepted. */
    protected function actorId(): ?int
    {
        return $this->transfer->counterparty_user_id;
    }

    private function recipientName(): string
    {
        return (string) ($this->transfer->counterpartyUser?->name ?: __('notifications.transfer.the_recipient'));
    }
}
