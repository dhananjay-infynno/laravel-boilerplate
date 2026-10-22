<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\AppSetting;
use App\Enums\EntryDirection;
use App\Enums\EntryStatus;
use App\Enums\EntryType;
use App\Exceptions\Domain\AccountInactiveException;
use App\Exceptions\Domain\ExternalTransfersDisabledException;
use App\Exceptions\Domain\InsufficientBalanceException;
use App\Exceptions\Domain\TransferNotPendingException;
use App\Models\Account;
use App\Models\Entry;
use App\Models\EntryBalance;
use App\Models\User;
use App\Notifications\Transfer\TransferAccepted;
use App\Notifications\Transfer\TransferDeclined;
use App\Notifications\Transfer\TransferReceived;
use App\Support\Money;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * User-to-user transfers — `docs/00-MASTER-PLAN.md` §4.7.
 *
 *      PENDING ──accept──▶ ACCEPTED     (the ONLY edge that moves money)
 *          ├────reject───▶ REJECTED
 *          ├────cancel───▶ CANCELLED    (sender only, while pending)
 *          └────expire───▶ EXPIRED      (no response in 7 days)
 *
 * A PENDING transfer does NOT touch the sender's balance. No escrow, no
 * phantom hold — the sender keeps full use of their money while the request
 * sits unanswered, which is what a user expects.
 *
 * The trade-off is that accept can legitimately fail with INSUFFICIENT_BALANCE
 * if the sender spent it meanwhile. The receiver sees that immediately — it is
 * the response to their own tap.
 *
 * ── Who gets notified, and why only these three ─────────────────────────────
 *
 *   create  -> the RECIPIENT.  Something needs their answer.
 *   accept  -> the SENDER.     Their money has actually left, for the first
 *                              time — a pending transfer touches no balance.
 *   reject  -> the SENDER.     They were expecting it to move and it did not.
 *
 * Cancel notifies NOBODY: the sender did it, and the recipient is being told
 * that something which was waiting on them no longer is. Expiry has its own
 * 24-hour warning to the recipient — see `transfers:notify-expiring`.
 *
 * Every `notify()` sits AFTER its transaction commits. A queued notification
 * picked up before the commit lands would read a row that does not exist yet.
 */
