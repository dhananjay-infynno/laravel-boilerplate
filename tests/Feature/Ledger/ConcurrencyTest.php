<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Models\Entry;
use App\Services\UserSequenceService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AssertsLedgerIntegrity;
use Tests\Support\CreatesLedgerFixtures;
use Tests\TestCase;

/**
 * Concurrency.
 *
 * ── An honest note about what these tests can and cannot prove ──────────────
 *
 * PHPUnit runs in ONE process against ONE connection, so a test cannot create
 * genuinely simultaneous writers. What it CAN do is prove the mechanisms that
 * make concurrency safe are actually wired up:
 *
 *   - the serial counter is atomic at the SQL level, not read-then-write
 *   - locks are taken in a consistent order
 *   - repeated interleaved writes still reconcile exactly
 *
 * A test that merely loops sequentially and passes proves very little, so each
 * one below is written to fail if the underlying mechanism is replaced with the
 * naive version — `MAX(sr_no) + 1`, or locking in argument order.
 *
 * The real concurrency check is a load test against MySQL with parallel
 * clients; `docs/07-DEPLOYMENT-RUNBOOK.md` covers that. This file is the part
 * that can live in CI.
 */
final class ConcurrencyTest extends TestCase
{
    use AssertsLedgerIntegrity, CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
    }

    /* --------------------------------------------------- serial numbers */

    #[Test]
    public function the_sequence_service_never_returns_the_same_number_twice(): void
    {
        $user = $this->makeUser();
        $sequences = app(UserSequenceService::class);

        $seen = [];

        for ($i = 0; $i < 200; $i++) {
            $seen[] = $sequences->nextEntryNo((int) $user->id);
        }

        $this->assertCount(200, array_unique($seen), 'The counter handed out a duplicate.');
    }

    #[Test]
    public function the_sequence_advances_by_exactly_one_each_time(): void
    {
        /*
         * Guards against a rewrite to `MAX(sr_no) + 1`, which would return the
         * SAME value repeatedly here because no rows are being inserted between
         * calls. That is precisely the bug: two concurrent creators both read
         * the same max.
         */
        $user = $this->makeUser();
        $sequences = app(UserSequenceService::class);

        $first = $sequences->nextEntryNo((int) $user->id);
        $second = $sequences->nextEntryNo((int) $user->id);
        $third = $sequences->nextEntryNo((int) $user->id);

        $this->assertSame($first + 1, $second);
        $this->assertSame($second + 1, $third);
    }

    #[Test]
    public function sequences_are_independent_per_user(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();

        $sequences = app(UserSequenceService::class);

        $sequences->nextEntryNo((int) $alice->id);
        $sequences->nextEntryNo((int) $alice->id);
        $bobsFirst = $sequences->nextEntryNo((int) $bob->id);

        // Bob's numbering must not be advanced by Alice's activity — users see
        // their own serials and a jump would look like lost entries.
        $this->assertSame(100001, $bobsFirst);
    }

    #[Test]
    public function entries_created_in_a_tight_loop_all_get_distinct_serials(): void
    {
        [$user, $account] = $this->makeUserWithAccount('100000');

        for ($i = 0; $i < 50; $i++) {
            $this->credit($user, $account, '1');
        }

        $serials = Entry::query()->where('user_id', $user->id)->pluck('sr_no')->all();

        $this->assertCount(50, $serials);
        $this->assertCount(50, array_unique($serials));
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    /* --------------------------------------------------- lock ordering */

    #[Test]
    public function transfers_lock_accounts_in_ascending_id_order_regardless_of_direction(): void
    {
        /*
         * THE DEADLOCK DEFENCE.
         *
         * A→B locking A then B, while B→A locks B then A, deadlocks the moment
         * both run at once. Sorting the ids means both transactions take the
         * lower id first and one simply waits.
         *
         * Asserted through the DTO because that is where the ordering lives —
         * if someone removes the sort, this fails immediately and loudly rather
         * than at 3am under load.
         */
        $user = $this->makeUser();
        $low = $this->makeAccount($user, '5000');
        $high = $this->makeAccount($user, '5000');

        $this->assertLessThan($high->id, $low->id, 'Fixture assumption broken.');

        $forward = new \App\DataObjects\CreateEntryData(
            userId: (int) $user->id,
            type: \App\Enums\EntryType::AccountToAccount,
            entryDate: now()->toDateString(),
            amount: '100',
            fromAccountId: (int) $low->id,
            toAccountId: (int) $high->id,
        );

        $reverse = new \App\DataObjects\CreateEntryData(
            userId: (int) $user->id,
            type: \App\Enums\EntryType::AccountToAccount,
            entryDate: now()->toDateString(),
            amount: '100',
            fromAccountId: (int) $high->id,
            toAccountId: (int) $low->id,
        );

        // Both directions must yield the SAME lock order.
        $this->assertSame($forward->accountIds(), $reverse->accountIds());
        $this->assertSame([(int) $low->id, (int) $high->id], $forward->accountIds());
    }

    #[Test]
    public function interleaved_transfers_in_both_directions_still_reconcile(): void
    {
        $user = $this->makeUser();
        $a = $this->makeAccount($user, '10000');
        $b = $this->makeAccount($user, '10000');

        for ($i = 0; $i < 20; $i++) {
            $this->transfer($user, $a, $b, '137.55');
            $this->transfer($user, $b, $a, '137.55');
        }

        // Every rupee returned to where it started.
        $this->assertBalanceIs('10000', $a);
        $this->assertBalanceIs('10000', $b);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    /* ------------------------------------------------------- rollbacks */

    #[Test]
    public function a_failure_mid_transaction_leaves_no_partial_write(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');

        $this->credit($user, $account, '500');
        $balanceBefore = (string) $account->refresh()->current_balance;
        $entriesBefore = Entry::query()->where('user_id', $user->id)->count();

        // Forced failure inside the same transactional boundary the service uses.
        try {
            DB::transaction(function () use ($user, $account): void {
                $this->credit($user, $account, '250');
                throw new \RuntimeException('simulated failure');
            });
        } catch (\RuntimeException) {
            // Expected.
        }

        $this->assertTrue(Money::equals($balanceBefore, (string) $account->refresh()->current_balance));
        $this->assertSame($entriesBefore, Entry::query()->where('user_id', $user->id)->count());
        $this->assertLedgerIsConsistent((int) $user->id);
    }
}
