<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Entry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AssertsLedgerIntegrity;
use Tests\Support\CreatesLedgerFixtures;
use Tests\TestCase;

/**
 * Cross-tenant isolation.
 *
 * The most common real-world API vulnerability is not an exotic exploit, it is
 * an authenticated user changing a UUID in a URL and getting somebody else's
 * data. In a cashbook that means one person reading another's complete
 * finances.
 *
 * Every one of these tests takes two real users, has Alice authenticate, and
 * points her at Bob's resources.
 */
final class CrossUserAccessTest extends TestCase
{
    use AssertsLedgerIntegrity, CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
        $this->setUpPassport();
    }

    /* ------------------------------------------------------------ reads */

    #[Test]
    public function a_user_cannot_read_another_users_account(): void
    {
        [$alice] = $this->makeUserWithAccount('1000');
        [$bob, $bobAccount] = $this->makeUserWithAccount('9999');

        $this->actingAsUser($alice);

        $response = $this->getJson("/api/v1/accounts/{$bobAccount->uuid}");

        // 403 or 404 both acceptable; 200 is not.
        $this->assertContains($response->status(), [403, 404], 'Alice read Bob\'s account.');
        $response->assertJsonMissing(['current_balance' => '9999.0000']);
    }

    #[Test]
    public function a_user_cannot_read_another_users_entry(): void
    {
        $alice = $this->makeUser();
        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');

        $entry = $this->credit($bob, $bobAccount, '1234.56')['entry'];

        $this->actingAsUser($alice);

        $response = $this->getJson("/api/v1/entries/{$entry->uuid}");

        $this->assertContains($response->status(), [403, 404]);
    }

    #[Test]
    public function the_entries_list_never_contains_another_users_rows(): void
    {
        $alice = $this->makeUser();
        $aliceAccount = $this->makeAccount($alice, '1000');
        $this->credit($alice, $aliceAccount, '111');

        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');
        $this->credit($bob, $bobAccount, '999');

        $this->actingAsUser($alice);

        $response = $this->getJson('/api/v1/entries')->assertOk();

        $amounts = collect($response->json('data'))->pluck('amount')->all();

        $this->assertNotEmpty($amounts, 'Alice should see her own entry.');
        foreach ($amounts as $amount) {
            $this->assertStringNotContainsString('999', (string) $amount, "Bob's entry leaked into Alice's list.");
        }
    }

    #[Test]
    public function filtering_by_another_users_account_uuid_returns_nothing_not_an_error(): void
    {
        /*
         * An EMPTY LIST, not a 403.
         *
         * A 403 would confirm the uuid exists and belongs to someone — turning
         * the filter into an oracle an attacker can walk. An empty result is
         * indistinguishable from a uuid that never existed.
         */
        $alice = $this->makeUser();
        $aliceAccount = $this->makeAccount($alice, '1000');
        $this->credit($alice, $aliceAccount, '111');

        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');
        $this->credit($bob, $bobAccount, '999');

        $this->actingAsUser($alice);

        $response = $this->getJson("/api/v1/entries?filter[account_uuid]={$bobAccount->uuid}")->assertOk();

        $this->assertSame([], $response->json('data'));
    }

    /* ----------------------------------------------------------- writes */

    #[Test]
    public function a_user_cannot_post_an_entry_into_another_users_account(): void
    {
        /*
         * The payload attack, not the URL one. The account uuid arrives in the
         * BODY, so route-model binding never sees it — resolution has to be
         * scoped to the caller inside the FormRequest, and this proves it is.
         */
        $alice = $this->makeUser();
        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');

        $this->actingAsUser($alice);

        $response = $this->withHeader('Idempotency-Key', (string) \Illuminate\Support\Str::uuid())
            ->postJson('/api/v1/entries', [
                'type' => 'CREDIT_ENTRY',
                'entry_date' => now()->toDateString(),
                'amount' => '1000000',
                'to_account_uuid' => $bobAccount->uuid,
            ]);

        $this->assertContains($response->status(), [403, 404, 422]);

        $this->assertBalanceIs('5000', $bobAccount);
        $this->assertSame(0, Entry::query()->where('user_id', $bob->id)->count());
    }

    #[Test]
    public function a_user_cannot_transfer_out_of_another_users_account(): void
    {
        $alice = $this->makeUser();
        $aliceAccount = $this->makeAccount($alice, '0');

        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');

        $this->actingAsUser($alice);

        $response = $this->withHeader('Idempotency-Key', (string) \Illuminate\Support\Str::uuid())
            ->postJson('/api/v1/entries', [
                'type' => 'ACCOUNT_TO_ACCOUNT',
                'entry_date' => now()->toDateString(),
                'amount' => '5000',
                'from_account_uuid' => $bobAccount->uuid,
                'to_account_uuid' => $aliceAccount->uuid,
            ]);

        $this->assertContains($response->status(), [403, 404, 422]);

        $this->assertBalanceIs('5000', $bobAccount);
        $this->assertBalanceIs('0', $aliceAccount);
    }

    #[Test]
    public function a_user_cannot_delete_another_users_entry(): void
    {
        $alice = $this->makeUser();
        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');

        $entry = $this->credit($bob, $bobAccount, '750')['entry'];

        $this->actingAsUser($alice);

        $response = $this->deleteJson("/api/v1/entries/{$entry->uuid}");

        $this->assertContains($response->status(), [403, 404]);

        $this->assertNotNull(Entry::query()->find($entry->id), "Alice deleted Bob's entry.");
        $this->assertBalanceIs('5750', $bobAccount);
    }

    #[Test]
    public function a_user_cannot_update_another_users_account(): void
    {
        $alice = $this->makeUser();
        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');

        $this->actingAsUser($alice);

        $response = $this->patchJson("/api/v1/accounts/{$bobAccount->uuid}", ['name' => 'Hijacked']);

        $this->assertContains($response->status(), [403, 404]);
        $this->assertNotSame('Hijacked', $bobAccount->refresh()->name);
    }

    /* ------------------------------------------------------- exhaustive */

    #[Test]
    #[DataProvider('protectedReadRoutes')]
    public function every_single_resource_read_is_scoped_to_its_owner(string $template): void
    {
        $alice = $this->makeUser();
        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');
        $entry = $this->credit($bob, $bobAccount, '100')['entry'];

        $url = str_replace(
            ['{account}', '{entry}'],
            [(string) $bobAccount->uuid, (string) $entry->uuid],
            $template,
        );

        $this->actingAsUser($alice);

        $response = $this->getJson($url);

        $this->assertContains(
            $response->status(),
            [403, 404],
            "{$url} returned {$response->status()} — Bob's data is reachable by Alice.",
        );
    }

    /** @return array<string, array{string}> */
    public static function protectedReadRoutes(): array
    {
        return [
            'account detail' => ['/api/v1/accounts/{account}'],
            'entry detail' => ['/api/v1/entries/{entry}'],
        ];
    }

    /* ------------------------------------------------------ unauth'd */

    #[Test]
    public function unauthenticated_requests_are_refused(): void
    {
        [$bob, $bobAccount] = $this->makeUserWithAccount('5000');

        $this->getJson("/api/v1/accounts/{$bobAccount->uuid}")->assertStatus(401);
        $this->getJson('/api/v1/entries')->assertStatus(401);
        $this->getJson('/api/v1/me')->assertStatus(401);
    }
}