final readonly class ExternalTransferService
{
    private const EXPIRY_DAYS = 7;

    public function __construct(
        private UserSequenceService $sequences,
    ) {}

    /**
     * List transfers for one user.
     *
     * ── AN ACCEPTED TRANSFER IS TWO ROWS. Read this before touching it. ──────
     *
     * `accept()` writes a MIRROR entry into the receiver's book, because each
     * ledger needs its own row with its own `sr_no`. So after A sends to B:
     *
     *   original   user_id = A   direction = OUT   counterparty_user_id = B
     *   mirror     user_id = B   direction = IN    counterparty_user_id = A
     *
     * Filtering on user_id / counterparty_user_id alone therefore puts BOTH
     * sides in BOTH tabs, and both users see the transfer twice:
     *
     *   A's "Received"  matched the mirror  (counterparty_user_id = A)
     *   B's "Sent"      matched the mirror  (user_id = B)
     *
     * Which is what was reported: one transfer, four listings.
     *
     * ── The rule that actually holds ────────────────────────────────────────
     *
     * `direction` is the answer, not ownership. It is written per row and says
     * which way the money moved in THAT book:
     *
     *   sent      user_id = viewer AND direction = OUT
     *   received  user_id = viewer AND direction = IN
     *               OR  it is addressed to the viewer and no mirror exists yet
     *
     * That second clause is load-bearing. A PENDING request has moved no money,
     * so there is nothing in the receiver's book — the only row is the sender's,
     * and without this the receiver could never see a request to accept it. It
     * is scoped to `status <> ACCEPTED` precisely so it stops matching the
     * instant the mirror is created; otherwise the receiver would see both the
     * original and their own mirror. Rejected, cancelled and expired requests
     * never get a mirror, so they stay visible in the receiver's history here.
     *
     * Net result: exactly one listing per transfer per user, in one tab.
     *
     * `null` keeps the union for API consumers that genuinely want everything.
     *
     * @param  'sent'|'received'|null  $direction
     */
    public function paginate(int $userId, ?string $direction = null, int $perPage = 25): CursorPaginator
    {
        return Entry::query()
            ->where('type', EntryType::ExternalTransfer)
            /*
             * `account_number` IS REQUIRED in this column list.
             *
             * `Entry\Resource` reads it, and Laravel's
             * `preventAccessingMissingAttributes` turns a column omitted from a
             * partial eager load into a thrown MissingAttributeException — not a
             * null. Leaving it out crashed the external transfers list and any
             * transfer entry with:
             *
             *   The attribute [account_number] either does not exist or was not
             *   retrieved for model [App\Models\Account]
             *
             * If you add a field to Entry\Resource, add its column here too.
             */
            ->with([
                'fromAccount:id,uuid,name,account_number',
                'toAccount:id,uuid,name,account_number',
            ])
            ->when(
                $direction === 'received',
                fn ($q) => $q->where(fn ($w) => $w
                    // The mirror in this user's own book — an accepted transfer
                    // that landed in one of their accounts.
                    ->where(fn ($own) => $own
                        ->where('user_id', $userId)
                        ->where('direction', EntryDirection::In))
                    // Or a request addressed to them that has no mirror yet.
                    // `user_id != $userId` covers the case where both accounts
                    // belong to the same person.
                    ->orWhere(fn ($incoming) => $incoming
                        ->where('counterparty_user_id', $userId)
                        ->where('user_id', '!=', $userId)
                        ->where('status', '!=', EntryStatus::Accepted))),
                fn ($q) => $direction === 'sent'
                    // OUT only. Without it the receiver's mirror — which they
                    // own, and which is IN — showed up in their Sent tab.
                    ? $q->where('user_id', $userId)->where('direction', EntryDirection::Out)
                    : $q->where(fn ($w) => $w->where('user_id', $userId)->orWhere('counterparty_user_id', $userId)),
            )
            /*
             * Newest first, and PENDING is NOT hoisted to the top.
             *
             * Tempting, but `cursorPaginate` builds its cursor out of the order
             * columns; a raw CASE expression is not a column it can encode, and
             * page two comes back wrong or throws. The pending rows carry an
             * amber badge and the only action buttons on the screen, which is
             * enough to find them.
             */
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->cursorPaginate($perPage)
            ->withQueryString();
    }

    /** Create a PENDING request. Moves no money. */
    public function create(
        User $sender,
        string $fromAccountUuid,
        string $toAccountNumber,
        string $amount,
        string $entryDate,
        ?string $remarks = null,
        ?string $idempotencyKey = null,
    ): Entry {
        /*
         * The GLOBAL kill switch, checked before anything else.
         *
         * Money moving between users is the feature most likely to need
         * stopping in a hurry — abuse, a bug in balance handling, a gateway
         * incident — and the slowest to stop if it needs a release. An admin
         * with `settings.update` can turn it off in a click.
         *
         * First, deliberately: there is no point validating an account or
         * locking a row for a transfer that cannot proceed. Accepting and
         * pending transfers are untouched, so nobody's money is stranded
         * mid-flight by the switch.
         */
        if (! AppSetting::enabled(AppSetting::ExternalTransfersEnabled)) {
            /*
             * The same exception the per-account cases throw, with no argument
             * — it takes none by design. Its whole point is that every
             * transfer-lookup failure is indistinguishable, so somebody cannot
             * walk the account-number space by comparing responses. A distinct
             * "the feature is off" message here would be safe on its own, but
             * it would also be the one response that differs, and the client
             * already handles this error code.
             */
            throw new ExternalTransfersDisabledException;
        }

        $amount = Money::normalise($amount);

        /** @var Account|null $from */
        $from = Account::query()->ownedBy((int) $sender->id)->where('uuid', $fromAccountUuid)->first();

        if (! $from instanceof Account || $from->status !== AccountStatus::Active) {
            throw new AccountInactiveException($fromAccountUuid);
        }

        /** @var Account|null $target */
        $target = Account::query()
            ->with('user.settings')
            ->where('account_number', strtoupper(trim($toAccountNumber)))
            ->where('status', AccountStatus::Active)
            ->first();

        /*
         * ONE failure for every reason: unknown number, inactive, deleted,
         * transfers switched off, or the sender's own account.
         *
         * Any observable difference — status, message, even timing — lets
         * someone walk the account-number space and map real users.
         */
        if (! $target instanceof Account
            || $target->user_id === $sender->id
            || ! $this->acceptsTransfers($target)) {
            throw new ExternalTransfersDisabledException;
        }

        $transfer = DB::transaction(fn (): Entry => Entry::create([
            'user_id' => $sender->id,
            'sr_no' => $this->sequences->nextEntryNo((int) $sender->id),
            'entry_date' => $entryDate,
            'type' => EntryType::ExternalTransfer,
            'direction' => EntryDirection::Out,
            'from_account_id' => $from->id,
            'amount' => $amount,
            'currency_code' => $from->currency_code,
            'status' => EntryStatus::Pending,
            'remarks' => $remarks,
            'counterparty_user_id' => $target->user_id,
            'counterparty_account_id' => $target->id,
            'expires_at' => Carbon::now()->addDays(self::EXPIRY_DAYS),
            'idempotency_key' => $idempotencyKey,
        ]));

        /*
         * The recipient is told, and nobody else.
         *
         * Notified AFTER the transaction commits, not inside it: a queued
         * notification picked up by a worker before the commit lands would read
         * a row that does not exist yet. `ShouldQueue` plus a transaction is
         * the classic version of that race.
         */
        $target->user?->notify(new TransferReceived($transfer));

        return $transfer;
    }

    /**
     * The only edge that moves money.
     *
     * One transaction, both accounts locked in ascending id order, two entries
     * (one per book) and two balance snapshots.
     */
    public function accept(Entry $transfer, User $receiver, string $toAccountUuid): Entry
    {
        $this->assertPending($transfer);
        $this->assertReceiver($transfer, $receiver);

        /** @var Account|null $to */
        $to = Account::query()->ownedBy((int) $receiver->id)->where('uuid', $toAccountUuid)->first();

        if (! $to instanceof Account || $to->status !== AccountStatus::Active) {
            throw new AccountInactiveException($toAccountUuid);
        }

        $amount = Money::normalise((string) $transfer->amount);

        return DB::transaction(function () use ($transfer, $receiver, $to, $amount): Entry {
            $ids = [$transfer->from_account_id, $to->id];
            sort($ids);

            $accounts = Account::query()->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');

            $from = $accounts->get($transfer->from_account_id);
            $target = $accounts->get($to->id);

            /*
             * Re-read the transfer UNDER LOCK and re-check its status.
             *
             * Two taps on accept, or two devices, must not both succeed —
             * checking before acquiring the lock would let both through and
             * move the money twice.
             */
            /** @var Entry|null $fresh */
            $fresh = Entry::query()->whereKey($transfer->id)->lockForUpdate()->first();

            if (! $fresh instanceof Entry || $fresh->status !== EntryStatus::Pending) {
                throw new TransferNotPendingException((string) ($fresh?->status->value ?? 'unknown'));
            }

            // Debit the sender.
            $senderOpening = Money::normalise((string) $from->current_balance);
            $senderClosing = Money::sub($senderOpening, $amount);

            if (Money::isNegative($senderClosing) && ! $from->allow_overdraft) {
                // The sender spent it while this sat pending. Both parties are
                // notified — the sender needs to know as much as the receiver.
                throw new InsufficientBalanceException((string) $from->uuid, $amount, $senderOpening);
            }

            $from->update(['current_balance' => $senderClosing]);

            $fresh->update([
                'status' => EntryStatus::Accepted,
                'responded_at' => Carbon::now(),
            ]);

            EntryBalance::create([
                'sr_no' => $this->sequences->nextBalanceNo((int) $fresh->user_id),
                'user_id' => $fresh->user_id,
                'account_id' => $from->id,
                'entry_id' => $fresh->id,
                'entry_date' => $fresh->entry_date,
                'direction' => EntryDirection::Out,
                'amount' => $amount,
                'opening_balance' => $senderOpening,
                'closing_balance' => $senderClosing,
            ]);

            // The mirror entry. The receiver's ledger needs its OWN row with
            // its own sr_no — a shared entry would break both books' numbering.
            $mirror = Entry::create([
                'user_id' => $receiver->id,
                'sr_no' => $this->sequences->nextEntryNo((int) $receiver->id),
                'entry_date' => $fresh->entry_date,
                'type' => EntryType::ExternalTransfer,
                'direction' => EntryDirection::In,
                'to_account_id' => $target->id,
                'amount' => $amount,
                'currency_code' => $target->currency_code,
                'status' => EntryStatus::Accepted,
                'remarks' => $fresh->remarks,
                'counterparty_user_id' => $fresh->user_id,
                'counterparty_account_id' => $fresh->from_account_id,
                'linked_entry_id' => $fresh->id,
                'responded_at' => Carbon::now(),
            ]);

            $fresh->update(['linked_entry_id' => $mirror->id]);

            $receiverOpening = Money::normalise((string) $target->current_balance);
            $receiverClosing = Money::add($receiverOpening, $amount);

            $target->update(['current_balance' => $receiverClosing]);

            EntryBalance::create([
                'sr_no' => $this->sequences->nextBalanceNo((int) $receiver->id),
                'user_id' => $receiver->id,
                'account_id' => $target->id,
                'entry_id' => $mirror->id,
                'entry_date' => $mirror->entry_date,
                'direction' => EntryDirection::In,
                'amount' => $amount,
                'opening_balance' => $receiverOpening,
                'closing_balance' => $receiverClosing,
            ]);

            return $fresh->refresh();
        });

        /*
         * The SENDER is told, because this is the moment their money actually
         * left — a pending transfer touches no balance. The receiver just
         * pressed the button and is looking at the result, so notifying them
         * would be telling someone what they have this second done.
         */
        $transfer->user?->notify(new TransferAccepted($transfer->refresh()));

        return $transfer->refresh();
    }

    public function reject(Entry $transfer, User $receiver, ?string $reason = null): Entry
    {
        $this->assertPending($transfer);
        $this->assertReceiver($transfer, $receiver);

        $transfer->update([
            'status' => EntryStatus::Rejected,
            'responded_at' => Carbon::now(),
            'remarks' => $reason !== null
                ? trim(($transfer->remarks ?? '').' — '.$reason)
                : $transfer->remarks,
        ]);

        /*
         * The SENDER is told. They were expecting money to move and it did not,
         * which is the whole point of the notification — the receiver just
         * pressed Decline and needs no reminder of it.
         */
        $transfer->user?->notify(new TransferDeclined($transfer->refresh()));

        return $transfer;
    }

    public function cancel(Entry $transfer, User $sender): Entry
    {
        $this->assertPending($transfer);

        if ($transfer->user_id !== $sender->id) {
            throw new TransferNotPendingException((string) $transfer->status->value);
        }

        $transfer->update([
            'status' => EntryStatus::Cancelled,
            'responded_at' => Carbon::now(),
        ]);

        return $transfer;
    }

    /**
     * Swept every 15 minutes.
     *
     * Without it a request sits PENDING forever, the sender never learns their
     * money was not committed, and ledger invariant 6 fails.
     */
    public function expireStale(): int
    {
        return Entry::query()
            ->where('type', EntryType::ExternalTransfer)
            ->where('status', EntryStatus::Pending)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', Carbon::now())
            ->update([
                'status' => EntryStatus::Expired,
                'responded_at' => Carbon::now(),
            ]);
    }

    public function pendingCountFor(int $userId): int
    {
        return Entry::query()
            ->where('type', EntryType::ExternalTransfer)
            ->where('status', EntryStatus::Pending)
            ->where('counterparty_user_id', $userId)
            ->count();
    }

    private function acceptsTransfers(Account $account): bool
    {
        return (bool) ($account->user?->settings?->allow_external_transfers ?? true);
    }

    private function assertPending(Entry $transfer): void
    {
        if ($transfer->type !== EntryType::ExternalTransfer || $transfer->status !== EntryStatus::Pending) {
            throw new TransferNotPendingException((string) $transfer->status->value);
        }
    }

    private function assertReceiver(Entry $transfer, User $receiver): void
    {
        if ($transfer->counterparty_user_id !== $receiver->id) {
            // 404-shaped rather than 403: confirming the transfer exists would
            // leak that money was sent to a given account.
            throw new TransferNotPendingException((string) $transfer->status->value);
        }
    }
}
