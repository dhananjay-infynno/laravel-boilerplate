<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EntryType;
use App\Enums\PartyTransactionDirection;
use App\Enums\PartyType;
use App\Exceptions\Domain\PartyHasBalanceException;
use App\Models\Entry;
use App\Models\Party;
use App\Models\PartyTransaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The party ledger — "who owes me". See the `party_transactions` migration for
 * the model.
 *
 * Same rules as EntryService, on a smaller ledger:
 *
 *   1. Every balance change inside DB::transaction(), with the party row locked
 *      (`lockForUpdate`). Two devices recording against one party at the same
 *      instant must not both read the old balance.
 *   2. Lock order: ACCOUNTS FIRST, then the party. EntryService locks accounts
 *      and then calls in here; nothing in this file locks an account. Keep it
 *      that way, or an entry and a party write can deadlock each other.
 *   3. All arithmetic through App\Support\Money.
 *
 * Sign convention, everywhere: positive = they owe the user ("you will get"),
 * negative = the user owes them ("you will give").
 */
final readonly class PartyService
{
    /**
     * @param  array{search?: ?string, type?: ?string, balance?: ?string}  $filters
     */
    public function paginate(int $userId, array $filters = [], int $perPage = 50): CursorPaginator
    {
        $query = Party::query()->ownedBy($userId);

        if (($filters['search'] ?? null) !== null && $filters['search'] !== '') {
            $query->search((string) $filters['search']);
        }

        if (($type = PartyType::tryFrom((string) ($filters['type'] ?? ''))) !== null) {
            $query->where('type', $type);
        }

        match ($filters['balance'] ?? null) {
            'receivable' => $query->where('current_balance', '>', 0),
            'payable' => $query->where('current_balance', '<', 0),
            'settled' => $query->where('current_balance', '=', 0),
            default => null,
        };

        return $query
            ->orderBy('name')
            // name is not unique; the id tiebreak keeps the cursor from
            // skipping two customers both called "Ramesh".
            ->orderBy('id')
            ->cursorPaginate(min(100, max(1, $perPage)))
            ->withQueryString();
    }

    /**
     * "You will get ₹X · You will give ₹Y", across every party.
     *
     * Summed with bcmath, per currency — a user with a USD party and an INR
     * party has two totals, not one meaningless sum.
     *
     * @return array<string, mixed>
     */
    public function totals(int $userId): array
    {
        $rows = Party::query()
            ->ownedBy($userId)
            ->get(['currency_code', 'current_balance']);

        $byCurrency = [];

        foreach ($rows as $row) {
            $code = (string) $row->currency_code;
            $balance = Money::normalise((string) $row->current_balance);
            $byCurrency[$code] ??= ['currency_code' => $code, 'receivable' => '0.0000', 'payable' => '0.0000'];

            if (Money::isPositive($balance)) {
                $byCurrency[$code]['receivable'] = Money::add($byCurrency[$code]['receivable'], $balance);
            } elseif (Money::isNegative($balance)) {
                $byCurrency[$code]['payable'] = Money::add($byCurrency[$code]['payable'], Money::abs($balance));
            }
        }

        $user = User::query()->find($userId, ['id', 'currency_code']);
        $primary = (string) ($user->currency_code ?? 'INR');
        $main = $byCurrency[$primary] ?? ['currency_code' => $primary, 'receivable' => '0.0000', 'payable' => '0.0000'];

        return [
            // The user's own currency up front, for the headline.
            'total_receivable' => $main['receivable'],
            'total_payable' => $main['payable'],
            'currency_code' => $primary,
            'party_count' => $rows->count(),
            'by_currency' => array_values($byCurrency),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(int $userId, array $input): Party
    {
        $opening = Money::normalise((string) ($input['opening_balance'] ?? '0'));

        $currency = strtoupper((string) ($input['currency_code'] ?? ''));

        if ($currency === '') {
            $currency = (string) (User::query()->whereKey($userId)->value('currency_code') ?? 'INR');
        }

        return Party::create([
            'user_id' => $userId,
            'name' => trim((string) $input['name']),
            'phone' => $input['phone'] ?? null,
            'email' => $input['email'] ?? null,
            'type' => $input['type'] ?? PartyType::Customer->value,
            'currency_code' => $currency,
            'notes' => $input['notes'] ?? null,
            'opening_balance' => $opening,
            // Nothing recorded yet, so the balance IS the opening balance.
            'current_balance' => $opening,
        ]);
    }

    /**
     * Details, and — unlike an account — the opening balance.
     *
     * An account's opening balance is frozen because every entry stores a
     * running-balance snapshot built on it. A party's ledger stores no
     * snapshots (the statement computes the running balance on read), so
     * correcting a mistyped opening figure is safe: the balance moves by the
     * difference and every statement line re-reads correctly.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(Party $party, array $input): Party
    {
        return DB::transaction(function () use ($party, $input): Party {
            /** @var Party $locked */
            $locked = Party::query()->whereKey($party->id)->lockForUpdate()->firstOrFail();

            $changes = array_intersect_key($input, array_flip(['name', 'phone', 'email', 'type', 'notes']));

            if (isset($changes['name'])) {
                $changes['name'] = trim((string) $changes['name']);
            }

            if (array_key_exists('opening_balance', $input) && $input['opening_balance'] !== null) {
                $old = Money::normalise((string) $locked->opening_balance);
                $new = Money::normalise((string) $input['opening_balance']);

                $changes['opening_balance'] = $new;
                $changes['current_balance'] = Money::add(
                    Money::sub(Money::normalise((string) $locked->current_balance), $old),
                    $new,
                );
            }

            $locked->update($changes);

            return $locked->refresh();
        });
    }

    public function delete(Party $party): void
    {
        DB::transaction(function () use ($party): void {
            /** @var Party $locked */
            $locked = Party::query()->whereKey($party->id)->lockForUpdate()->firstOrFail();
            $balance = Money::normalise((string) $locked->current_balance);

            if (! Money::isZero($balance)) {
                throw new PartyHasBalanceException($balance);
            }

            // Soft delete: linked entries keep pointing at it, and the cash
            // history still says who each payment was with.
            $locked->delete();
        });
    }

    /**
     * Record a non-cash line — goods given on credit, goods received on credit,
     * a settlement made outside the cashbook.
     */
    public function record(
        Party $party,
        PartyTransactionDirection $direction,
        string $amount,
        string $date,
        ?string $remarks = null,
    ): PartyTransaction {
        return DB::transaction(fn (): PartyTransaction => $this->write(
            partyId: (int) $party->id,
            direction: $direction,
            amount: $amount,
            date: $date,
            remarks: $remarks,
            entryId: null,
        ));
    }

    /**
     * Mirror a cash entry onto the party's ledger.
     *
     * Called by EntryService INSIDE its transaction, after it has locked the
     * accounts — see rule 2 in the header. Money out to the party is `gave`
     * (they owe you more, or you owe them less); money in from them is `got`.
     * A transfer between the user's own accounts involves no party and never
     * reaches here.
     */
    public function recordForEntry(Entry $entry, int $partyId): void
    {
        $direction = match ($entry->type) {
            EntryType::DebitEntry => PartyTransactionDirection::Gave,
            EntryType::CreditEntry => PartyTransactionDirection::Got,
            default => null,
        };

        if ($direction === null) {
            return;
        }

        $date = $entry->entry_date instanceof \DateTimeInterface
            ? $entry->entry_date->format('Y-m-d')
            : (string) $entry->entry_date;

        $this->write(
            partyId: $partyId,
            direction: $direction,
            amount: (string) $entry->amount,
            date: $date,
            remarks: $entry->remarks,
            entryId: (int) $entry->id,
        );
    }

    /**
     * Undo the mirror row of a deleted entry. Called inside EntryService's
     * delete transaction, after its account locks.
     */
    public function reverseForEntry(Entry $entry): void
    {
        $txn = PartyTransaction::query()->where('entry_id', $entry->id)->first();

        if ($txn instanceof PartyTransaction) {
            $this->reverse($txn);
        }
    }

    /**
     * Delete a non-cash line.
     *
     * A line mirroring a cash entry is refused: deleting it here would leave
     * the cash box and the party disagreeing about the same payment. Deleting
     * the ENTRY removes both together.
     */
    public function deleteTransaction(PartyTransaction $txn): void
    {
        if ($txn->entry_id !== null) {
            throw ValidationException::withMessages([
                'transaction' => (string) __('party.errors.linked_to_entry'),
            ]);
        }

        DB::transaction(fn () => $this->reverse($txn));
    }

    /**
     * A party's statement for a date range, oldest first, with a running
     * balance computed on read.
     *
     * The opening figure for the range is the party's opening balance plus
     * every line BEFORE the range — so a statement for March starts from what
     * was owed on 1 March, not from zero.
     *
     * @return array<string, mixed>
     */
    public function statement(Party $party, ?string $from = null, ?string $to = null): array
    {
        $base = PartyTransaction::query()->where('party_id', $party->id);

        $opening = Money::normalise((string) $party->opening_balance);

        if ($from !== null) {
            $before = (clone $base)
                ->where('txn_date', '<', $from)
                ->selectRaw('direction, COALESCE(SUM(amount), 0) AS total')
                ->groupBy('direction')
                ->pluck('total', 'direction');

            $opening = Money::sub(
                Money::add($opening, Money::normalise((string) ($before[PartyTransactionDirection::Gave->value] ?? '0'))),
                Money::normalise((string) ($before[PartyTransactionDirection::Got->value] ?? '0')),
            );
        }

        $lines = (clone $base)
            ->when($from !== null, fn ($q) => $q->where('txn_date', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('txn_date', '<=', $to))
            ->with(['entry:id,uuid,sr_no,type,from_account_id,to_account_id,deleted_at', 'entry.fromAccount:id,name', 'entry.toAccount:id,name'])
            ->orderBy('txn_date')
            ->orderBy('id')
            // A statement is bounded by its range; this is the backstop for a
            // party with years of history and no range given.
            ->limit(2000)
            ->get();

        $running = $opening;
        $gave = '0.0000';
        $got = '0.0000';
        $out = [];

        foreach ($lines as $line) {
            $amount = Money::normalise((string) $line->amount);

            if ($line->direction === PartyTransactionDirection::Gave) {
                $running = Money::add($running, $amount);
                $gave = Money::add($gave, $amount);
            } else {
                $running = Money::sub($running, $amount);
                $got = Money::add($got, $amount);
            }

            $out[] = ['line' => $line, 'balance' => $running];
        }

        return [
            'opening_balance' => $opening,
            'closing_balance' => $running,
            'total_gave' => $gave,
            'total_got' => $got,
            'lines' => $out,
        ];
    }

    /**
     * Everyone with money outstanding, largest first — `GET /reports/party`.
     *
     * @return array<string, mixed>
     */
    public function outstanding(int $userId): array
    {
        $parties = Party::query()
            ->ownedBy($userId)
            ->where('current_balance', '!=', 0)
            ->orderByRaw('ABS(current_balance) DESC')
            ->orderBy('id')
            ->limit(500)
            ->get();

        return [
            'totals' => $this->totals($userId),
            'parties' => $parties,
        ];
    }

    /**
     * The one place a ledger row is written. Caller holds the transaction.
     */
    private function write(
        int $partyId,
        PartyTransactionDirection $direction,
        string $amount,
        string $date,
        ?string $remarks,
        ?int $entryId,
    ): PartyTransaction {
        /** @var Party $party */
        $party = Party::query()->whereKey($partyId)->lockForUpdate()->firstOrFail();

        $amount = Money::normalise($amount);
        $current = Money::normalise((string) $party->current_balance);

        $party->update([
            'current_balance' => $direction === PartyTransactionDirection::Gave
                ? Money::add($current, $amount)
                : Money::sub($current, $amount),
        ]);

        return PartyTransaction::create([
            'user_id' => $party->user_id,
            'party_id' => $party->id,
            'entry_id' => $entryId,
            'direction' => $direction,
            'amount' => $amount,
            'txn_date' => $date,
            'remarks' => $remarks,
        ]);
    }

    /**
     * Reverse one row: move the balance back and soft-delete the row. Caller
     * holds the transaction.
     */
    private function reverse(PartyTransaction $txn): void
    {
        /** @var Party $party */
        $party = Party::query()->withTrashed()->whereKey($txn->party_id)->lockForUpdate()->firstOrFail();

        $amount = Money::normalise((string) $txn->amount);
        $current = Money::normalise((string) $party->current_balance);

        $party->update([
            'current_balance' => $txn->direction === PartyTransactionDirection::Gave
                ? Money::sub($current, $amount)
                : Money::add($current, $amount),
        ]);

        $txn->delete();
    }
}
