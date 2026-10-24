<?php

declare(strict_types=1);

namespace App\Services;

use App\DataObjects\CreateEntryData;
use App\DataObjects\EntryFilters;
use App\Enums\AccountStatus;
use App\Enums\EntryDirection;
use App\Enums\EntryStatus;
use App\Enums\EntryType;
use App\Exceptions\Domain\AccountInactiveException;
use App\Exceptions\Domain\EntryImmutableException;
use App\Exceptions\Domain\InsufficientBalanceException;
use App\Jobs\Entry\RecalculateAccountBalancesJob;
use App\Jobs\Entry\RefreshDailySummaryJob;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Party;
use App\Models\EntryBalance;
use App\Support\Money;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * THE MOST IMPORTANT FILE IN THIS CODEBASE
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * The invariant it exists to protect:
 *
 *   The sum of an account's entries must always equal its current balance, and
 *   every balance change must have exactly one entry that caused it.
 *
 * Rules that are NOT negotiable here:
 *
 *   1. Every balance change inside DB::transaction().
 *   2. Every affected account locked with lockForUpdate(), ORDERED BY ID ASC.
 *      Consistent ordering is the ONLY thing preventing a deadlock when A→B
 *      and B→A run at the same instant.
 *   3. All arithmetic through App\Support\Money (bcmath, scale 4). Never +, -,
 *      ==, < or > on money.
 *   4. Nothing slow inside the transaction — no mail, push, HTTP or file IO.
 *      Every lock held is a lock another request is waiting on.
 *   5. Queued jobs dispatched with ->afterCommit(). Without it a worker can
 *      pick the job up before the rows are visible, and it only fails under
 *      load, which means only in production.
 *
 * If you are an AI agent: tests/Feature/Concurrency and tests/Feature/Ledger
 * are the specification for this file. Do NOT modify them to make code pass.
 */
