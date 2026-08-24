<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Models\Entry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AssertsLedgerIntegrity;
use Tests\Support\CreatesLedgerFixtures;
use Tests\TestCase;

/**
 * Idempotency on money writes.
 *
 * The scenario this exists for: the app posts an entry, the response is lost to
 * a dropped connection, the app retries. Without deduplication the user's money
 * is posted twice and they find out when their balance is wrong.
 *
 * The contract is in `App\Http\Middleware\Idempotent`:
 *   - no key            -> 428
 *   - same key, same body    -> replay, create nothing
 *   - same key, DIFFERENT body -> 409, create nothing
 */
final class IdempotencyTest extends TestCase
{
    use AssertsLedgerIntegrity, CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
        $this->setUpPassport();
    }

    /** @return array<string, mixed> */
    private function payload(string $accountUuid, string $amount = '500'): array
    {
        return [
            'type' => 'CREDIT_ENTRY',
            'entry_date' => now()->toDateString(),
            'amount' => $amount,
            'to_account_uuid' => $accountUuid,
        ];
    }

    #[Test]
    public function a_money_write_without_an_idempotency_key_is_refused(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $response = $this->postJson('/api/v1/entries', $this->payload((string) $account->uuid));

        // 428 Precondition Required — the client must supply a key.
        $response->assertStatus(428);
        $this->assertSame(0, Entry::query()->where('user_id', $user->id)->count());
    }

    #[Test]
    public function the_same_key_and_body_creates_exactly_one_entry(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $key = (string) \Illuminate\Support\Str::uuid();
        $payload = $this->payload((string) $account->uuid);

        $first = $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/entries', $payload);
        $second = $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/entries', $payload);

        $first->assertCreated();

        // The retry succeeds — it must look like the original to the client,
        // not like an error, or the app will show a failure for a write that
        // actually happened.
        $second->assertSuccessful();

        $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
        $this->assertBalanceIs('1500', $account);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function the_same_key_with_a_different_body_is_rejected(): void
    {
        /*
         * Never a legitimate retry. Either a client bug, or someone trying to
         * smuggle a second payload past deduplication. Replaying the first
         * response would hide it; 409 surfaces it.
         */
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $key = (string) \Illuminate\Support\Str::uuid();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/entries', $this->payload((string) $account->uuid, '500'))
            ->assertCreated();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/entries', $this->payload((string) $account->uuid, '999'))
            ->assertStatus(409);

        $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
        $this->assertBalanceIs('1500', $account);
    }

    #[Test]
    public function different_keys_create_different_entries(): void
    {
        // The other half of the contract: deduplication must not swallow a
        // genuine second entry for the same amount, which is common — two
        // identical sales in a day is normal.
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $payload = $this->payload((string) $account->uuid);

        $this->withHeader('Idempotency-Key', (string) \Illuminate\Support\Str::uuid())
            ->postJson('/api/v1/entries', $payload)->assertCreated();

        $this->withHeader('Idempotency-Key', (string) \Illuminate\Support\Str::uuid())
            ->postJson('/api/v1/entries', $payload)->assertCreated();

        $this->assertSame(2, Entry::query()->where('user_id', $user->id)->count());
        $this->assertBalanceIs('2000', $account);
        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function keys_are_scoped_per_user(): void
    {
        /*
         * Two users independently generating the same UUID is vanishingly
         * unlikely, but a key space shared across users would mean one user's
         * request could suppress another's — a cross-tenant failure, which is
         * the category of bug that must simply be impossible.
         */
        $key = (string) \Illuminate\Support\Str::uuid();

        [$alice, $aliceAccount] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($alice);
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/entries', $this->payload((string) $aliceAccount->uuid))
            ->assertCreated();

        [$bob, $bobAccount] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($bob);
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/entries', $this->payload((string) $bobAccount->uuid))
            ->assertCreated();

        $this->assertSame(1, Entry::query()->where('user_id', $alice->id)->count());
        $this->assertSame(1, Entry::query()->where('user_id', $bob->id)->count());
    }

    #[Test]
    public function a_failed_request_does_not_burn_its_key(): void
    {
        /*
         * A 4xx means nothing was written, so the client must be able to fix
         * the payload and retry with the SAME key. Holding the key after a
         * validation failure would make a correctable mistake permanent for 24
         * hours — the user fixes the amount, taps save, and gets a duplicate
         * error for an entry that never existed.
         */
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $key = (string) \Illuminate\Support\Str::uuid();

        // Invalid: negative amount.
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/entries', $this->payload((string) $account->uuid, '-5'))
            ->assertStatus(422);

        // Same key, corrected payload — must go through.
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/entries', $this->payload((string) $account->uuid, '500'))
            ->assertCreated();

        $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
        $this->assertBalanceIs('1500', $account);
    }
}
