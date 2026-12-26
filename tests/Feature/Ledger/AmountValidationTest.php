<?php

declare(strict_types = 1);

namespace Tests\Feature\Ledger;

use Tests\TestCase;
use App\Models\Entry;
use App\Models\Party;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesLedgerFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Money inputs with decimals and signs.
 *
 * Every other test posts whole numbers, which is how `max_digits:18` survived:
 * Laravel's max_digits accepts only 0-9, so "150.50" and "-250" were refused
 * with "must not have more than 18 digits". The cap is now Money::AMOUNT_RULE
 * — at most 14 whole digits and 4 decimals, what DECIMAL(18,4) holds.
 */
final class AmountValidationTest extends TestCase
{
    use CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
        $this->setUpPassport();
    }

    /** @return array<string, array{string}> */
    public static function invalidAmounts(): array
    {
        return [
            '15 whole digits' => ['123456789012345'],
            '5 decimals' => ['1.12345'],
            'negative' => ['-10'],
            'zero' => ['0'],
            'exponent' => ['1e5'],
        ];
    }

    #[Test]
    public function a_decimal_entry_amount_is_accepted_and_stored_exactly(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $this->postEntry((string) $account->uuid, '150.50')->assertCreated();

        $this->assertSame('150.5000', (string) Entry::query()->where('user_id', $user->id)->latest('id')->value('amount'));
        $this->assertSame('1150.5000', (string) $account->refresh()->current_balance);
    }

    #[Test]
    public function the_largest_amount_the_column_holds_is_accepted(): void
    {
        [$user, $account] = $this->makeUserWithAccount('0');
        $this->actingAsUser($user);

        $this->postEntry((string) $account->uuid, '99999999999999.9999')->assertCreated();
    }

    #[Test]
    #[DataProvider('invalidAmounts')]
    public function an_entry_amount_outside_the_column_is_refused(string $amount): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $this->postEntry((string) $account->uuid, $amount)
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(0, Entry::query()->where('user_id', $user->id)->count());
    }

    #[Test]
    public function a_party_can_open_with_a_negative_decimal_balance(): void
    {
        $this->actingAsUser($this->makeUser());

        $this->postJson('/api/v1/parties', [
            'name' => 'Supplier Co',
            'type' => 'supplier',
            'opening_balance' => '-250.75',
        ])->assertCreated();

        $this->assertSame('-250.7500', (string) Party::query()->where('name', 'Supplier Co')->value('opening_balance'));
    }

    #[Test]
    public function a_party_line_accepts_a_decimal_amount(): void
    {
        $this->actingAsUser($this->makeUser());

        $party = $this->postJson('/api/v1/parties', [
            'name' => 'Ramesh Traders',
            'type' => 'customer',
            'opening_balance' => '0',
        ])->assertCreated()->json('data');

        $this->postJson(
            "/api/v1/parties/{$party['uuid']}/transactions",
            ['direction' => 'gave', 'amount' => '75.25', 'txn_date' => now()->toDateString()],
            ['Idempotency-Key' => (string) Str::uuid()],
        )->assertCreated();
    }

    #[Test]
    public function an_account_accepts_a_decimal_opening_balance(): void
    {
        [$user] = $this->makeUserWithAccount('0');
        $this->actingAsUser($user);

        $this->postJson('/api/v1/accounts', [
            'name' => 'Petty Cash',
            'opening_balance' => '1000.50',
        ])->assertCreated();
    }

    private function postEntry(string $accountUuid, string $amount): TestResponse
    {
        return $this->postJson('/api/v1/entries', [
            'type' => 'CREDIT_ENTRY',
            'entry_date' => now()->toDateString(),
            'amount' => $amount,
            'to_account_uuid' => $accountUuid,
        ], ['Idempotency-Key' => (string) Str::uuid()]);
    }
}
