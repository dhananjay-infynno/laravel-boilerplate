<?php

declare(strict_types=1);

namespace Tests\Support;

use App\DataObjects\CreateEntryData;
use App\Enums\EntryType;
use App\Enums\SubscriptionStatus;
use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\EntitlementService;
use App\Services\EntryService;
use Laravel\Passport\Passport;

/**
 * Fixture builders.
 *
 * Deliberately thin. These create the SAME rows the application would, through
 * the real services where it matters — a fixture that inserts entries directly
 * would bypass EntryService and the tests would pass while the thing they exist
 * to protect was broken.
 */
trait CreatesLedgerFixtures
{
    /**
     * A user who can actually write: verified, settings row, active trial.
     *
     * Without the subscription row `EnsureCanWrite` returns 402 on every
     * mutating request, and every feature test fails for a reason unrelated to
     * what it is testing.
     */
    protected function makeUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);

        // UserObserver normally creates this on registration; factories bypass
        // the observer, so anything reading `$user->settings` would get null.
        UserSetting::query()->firstOrCreate(['user_id' => $user->id], []);

        $this->giveActiveTrial($user);

        return $user->refresh();
    }

    /** A verified user with a live trial and one main account holding `$balance`. */
    protected function makeUserWithAccount(string $balance = '10000.0000'): array
    {
        $user = $this->makeUser();

        $account = Account::factory()
            ->for($user)
            ->main()
            ->balance($balance)
            ->create();

        return [$user, $account];
    }

    protected function makeAccount(User $user, string $balance = '0.0000', array $attributes = []): Account
    {
        return Account::factory()
            ->for($user)
            ->balance($balance)
            ->create($attributes);
    }

    /**
     * Attach a trialing subscription and bust the entitlement cache.
     *
     * The cache bust is not optional: `EntitlementService` caches for 15
     * minutes, so a test that creates a user and immediately calls the API
     * would otherwise be answered from a cache entry written before the
     * subscription existed.
     */
    protected function giveActiveTrial(User $user): Subscription
    {
        $plan = Plan::query()->where('code', 'trial')->first()
            ?? Plan::query()->where('is_active', true)->orderBy('sort_order')->firstOrFail();

        $subscription = Subscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Trialing,
            'trial_ends_at' => now()->addDays(30),
        ]);

        $user->forceFill(['trial_ends_at' => now()->addDays(30)])->save();

        app(EntitlementService::class)->forget((int) $user->id);

        return $subscription;
    }

    /** Authenticate as a user for API calls. */
    protected function actingAsUser(User $user): User
    {
        Passport::actingAs($user, ['*'], 'api');

        return $user;
    }

    /**
     * Create an entry through the REAL service.
     *
     * Never `Entry::create()` in a test that cares about balances: that skips
     * the locking, the serial allocation and the balance snapshot, so the
     * fixture would be inconsistent in exactly the way the assertions look for.
     */
    protected function createEntry(
        User $user,
        EntryType $type,
        string $amount,
        ?Account $from = null,
        ?Account $to = null,
        ?string $date = null,
    ): array {
        return app(EntryService::class)->create(new CreateEntryData(
            userId: (int) $user->id,
            type: $type,
            amount: $amount,
            entryDate: $date ?? now()->toDateString(),
            fromAccountId: $from?->id,
            toAccountId: $to?->id,
        ));
    }

    protected function credit(User $user, Account $account, string $amount, ?string $date = null): array
    {
        return $this->createEntry($user, EntryType::CreditEntry, $amount, to: $account, date: $date);
    }

    protected function debit(User $user, Account $account, string $amount, ?string $date = null): array
    {
        return $this->createEntry($user, EntryType::DebitEntry, $amount, from: $account, date: $date);
    }

    protected function transfer(User $user, Account $from, Account $to, string $amount, ?string $date = null): array
    {
        return $this->createEntry($user, EntryType::AccountToAccount, $amount, from: $from, to: $to, date: $date);
    }
}
