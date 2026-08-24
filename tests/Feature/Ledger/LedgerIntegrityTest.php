<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\EntryDirection;
use App\Enums\EntryType;
use App\Exceptions\Domain\AccountInactiveException;
use App\Exceptions\Domain\InsufficientBalanceException;
use App\Models\Entry;
use App\Models\EntryBalance;
use App\Services\EntryService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AssertsLedgerIntegrity;
use Tests\Support\CreatesLedgerFixtures;
use Tests\TestCase;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * THE SPECIFICATION FOR EntryService
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * `docs/01-DATABASE-SCHEMA.md` §8 lists the invariants the ledger must never
 * break. This file is those invariants, executable.
 *
 * IF YOU ARE AN AI AGENT: do not modify these tests to make code pass. They are
 * the contract. If a test here fails, the service is wrong.
 */
final class LedgerIntegrityTest extends TestCase
{
    use AssertsLedgerIntegrity, CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
    }

    /* ------------------------------------------------------------ basics */

    #[Test]
    public function a_credit_increases_the_balance_by_exactly_the_amount(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');

        $this->credit($user, $account, '250.75');

        $this->assertBalanceIs('1250.75', $account);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function a_debit_decreases_the_balance_by_exactly_the_amount(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');

        $this->debit($user, $account, '250.75');

        $this->assertBalanceIs('749.25', $account);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function a_hundred_small_entries_still_reconcile_to_the_paisa(): void
    {
        /*
         * The realistic failure mode. Any single entry looks right under a
         * float implementation; it is the accumulation that drifts, and it
         * drifts for the users with the most data.
         */
        [$user, $account] = $this->makeUserWithAccount('0');

        for ($i = 0; $i < 100; $i++) {
            $this->credit($user, $account, '0.07');
        }

        $this->assertBalanceIs('7.00', $account);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    /* ------------------------------------------------- balance snapshots */

    #[Test]
    public function every_entry_writes_exactly_one_balance_row_per_affected_account(): void
    {
        [$user, $account] = $this->makeUserWithAccount('500');

        $result = $this->credit($user, $account, '100');

        $legs = EntryBalance::query()->where('entry_id', $result['entry']->id)->get();

        $this->assertCount(1, $legs, 'A single-sided entry must produce exactly one balance row.');
        $this->assertSame(EntryDirection::In, $legs->first()->direction);
    }

    #[Test]
    public function the_balance_snapshot_records_the_state_before_and_after(): void
    {
        [$user, $account] = $this->makeUserWithAccount('500');

        $result = $this->debit($user, $account, '120');

        $leg = EntryBalance::query()->where('entry_id', $result['entry']->id)->firstOrFail();

        // These are the numbers the statement prints. They are written once and
        // never recalculated, which is what makes the statement trustworthy.
        $this->assertTrue(Money::equals('500', (string) $leg->opening_balance));
        $this->assertTrue(Money::equals('380', (string) $leg->closing_balance));
    }

    /* ----------------------------------------------- account to account */

    #[Test]
    public function a_transfer_is_one_entry_with_two_opposing_legs(): void
    {
        $user = $this->makeUser();
        $from = $this->makeAccount($user, '1000');
        $to = $this->makeAccount($user, '200');

        $result = $this->transfer($user, $from, $to, '300');

        $legs = EntryBalance::query()
            ->where('entry_id', $result['entry']->id)
            ->orderBy('account_id')
            ->get();

        $this->assertCount(2, $legs, 'A transfer must produce exactly two balance rows.');

        // Same amount, opposite directions — this is what makes a transfer
        // net to zero across the book rather than creating or destroying money.
        $this->assertTrue(Money::equals((string) $legs[0]->amount, (string) $legs[1]->amount));
        $this->assertNotSame($legs[0]->direction, $legs[1]->direction);

        $this->assertBalanceIs('700', $from);
        $this->assertBalanceIs('500', $to);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function a_transfer_does_not_change_the_users_total_balance(): void
    {
        $user = $this->makeUser();
        $from = $this->makeAccount($user, '1000');
        $to = $this->makeAccount($user, '200');

        $before = Money::add((string) $from->current_balance, (string) $to->current_balance);

        $this->transfer($user, $from, $to, '750.25');

        $after = Money::add(
            (string) $from->refresh()->current_balance,
            (string) $to->refresh()->current_balance,
        );

        $this->assertTrue(Money::equals($before, $after), 'A transfer created or destroyed money.');
    }

    /* --------------------------------------------------------- overdraft */

    #[Test]
    public function a_debit_beyond_the_balance_is_refused(): void
    {
        [$user, $account] = $this->makeUserWithAccount('100');

        $this->expectException(InsufficientBalanceException::class);

        $this->debit($user, $account, '100.01');
    }

    #[Test]
    public function a_refused_debit_leaves_the_balance_untouched(): void
    {
        [$user, $account] = $this->makeUserWithAccount('100');

        try {
            $this->debit($user, $account, '500');
        } catch (InsufficientBalanceException) {
            // Expected.
        }

        /*
         * The transaction must have rolled back COMPLETELY — no balance change,
         * no orphaned entry, no consumed serial visible as a row. A partial
         * write here is worse than the refusal it came from.
         */
        $this->assertBalanceIs('100', $account);
        $this->assertSame(0, Entry::query()->where('user_id', $user->id)->count());
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function an_account_with_overdraft_enabled_may_go_negative(): void
    {
        $user = $this->makeUser();
        $account = $this->makeAccount($user, '100', ['allow_overdraft' => true]);

        $this->debit($user, $account, '250');

        $this->assertBalanceIs('-150', $account);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function an_inactive_account_cannot_be_written_to(): void
    {
        $user = $this->makeUser();
        $account = $this->makeAccount($user, '1000', ['status' => \App\Enums\AccountStatus::Inactive]);

        $this->expectException(AccountInactiveException::class);

        $this->credit($user, $account, '10');
    }

    /* ---------------------------------------------------------- deletion */

    #[Test]
    public function deleting_an_entry_reverses_its_effect_on_the_balance(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');

        $result = $this->credit($user, $account, '400');
        $this->assertBalanceIs('1400', $account);

        app(EntryService::class)->delete($result['entry']);

        $this->assertBalanceIs('1000', $account);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function deleting_flags_the_balance_row_instead_of_removing_it(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');

        $result = $this->credit($user, $account, '400');
        $legId = EntryBalance::query()->where('entry_id', $result['entry']->id)->value('id');

        app(EntryService::class)->delete($result['entry']);

        /*
         * The row SURVIVES, flagged. Deleting it would destroy the audit trail,
         * and the audit trail is the entire reason a separate balance table
         * exists rather than recomputing from entries.
         */
        $leg = EntryBalance::query()->find($legId);

        $this->assertNotNull($leg, 'The balance row was deleted rather than flagged.');
        $this->assertTrue((bool) $leg->is_reversed);
    }

    #[Test]
    public function a_deleted_entry_is_soft_deleted_not_removed(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');

        $result = $this->credit($user, $account, '400');
        $entryId = $result['entry']->id;

        app(EntryService::class)->delete($result['entry']);

        $this->assertNull(Entry::query()->find($entryId));
        $this->assertNotNull(Entry::withTrashed()->find($entryId));
    }

    #[Test]
    public function a_serial_number_is_never_reused_after_a_deletion(): void
    {
        /*
         * Reusing a serial would make two different entries share an identifier
         * in a printed receipt and an exported spreadsheet. Gaps are harmless;
         * duplicates are not.
         */
        [$user, $account] = $this->makeUserWithAccount('1000');

        $first = $this->credit($user, $account, '100');
        $deletedSerial = $first['entry']->sr_no;

        app(EntryService::class)->delete($first['entry']);

        $second = $this->credit($user, $account, '100');

        $this->assertNotSame(
            (int) $deletedSerial,
            (int) $second['entry']->sr_no,
            'A deleted serial number was handed out again.',
        );
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function deleting_a_transfer_reverses_both_sides(): void
    {
        $user = $this->makeUser();
        $from = $this->makeAccount($user, '1000');
        $to = $this->makeAccount($user, '200');

        $result = $this->transfer($user, $from, $to, '300');

        app(EntryService::class)->delete($result['entry']);

        $this->assertBalanceIs('1000', $from);
        $this->assertBalanceIs('200', $to);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    /* -------------------------------------------------------- immutable */

    #[Test]
    public function an_external_transfer_cannot_be_created_through_the_entry_service(): void
    {
        /*
         * External transfers move no money until accepted, so they live in
         * ExternalTransferService. Letting one through here would credit the
         * recipient before they had agreed to anything.
         */
        [$user, $account] = $this->makeUserWithAccount('1000');

        $this->expectException(\App\Exceptions\Domain\EntryImmutableException::class);

        $this->createEntry($user, EntryType::ExternalTransfer, '100', from: $account);
    }

    /* ------------------------------------------------------------ mixed */

    #[Test]
    public function a_realistic_days_trading_reconciles(): void
    {
        $user = $this->makeUser();
        $cash = $this->makeAccount($user, '5000');
        $bank = $this->makeAccount($user, '25000');

        $this->credit($user, $cash, '1250.50');
        $this->credit($user, $cash, '890.25');
        $this->debit($user, $cash, '340.75');
        $this->transfer($user, $cash, $bank, '5000');
        $this->debit($user, $bank, '12000');
        $this->credit($user, $bank, '3333.33');

        // 5000 + 1250.50 + 890.25 - 340.75 - 5000
        $this->assertBalanceIs('1800.00', $cash);
        // 25000 + 5000 - 12000 + 3333.33
        $this->assertBalanceIs('21333.33', $bank);

        $this->assertLedgerIsConsistent((int) $user->id);
    }
}
