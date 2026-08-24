<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\EntryDirection;
use App\Models\Account;
use App\Models\Entry;
use App\Models\EntryBalance;
use App\Support\Money;

/**
 * The ledger invariants, as assertions.
 *
 * `docs/01-DATABASE-SCHEMA.md` §8 lists ten rules the ledger must never break.
 * This trait turns the load-bearing ones into a single call so every test that
 * touches money can end with `$this->assertLedgerIsConsistent($user)`.
 *
 * The point is that a bug in EntryService will be caught by ANY of those tests,
 * not only by the one that happened to be looking in the right place.
 */
trait AssertsLedgerIntegrity
{
    /**
     * Every invariant, for one user.
     */
    protected function assertLedgerIsConsistent(int $userId): void
    {
        $accounts = Account::query()->where('user_id', $userId)->get();

        foreach ($accounts as $account) {
            $this->assertAccountBalanceMatchesItsEntries($account);
            $this->assertBalanceChainIsUnbroken($account);
        }

        $this->assertEverySerialIsUnique($userId);
        $this->assertNoOrphanedBalances($userId);
    }

    /**
     * INVARIANT 1 — the one that matters most.
     *
     *   current_balance == opening_balance + sum(IN) - sum(OUT)
     *
     * If this fails, the number the user sees is not the number their entries
     * add up to, and nothing else about the product matters.
     */
    protected function assertAccountBalanceMatchesItsEntries(Account $account): void
    {
        $legs = EntryBalance::query()
            ->where('account_id', $account->id)
            ->where('is_reversed', false)
            ->get();

        $expected = Money::normalise((string) $account->opening_balance);

        foreach ($legs as $leg) {
            $expected = $leg->direction === EntryDirection::In
                ? Money::add($expected, (string) $leg->amount)
                : Money::sub($expected, (string) $leg->amount);
        }

        $this->assertTrue(
            Money::equals($expected, Money::normalise((string) $account->current_balance)),
            sprintf(
                "Account '%s' balance does not reconcile.\n  opening:  %s\n  entries:  %d legs\n  expected: %s\n  actual:   %s",
                $account->name,
                $account->opening_balance,
                $legs->count(),
                $expected,
                $account->current_balance,
            ),
        );
    }

    /**
     * INVARIANT 2 — the balance chain has no gaps.
     *
     * Each snapshot's `opening_balance` must equal the previous snapshot's
     * `closing_balance`. A break here means a recalculation stopped halfway, and
     * the statement will show a running balance that jumps for no visible
     * reason — the single most alarming thing a cashbook can display.
     */
    protected function assertBalanceChainIsUnbroken(Account $account): void
    {
        $legs = EntryBalance::query()
            ->where('account_id', $account->id)
            ->where('is_reversed', false)
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $previousClosing = Money::normalise((string) $account->opening_balance);

        foreach ($legs as $leg) {
            $this->assertTrue(
                Money::equals($previousClosing, Money::normalise((string) $leg->opening_balance)),
                sprintf(
                    "Balance chain broken at entry_balance #%d on account '%s'.\n  previous closing: %s\n  this opening:     %s",
                    $leg->id,
                    $account->name,
                    $previousClosing,
                    $leg->opening_balance,
                ),
            );

            // The CHECK constraint enforces this in MySQL too, but asserting it
            // here names the row when it fails instead of surfacing a driver
            // error with no context.
            $expectedClosing = $leg->direction === EntryDirection::In
                ? Money::add((string) $leg->opening_balance, (string) $leg->amount)
                : Money::sub((string) $leg->opening_balance, (string) $leg->amount);

            $this->assertTrue(
                Money::equals($expectedClosing, Money::normalise((string) $leg->closing_balance)),
                "entry_balance #{$leg->id}: closing_balance does not follow from opening ± amount.",
            );

            $previousClosing = Money::normalise((string) $leg->closing_balance);
        }
    }

    /**
     * INVARIANT 3 — serial numbers are unique per user.
     *
     * This is what `LAST_INSERT_ID()` exists to guarantee. A duplicate means
     * two concurrent writers read the same counter, which is precisely the bug
     * `MAX(sr_no) + 1` would produce under load.
     */
    protected function assertEverySerialIsUnique(int $userId): void
    {
        $serials = Entry::withTrashed()
            ->where('user_id', $userId)
            ->pluck('sr_no')
            ->all();

        $this->assertSame(
            count($serials),
            count(array_unique($serials)),
            'Duplicate sr_no found — the atomic counter is not atomic.',
        );
    }

    /**
     * INVARIANT 4 — no balance row without a live entry.
     *
     * A soft-deleted entry must leave its legs FLAGGED (`is_reversed`), never
     * orphaned and never deleted: the audit trail is the reason those rows
     * exist at all.
     */
    protected function assertNoOrphanedBalances(int $userId): void
    {
        $orphans = EntryBalance::query()
            ->where('entry_balances.user_id', $userId)
            ->where('is_reversed', false)
            ->whereNotIn('entry_id', Entry::query()->where('user_id', $userId)->select('id'))
            ->count();

        $this->assertSame(0, $orphans, "{$orphans} active balance rows point at deleted entries.");
    }

    /** Convenience: assert an account's balance without caring about scale. */
    protected function assertBalanceIs(string $expected, Account $account): void
    {
        $account->refresh();

        $this->assertTrue(
            Money::equals(Money::normalise($expected), Money::normalise((string) $account->current_balance)),
            "Expected balance {$expected}, got {$account->current_balance}.",
        );
    }
}
