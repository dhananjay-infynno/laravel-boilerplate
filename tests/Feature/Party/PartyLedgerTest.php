<?php

declare(strict_types = 1);

namespace Tests\Feature\Party;

use Tests\TestCase;
use App\Models\Party;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesLedgerFixtures;
use Tests\Support\AssertsLedgerIntegrity;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * The party ledger — "who owes me".
 *
 * The invariant: a party's `current_balance` always equals its opening balance
 * plus every live `gave` line minus every live `got` line — and a cash entry
 * naming a party moves the account AND the party in one transaction, so the
 * two books can never disagree about the same payment.
 */
final class PartyLedgerTest extends TestCase
{
    use AssertsLedgerIntegrity, CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
        $this->setUpPassport();
    }

    #[Test]
    public function a_new_party_starts_at_its_opening_balance(): void
    {
        $this->actingAsUser($this->makeUser());

        $party = $this->createParty('500');

        $this->assertSame('500.0000', $party['opening_balance']);
        $this->assertSame('500.0000', $party['current_balance']);
    }

    #[Test]
    public function gave_raises_and_got_lowers_what_they_owe(): void
    {
        $this->actingAsUser($this->makeUser());
        $party = $this->createParty('500');

        $this->postLine("/api/v1/parties/{$party['uuid']}/transactions", [
            'direction' => 'gave', 'amount' => '200', 'txn_date' => now()->toDateString(),
        ])->assertCreated();

        $this->postLine("/api/v1/parties/{$party['uuid']}/transactions", [
            'direction' => 'got', 'amount' => '50', 'txn_date' => now()->toDateString(),
        ])->assertCreated();

        $this->getJson("/api/v1/parties/{$party['uuid']}")
            ->assertOk()
            ->assertJsonPath('data.current_balance', '650.0000');
    }

    #[Test]
    public function a_cash_entry_naming_a_party_moves_the_account_and_the_party_together(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);
        $party = $this->createParty();

        // Money out to the party: the account goes down, they owe you more.
        $entry = $this->postEntry([
            'type' => 'DEBIT_ENTRY',
            'amount' => '300',
            'from_account_uuid' => $account->uuid,
            'party_uuid' => $party['uuid'],
        ])->assertCreated()->json('data.entry');

        $this->assertSame('700.0000', (string) $account->refresh()->current_balance);
        $this->assertSame('300.0000', (string) Party::query()->where('uuid', $party['uuid'])->value('current_balance'));
        $this->assertSame($party['uuid'], $entry['party']['uuid']);

        $line = $this->getJson("/api/v1/parties/{$party['uuid']}/statement")
            ->assertOk()
            ->json('data.lines.0');

        $this->assertSame('gave', $line['direction']);
        $this->assertTrue($line['is_cash']);
        $this->assertSame($entry['uuid'], $line['entry']['uuid']);

        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function deleting_the_entry_takes_the_party_line_with_it(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);
        $party = $this->createParty('100');

        $entry = $this->postEntry([
            'type' => 'CREDIT_ENTRY',
            'amount' => '100',
            'to_account_uuid' => $account->uuid,
            'party_uuid' => $party['uuid'],
        ])->assertCreated()->json('data.entry');

        // Money in from them settled what they owed.
        $this->assertSame('0.0000', (string) Party::query()->where('uuid', $party['uuid'])->value('current_balance'));

        $this->deleteJson("/api/v1/entries/{$entry['uuid']}")->assertOk();

        $this->assertSame('100.0000', (string) Party::query()->where('uuid', $party['uuid'])->value('current_balance'));
        $this->getJson("/api/v1/parties/{$party['uuid']}/statement")->assertJsonCount(0, 'data.lines');
    }

    #[Test]
    public function a_cash_line_cannot_be_deleted_from_the_party_side(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);
        $party = $this->createParty();

        $this->postEntry([
            'type' => 'DEBIT_ENTRY',
            'amount' => '40',
            'from_account_uuid' => $account->uuid,
            'party_uuid' => $party['uuid'],
        ])->assertCreated();

        $line = $this->getJson("/api/v1/parties/{$party['uuid']}/statement")->json('data.lines.0');

        $this->deleteJson("/api/v1/parties/{$party['uuid']}/transactions/{$line['uuid']}")->assertStatus(422);

        // Both books untouched.
        $this->assertSame('40.0000', (string) Party::query()->where('uuid', $party['uuid'])->value('current_balance'));
        $this->assertSame('960.0000', (string) $account->refresh()->current_balance);
    }

    #[Test]
    public function a_party_with_money_outstanding_cannot_be_deleted(): void
    {
        $this->actingAsUser($this->makeUser());
        $party = $this->createParty('250');

        $this->deleteJson("/api/v1/parties/{$party['uuid']}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PARTY_HAS_BALANCE');

        $this->postLine("/api/v1/parties/{$party['uuid']}/transactions", [
            'direction' => 'got', 'amount' => '250', 'txn_date' => now()->toDateString(),
        ])->assertCreated();

        $this->deleteJson("/api/v1/parties/{$party['uuid']}")->assertOk();
    }

    #[Test]
    public function a_party_cannot_be_named_on_a_transfer_between_own_accounts(): void
    {
        [$user, $from] = $this->makeUserWithAccount('1000');
        $to = $this->makeAccount($user);
        $this->actingAsUser($user);
        $party = $this->createParty();

        $this->postEntry([
            'type' => 'ACCOUNT_TO_ACCOUNT',
            'amount' => '10',
            'from_account_uuid' => $from->uuid,
            'to_account_uuid' => $to->uuid,
            'party_uuid' => $party['uuid'],
        ])->assertStatus(422)->assertJsonValidationErrors('party_uuid');
    }

    #[Test]
    public function a_user_cannot_see_or_use_another_users_party(): void
    {
        $bob = $this->makeUser();
        $this->actingAsUser($bob);
        $bobsParty = $this->createParty('999');

        [$alice, $aliceAccount] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($alice);

        $this->getJson("/api/v1/parties/{$bobsParty['uuid']}")->assertNotFound();
        $this->getJson("/api/v1/parties/{$bobsParty['uuid']}/statement")->assertNotFound();
        $this->postLine("/api/v1/parties/{$bobsParty['uuid']}/transactions", [
            'direction' => 'gave', 'amount' => '1', 'txn_date' => now()->toDateString(),
        ])->assertNotFound();

        $this->postEntry([
            'type' => 'DEBIT_ENTRY',
            'amount' => '10',
            'from_account_uuid' => $aliceAccount->uuid,
            'party_uuid' => $bobsParty['uuid'],
        ])->assertStatus(422)->assertJsonValidationErrors('party_uuid');

        $this->assertSame('999.0000', (string) Party::query()->where('uuid', $bobsParty['uuid'])->value('current_balance'));
    }

    #[Test]
    public function a_statement_for_a_range_opens_with_what_was_owed_before_it(): void
    {
        $this->actingAsUser($this->makeUser());
        $party = $this->createParty('100');

        $this->postLine("/api/v1/parties/{$party['uuid']}/transactions", [
            'direction' => 'gave', 'amount' => '50', 'txn_date' => '2026-01-10',
        ])->assertCreated();

        $this->postLine("/api/v1/parties/{$party['uuid']}/transactions", [
            'direction' => 'got', 'amount' => '30', 'txn_date' => '2026-02-10',
        ])->assertCreated();

        $this->getJson("/api/v1/parties/{$party['uuid']}/statement?date_from=2026-02-01&date_to=2026-02-28")
            ->assertOk()
            ->assertJsonPath('data.opening_balance', '150.0000')
            ->assertJsonPath('data.closing_balance', '120.0000')
            ->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.lines.0.balance', '120.0000');
    }

    #[Test]
    public function the_list_totals_split_what_you_will_get_from_what_you_will_give(): void
    {
        $this->actingAsUser($this->makeUser());

        $this->createParty('300');
        $this->createParty('-120');

        $this->getJson('/api/v1/parties')
            ->assertOk()
            ->assertJsonPath('meta.total_receivable', '300.0000')
            ->assertJsonPath('meta.total_payable', '120.0000');
    }

    #[Test]
    public function a_double_tapped_party_line_is_recorded_once(): void
    {
        $this->actingAsUser($this->makeUser());
        $party = $this->createParty();
        $key = (string) Str::uuid();
        $line = ['direction' => 'gave', 'amount' => '75', 'txn_date' => now()->toDateString()];

        $this->postLine("/api/v1/parties/{$party['uuid']}/transactions", $line, $key)->assertCreated();
        // The same tap again, same key: answered from the first, not run twice.
        $this->postLine("/api/v1/parties/{$party['uuid']}/transactions", $line, $key)->assertCreated();

        $this->getJson("/api/v1/parties/{$party['uuid']}")
            ->assertOk()
            ->assertJsonPath('data.current_balance', '75.0000');
    }

    private function createParty(string $opening = '0'): array
    {
        return $this->postJson('/api/v1/parties', [
            'name' => 'Ramesh Traders',
            'phone' => '9876543210',
            'type' => 'customer',
            'opening_balance' => $opening,
        ])->assertCreated()->json('data');
    }

    /** A party line. Idempotent like entries, so each call carries a fresh key. */
    private function postLine(string $uri, array $body, ?string $key = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function postEntry(array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/entries', $body + ['entry_date' => now()->toDateString()], [
            'Idempotency-Key' => (string) Str::uuid(),
        ]);
    }
}
