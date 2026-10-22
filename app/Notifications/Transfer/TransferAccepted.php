<?php

declare(strict_types=1);

namespace App\Notifications\Transfer;

/**
 * Your transfer was accepted — and this is the moment the money actually left.
 *
 * Sent to the SENDER. Until acceptance a pending transfer touches no balance,
 * so this is the first point at which their account is lighter, which makes it
 * the notification they will check against their own figures.
 */
final class TransferAccepted extends TransferNotification
{
    protected function title(): string
    {
        return (string) __('notifications.transfer.accepted.title');
    }

    protected function body(): string
    {
        return (string) __('notifications.transfer.accepted.body', [
            'name' => $this->recipientName(),
            'amount' => $this->amount(),
        ]);
    }

    protected function type(): string
    {
        return 'transfer.accepted';
    }

    /*
     * The RECIPIENT accepted, and the recipient is `counterparty_user_id`. This
     * notification goes to the sender, so the actor is the other party — the
     * reverse of `TransferReceived`.
     */
    protected function actorId(): ?int
    {
        return $this->transfer->counterparty_user_id;
    }

    /** On the sender's row, the counterparty is the recipient. */
    private function recipientName(): string
    {
        return (string) ($this->transfer->counterpartyUser?->name ?: __('notifications.transfer.the_recipient'));
    }
}