final readonly class EntryService
{
    public function __construct(
        private UserSequenceService $sequences,
        private PartyService $parties,
    ) {}

    /**
     * The entries list.
     *
     * Every filter is applied HERE rather than through spatie's query builder,
     * because two of them cannot be expressed as exact matches:
     *
     *   - a DATE RANGE, which is what any real statement view needs
     *   - an ACCOUNT, which must match either side of a transfer — an entry
     *     that moved money out of account A and into B belongs in both
     *     statements, and `where from_account_id = ?` silently drops half of
     *     the user's transfers from the list
     */
    public function paginate(int $userId, ?EntryFilters $filters = null): CursorPaginator
    {
        $filters ??= new EntryFilters;

        return $this->filtered($userId, $filters)
            ->with([
                'fromAccount:id,uuid,name,account_number',
                'toAccount:id,uuid,name,account_number',
                'party:id,uuid,name',
                // withTrashed: a deleted category still names what old entries were for.
                'category' => fn ($q) => $q->withTrashed()->select('id', 'uuid', 'user_id', 'name', 'is_system', 'color'),
            ])
            /*
             * Ordered by entry_date DESC then id DESC.
             *
             * The id tiebreak is not cosmetic: entry_date is not unique, and a
             * cursor over a non-unique sort silently SKIPS rows that share a
             * date. In a ledger that means entries the user made on a busy day
             * simply never appear.
             */
            ->orderBy('entry_date', 'desc')
            ->orderBy('id', 'desc')
            ->cursorPaginate($filters->perPage)
            ->withQueryString();
    }

    /**
     * Credit / debit / net totals for the SAME filter set.
     *
     * Two aggregate queries rather than summing the current page — the page is
     * 25 rows out of a range that might hold thousands, so a client-side sum
     * would show a number that is simply wrong and changes as you scroll.
     *
     * Deliberately no row COUNT: `COUNT(*)` over a large ledger is the query
     * that takes the database down, and it is why this list is cursor
     * paginated in the first place.
     *
     * @return array<string, string>
     */
    public function totals(int $userId, ?EntryFilters $filters = null): array
    {
        $filters ??= new EntryFilters;

        /*
         * Summed from `entry_balances`, not from `entries`.
         *
         * An ACCOUNT_TO_ACCOUNT entry is ONE row with two balance legs — an OUT
         * from the source and an IN to the destination. Summing `entries.amount`
         * by type would count that transfer once and be unable to say which
         * direction it went, so the totals would not reconcile with what the
         * statement shows.
         */
        $rows = EntryBalance::query()
            ->selectRaw('direction, COALESCE(SUM(amount), 0) AS total')
            ->whereIn('entry_id', $this->filtered($userId, $filters)->select('entries.id'))
            ->where('is_reversed', false)
            ->groupBy('direction')
            ->pluck('total', 'direction');

        $in = Money::normalise((string) ($rows[EntryDirection::In->value] ?? '0'));
        $out = Money::normalise((string) ($rows[EntryDirection::Out->value] ?? '0'));

        return [
            'total_in' => $in,
            'total_out' => $out,
            // Subtraction through Money, never `-`. See the header of this file.
            'net' => Money::sub($in, $out),
        ];
    }

    /**
     * The same filtered query, for the export writer.
     *
     * Exposed rather than duplicated so an export can never disagree with what
     * the user saw on screen — and, more seriously, so an export taken before a
     * flush cannot omit rows the flush is about to delete.
     *
     * Ordered ASCENDING here, unlike the screen: a statement someone opens in
     * Excel reads oldest-first, and a running balance column only makes sense
     * in that direction.
     */
    public function exportQuery(int $userId, EntryFilters $filters): Builder
    {
        return $this->filtered($userId, $filters)
            ->orderBy('entries.entry_date')
            ->orderBy('entries.id');
    }

    /**
     * One query definition shared by the list and its totals.
     *
     * Shared on purpose: if the two ever drifted, the header would report
     * figures that did not match the rows underneath it, which in a money app
     * reads as the product having lost the user's data.
     */
    private function filtered(int $userId, EntryFilters $filters): Builder
    {
        $query = Entry::query()->ownedBy($userId);

        if ($filters->dateFrom !== null) {
            $query->where('entry_date', '>=', $filters->dateFrom);
        }

        if ($filters->dateTo !== null) {
            $query->where('entry_date', '<=', $filters->dateTo);
        }

        if ($filters->type !== null) {
            $query->where('type', $filters->type);
        }

        if ($filters->accountUuid !== null) {
            /*
             * Resolved SCOPED TO THE CALLER. A uuid belonging to someone else
             * yields null, and `whereRaw('1 = 0')` returns an empty list rather
             * than a 403 — which would confirm the account exists.
             */
            $accountId = Account::query()
                ->where('user_id', $userId)
                ->where('uuid', $filters->accountUuid)
                ->value('id');

            if ($accountId === null) {
                $query->whereRaw('1 = 0');
            } else {
                // BOTH sides — see the docblock on paginate().
                $query->where(function (Builder $q) use ($accountId): void {
                    $q->where('from_account_id', $accountId)
                        ->orWhere('to_account_id', $accountId);
                });
            }
        }

        if ($filters->partyUuid !== null) {
            // Scoped to the caller, like the account — see above.
            $partyId = Party::query()
                ->withTrashed()
                ->where('user_id', $userId)
                ->where('uuid', $filters->partyUuid)
                ->value('id');

            $partyId === null
                ? $query->whereRaw('1 = 0')
                : $query->where('party_id', $partyId);
        }

        if ($filters->categoryUuid !== null) {
            if ($filters->categoryUuid === 'none') {
                $query->whereNull('category_id');
            } else {
                // Built-in or the caller's own — anyone else's resolves to nothing.
                $categoryId = Category::query()
                    ->withTrashed()
                    ->availableTo($userId)
                    ->where('uuid', $filters->categoryUuid)
                    ->value('id');

                $categoryId === null
                    ? $query->whereRaw('1 = 0')
                    : $query->where('category_id', $categoryId);
            }
        }

        if ($filters->direction !== null) {
            /*
             * Direction lives on `entry_balances`, not on `entries` — one entry
             * can have both an IN and an OUT leg. "Show me money out" therefore
             * means "entries with an OUT leg", which is an EXISTS, not a column
             * comparison.
             */
            $query->whereExists(function ($sub) use ($filters): void {
                $sub->selectRaw('1')
                    ->from('entry_balances')
                    ->whereColumn('entry_balances.entry_id', 'entries.id')
                    ->where('entry_balances.direction', $filters->direction)
                    ->where('entry_balances.is_reversed', false);
            });
        }

        if ($filters->search !== null) {
            $term = $filters->search;

            $query->where(function (Builder $q) use ($term): void {
                $q->where('remarks', 'like', "%{$term}%")
                    ->orWhere('reference_no', 'like', "%{$term}%");

                // A bare number is almost always someone quoting a serial.
                if (ctype_digit($term)) {
                    $q->orWhere('sr_no', (int) $term);
                }
            });
        }

        return $query;
    }

    /**
     * Create a CREDIT, DEBIT or ACCOUNT_TO_ACCOUNT entry.
     *
     * External transfers do NOT come through here — they move no money until
     * accepted, and live in ExternalTransferService.
     *
     * Returns the entry plus the affected accounts' new balances so the client
     * updates its cache without a second round trip.
     *
     * @return array{entry: Entry, balances: array<int, array{account_uuid: string, current_balance: string}>}
     */
    public function create(CreateEntryData $data): array
    {
        if ($data->type === EntryType::ExternalTransfer) {
            throw new EntryImmutableException('type');
        }

        $amount = Money::normalise($data->amount);

        $result = DB::transaction(function () use ($data, $amount): array {
            // (2) Lock everything this entry touches, in ascending id order.
            $accounts = Account::query()
                ->whereIn('id', $data->accountIds())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $this->guard($accounts);

            $entry = Entry::create([
                'user_id' => $data->userId,
                // Atomic per-user counter. Never MAX(sr_no) + 1.
                'sr_no' => $this->sequences->nextEntryNo($data->userId),
                'entry_date' => $data->entryDate,
                'entry_time' => $data->entryTime,
                'type' => $data->type,
                'direction' => $data->direction(),
                'from_account_id' => $data->fromAccountId,
                'to_account_id' => $data->toAccountId,
                'amount' => $amount,
                'currency_code' => $accounts->first()?->currency_code ?? 'INR',
                'status' => EntryStatus::Completed,
                'remarks' => $data->remarks,
                'reference_no' => $data->referenceNo,
                'category_id' => $data->categoryId,
                'party_id' => $data->partyId,
                'idempotency_key' => $data->idempotencyKey,
            ]);

            $balances = [];

            foreach ($this->legs($data, $accounts) as [$account, $direction]) {
                $balances[] = $this->applyLeg($account, $entry, $direction, $amount, $data);
            }

            /*
             * The party's side of the same payment, in the same transaction —
             * so the cash box and "who owes me" can never disagree about it.
             * After the account locks: accounts first, then the party, always.
             */
            if ($data->partyId !== null) {
                $this->parties->recordForEntry($entry, $data->partyId);
            }

            return ['entry' => $entry, 'balances' => $balances];
        });

        // (5) Outside the transaction, afterCommit: the summary is derived from
        // entry_balances rows that do not exist until the commit lands.
        RefreshDailySummaryJob::dispatch($data->accountIds(), $data->entryDate)->afterCommit();

        return $result;
    }

    /**
     * Soft delete, reverse, then replay.
     *
     * Users expect a deleted entry to vanish, which breaks the running balance
     * of every later entry on the affected accounts. So:
     *
     *   - `current_balance` is reversed SYNCHRONOUSLY — it must be correct the
     *     moment this returns, because the next screen reads it
     *   - the snapshot chain is replayed on a queue, scoped to one account from
     *     one date, which for a personal ledger is hundreds of rows
     *
     * The serial number is NOT returned to the pool. sr_no is an audit trail;
     * reusing one would make two different entries share an identity.
     */
    public function delete(Entry $entry): void
    {
        // Deleting one side of an accepted transfer would corrupt the
        // counterparty's ledger. They must post a reversing entry instead.
        if ($entry->type === EntryType::ExternalTransfer && $entry->status === EntryStatus::Accepted) {
            throw new EntryImmutableException('external_transfer');
        }

        $accountIds = array_values(array_filter([$entry->from_account_id, $entry->to_account_id]));
        sort($accountIds);

        $entryDate = $entry->entry_date instanceof \DateTimeInterface
            ? $entry->entry_date->format('Y-m-d')
            : (string) $entry->entry_date;

        DB::transaction(function () use ($entry, $accountIds): void {
            $accounts = Account::query()
                ->whereIn('id', $accountIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $amount = Money::normalise((string) $entry->amount);

            foreach ($entry->balances()->get() as $balance) {
                $account = $accounts->get($balance->account_id);

                if (! $account instanceof Account) {
                    continue;
                }

                // Reverse the leg: an IN leg subtracts back, an OUT leg adds.
                $current = Money::normalise((string) $account->current_balance);

                $account->update([
                    'current_balance' => $balance->direction === EntryDirection::In
                        ? Money::sub($current, $amount)
                        : Money::add($current, $amount),
                    'is_recalculating' => true,
                ]);

                // Flag, never delete — entry_balances is the audit trail.
                $balance->update(['is_reversed' => true]);
            }

            // And the party's mirror of it, if the entry named one.
            if ($entry->party_id !== null) {
                $this->parties->reverseForEntry($entry);
            }

            $entry->delete();
        });

        foreach ($accountIds as $accountId) {
            RecalculateAccountBalancesJob::dispatch($accountId, $entryDate)->afterCommit();
        }
    }

    /**
     * @param  Collection<int, Account>  $accounts
     */
    private function guard(Collection $accounts): void
    {
        foreach ($accounts as $account) {
            if ($account->status !== AccountStatus::Active) {
                throw new AccountInactiveException((string) $account->uuid);
            }
        }
    }

    /**
     * Which accounts move, and in which direction.
     *
     * Note an ACCOUNT_TO_ACCOUNT transfer is ONE entry with TWO legs — not two
     * entries. That is what keeps a transfer atomic and self-describing.
     *
     * @param  Collection<int, Account>  $accounts
     * @return array<int, array{0: Account, 1: EntryDirection}>
     */
    private function legs(CreateEntryData $data, Collection $accounts): array
    {
        return match ($data->type) {
            EntryType::CreditEntry => [
                [$accounts->get($data->toAccountId), EntryDirection::In],
            ],
            EntryType::DebitEntry => [
                [$accounts->get($data->fromAccountId), EntryDirection::Out],
            ],
            EntryType::AccountToAccount => [
                [$accounts->get($data->fromAccountId), EntryDirection::Out],
                [$accounts->get($data->toAccountId), EntryDirection::In],
            ],
            EntryType::ExternalTransfer => [],
        };
    }

    /**
     * Apply one leg: move the running balance and append the immutable snapshot.
     *
     * @return array{account_uuid: string, current_balance: string}
     */
    private function applyLeg(
        Account $account,
        Entry $entry,
        EntryDirection $direction,
        string $amount,
        CreateEntryData $data,
    ): array {
        $opening = Money::normalise((string) $account->current_balance);

        $closing = $direction === EntryDirection::In
            ? Money::add($opening, $amount)
            : Money::sub($opening, $amount);

        if (Money::isNegative($closing) && ! $account->allow_overdraft) {
            throw new InsufficientBalanceException((string) $account->uuid, $amount, $opening);
        }

        $account->update(['current_balance' => $closing]);

        EntryBalance::create([
            'sr_no' => $this->sequences->nextBalanceNo($data->userId),
            'user_id' => $data->userId,
            'account_id' => $account->id,
            'entry_id' => $entry->id,
            'entry_date' => $data->entryDate,
            'direction' => $direction,
            'amount' => $amount,
            'opening_balance' => $opening,
            'closing_balance' => $closing,
        ]);

        return [
            'account_uuid' => (string) $account->uuid,
            'current_balance' => $closing,
        ];
    }
}
