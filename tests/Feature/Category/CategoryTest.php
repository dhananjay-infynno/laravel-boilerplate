<?php

declare(strict_types = 1);

namespace Tests\Feature\Category;

use Tests\TestCase;
use App\Models\Category;
use Illuminate\Support\Str;
use Database\Seeders\PlanSeeder;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesLedgerFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Categories: the built-in set plus each customer's own, a filter on the
 * entries list, and the money-in / money-out-per-category report.
 */
final class CategoryTest extends TestCase
{
    use CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Plans only, not seedPlans(): that also runs CategorySeeder, and these
        // tests build their own built-in set with system() and assert on it
        // exactly. Starting a trial needs plans, not categories.
        $this->seed(PlanSeeder::class);
        $this->setUpPassport();
    }

    #[Test]
    public function the_list_has_the_built_in_set_and_only_your_own(): void
    {
        $this->system('Sales', 'credit');
        $mine = $this->makeUser();
        $theirs = $this->makeUser();
        Category::create(['user_id' => $theirs->id, 'name' => 'Their secret', 'type' => 'both']);

        $this->actingAsUser($mine);
        $this->postJson('/api/v1/categories', ['name' => 'Chai', 'type' => 'debit'])->assertCreated();

        $names = collect($this->getJson('/api/v1/categories')->assertOk()->json('data'))->pluck('name');

        $this->assertSame(['Sales', 'Chai'], $names->all());
    }

    #[Test]
    public function built_in_names_come_back_in_the_screen_language(): void
    {
        $this->system('Sales', 'credit');
        $this->actingAsUser($this->makeUser());

        $this->getJson('/api/v1/categories', ['X-Locale' => 'hi'])
            ->assertOk()
            ->assertJsonPath('data.0.name', 'बिक्री');
    }

    #[Test]
    public function built_in_categories_cannot_be_changed_and_others_are_invisible(): void
    {
        $sales = $this->system('Sales', 'credit');
        $theirs = Category::create(['user_id' => $this->makeUser()->id, 'name' => 'Theirs', 'type' => 'both']);

        $this->actingAsUser($this->makeUser());

        $this->patchJson("/api/v1/categories/{$sales->uuid}", ['name' => 'Mine now'])->assertForbidden();
        $this->deleteJson("/api/v1/categories/{$theirs->uuid}")->assertNotFound();
        $this->assertNotSoftDeleted($theirs);
    }

    #[Test]
    public function a_category_on_the_wrong_side_is_refused(): void
    {
        $sales = $this->system('Sales', 'credit');
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $this->postEntry([
            'type' => 'DEBIT_ENTRY',
            'amount' => '10',
            'from_account_uuid' => $account->uuid,
            'category_uuid' => $sales->uuid,
        ])->assertUnprocessable()->assertJsonValidationErrors('category_uuid');
    }

    #[Test]
    public function the_entries_list_filters_by_category_and_untagged(): void
    {
        $sales = $this->system('Sales', 'credit');
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $tagged = $this->postEntry([
            'type' => 'CREDIT_ENTRY', 'amount' => '100', 'to_account_uuid' => $account->uuid,
            'category_uuid' => $sales->uuid,
        ])->assertCreated()->json('data.entry.uuid');

        $untagged = $this->postEntry([
            'type' => 'CREDIT_ENTRY', 'amount' => '50', 'to_account_uuid' => $account->uuid,
        ])->assertCreated()->json('data.entry.uuid');

        $this->assertSame([$tagged], collect(
            $this->getJson("/api/v1/entries?filter[category_uuid]={$sales->uuid}")->assertOk()->json('data'),
        )->pluck('uuid')->all());

        $this->assertSame([$untagged], collect(
            $this->getJson('/api/v1/entries?filter[category_uuid]=none')->assertOk()->json('data'),
        )->pluck('uuid')->all());
    }

    #[Test]
    public function the_report_sums_in_and_out_per_category_and_skips_own_transfers(): void
    {
        $sales = $this->system('Sales', 'credit');
        $rent = $this->system('Rent', 'debit');
        [$user, $account] = $this->makeUserWithAccount('1000');
        $other = $this->makeAccount($user, '0');
        $this->actingAsUser($user);

        $this->postEntry(['type' => 'CREDIT_ENTRY', 'amount' => '300', 'to_account_uuid' => $account->uuid, 'category_uuid' => $sales->uuid])->assertCreated();
        $this->postEntry(['type' => 'CREDIT_ENTRY', 'amount' => '200', 'to_account_uuid' => $account->uuid, 'category_uuid' => $sales->uuid])->assertCreated();
        $this->postEntry(['type' => 'DEBIT_ENTRY', 'amount' => '150', 'from_account_uuid' => $account->uuid, 'category_uuid' => $rent->uuid])->assertCreated();
        $this->postEntry(['type' => 'DEBIT_ENTRY', 'amount' => '25', 'from_account_uuid' => $account->uuid])->assertCreated();
        // A move between your own accounts is neither income nor spending.
        $this->postEntry(['type' => 'ACCOUNT_TO_ACCOUNT', 'amount' => '100', 'from_account_uuid' => $account->uuid, 'to_account_uuid' => $other->uuid])->assertCreated();

        $today = now()->toDateString();
        $data = $this->getJson("/api/v1/reports/category?date_from={$today}&date_to={$today}")->assertOk()->json('data');

        $byName = collect($data['categories'])->keyBy(fn (array $row): string => $row['category']['name']);

        $this->assertSame('500.0000', $byName['Sales']['total_in']);
        $this->assertSame(2, $byName['Sales']['entry_count']);
        $this->assertSame('150.0000', $byName['Rent']['total_out']);
        $this->assertSame('25.0000', $byName[(string) __('category.uncategorised')]['total_out']);
        $this->assertCount(3, $data['categories']);

        $this->assertSame('500.0000', $data['totals'][0]['total_in']);
        $this->assertSame('175.0000', $data['totals'][0]['total_out']);
    }

    #[Test]
    public function a_deleted_category_still_names_old_entries(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->actingAsUser($user);

        $category = $this->postJson('/api/v1/categories', ['name' => 'Diwali stock', 'type' => 'debit'])
            ->assertCreated()->json('data');

        $entry = $this->postEntry([
            'type' => 'DEBIT_ENTRY', 'amount' => '40', 'from_account_uuid' => $account->uuid,
            'category_uuid' => $category['uuid'],
        ])->assertCreated()->json('data.entry.uuid');

        $this->deleteJson("/api/v1/categories/{$category['uuid']}")->assertOk();

        $this->getJson("/api/v1/entries/{$entry}")
            ->assertOk()
            ->assertJsonPath('data.category.name', 'Diwali stock');

        $this->assertNotContains('Diwali stock', collect($this->getJson('/api/v1/categories')->json('data'))->pluck('name')->all());
    }

    private function system(string $name, string $type): Category
    {
        return Category::create([
            'user_id' => null,
            'name' => $name,
            'type' => $type,
            'is_system' => true,
            'sort_order' => 1,
        ]);
    }

    private function postEntry(array $body): TestResponse
    {
        return $this->postJson('/api/v1/entries', $body + ['entry_date' => now()->toDateString()], [
            'Idempotency-Key' => (string) Str::uuid(),
        ]);
    }
}
