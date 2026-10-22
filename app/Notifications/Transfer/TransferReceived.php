<?php

declare(strict_types=1);

namespace App\Notifications\Transfer;

/**
 * Somebody sent you money and it is waiting on your answer.
 *
 * The one notification in this set that asks for an action, so it is the one
 * that most needs to arrive. The body says explicitly that nothing has moved —
 * a recipient who assumes the money is already in their account will not open
 * the app, and the request expires in seven days.
 */
final class TransferReceived extends TransferNotification
{
    protected function title(): string
    {
        return (string) __('notifications.transfer.received.title');
    }

    protected function body(): string
    {
        return (string) __('notifications.transfer.received.body', [
            'name' => $this->senderName(),
            'amount' => $this->amount(),
        ]);
    }

    protected function type(): string
    {
        return 'transfer.received';
    }

    /** The sender — see `senderName()` on which column that is. */
    protected function actorId(): ?int
    {
        return $this->transfer->user_id;
    }

    /**
     * The SENDER's name, from the row's owner.
     *
     * `user_id` on a pending transfer is the sender; `counterparty_user_id` is
     * the recipient — the person being notified. Getting these the wrong way
     * round tells someone they are sending money to themselves.
     */
    private function senderName(): string
    {
        return (string) ($this->transfer->user?->name ?: __('notifications.transfer.someone'));
    }
}
