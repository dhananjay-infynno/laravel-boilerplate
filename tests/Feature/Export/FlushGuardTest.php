<?php

declare(strict_types = 1);

namespace Tests\Feature\Export;

use Tests\TestCase;
use App\Models\Entry;
use App\Models\Export;
use App\Support\Money;
use App\Models\FlushLog;
use App\Enums\ExportStatus;
use App\Services\FlushService;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesLedgerFixtures;
use Tests\Support\AssertsLedgerIntegrity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Exceptions\Domain\FlushNotAllowedException;

/**
 * The flush guards.
 *
 * Flush permanently deletes a user's entire transaction history. There is no
 * undo. Each test below removes ONE precondition and asserts the operation is
 * refused — because the only acceptable failure mode here is refusing to run.
 */
final class FlushGuardTest extends TestCase
{
    use AssertsLedgerIntegrity, CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
        Storage::fake('local');
    }

    /* ------------------------------------------------------- happy path */

    #[Test]
    public function it_deletes_entries_and_carries_the_balance_forward(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');

        $this->credit($user, $account, '500');
        $this->debit($user, $account, '200');
        $this->assertBalanceIs('1300', $account);

        $export = $this->completedExport((int) $user->id);

        $log = app(FlushService::class)->flush($user, $export);

        // The entries are gone…
        $this->assertSame(0, Entry::query()->where('user_id', $user->id)->count());
        $this->assertSame(2, (int) $log->entries_deleted);

        /*
         * …but the MONEY IS NOT. The closing balance became the new opening
         * balance, so the ledger still reconciles with zero entries. Users
         * reliably assume "clear" means "zero everything"; this is the
         * assertion that proves it does not.
         */
        $account->refresh();
        $this->assertTrue(Money::equals('1300', (string) $account->current_balance));
        $this->assertTrue(Money::equals('1300', (string) $account->opening_balance));

        $this->assertLedgerIsConsistent((int) $user->id);
    }

    #[Test]
    public function it_records_what_was_destroyed(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->credit($user, $account, '500');

        $export = $this->completedExport((int) $user->id);

        app(FlushService::class)->flush($user, $export);

        // If a user ever disputes what happened, this is the only remaining
        // record — so it must exist and must carry the before-state.
        $log = FlushLog::query()->where('user_id', $user->id)->firstOrFail();

        $this->assertSame(1, (int) $log->entries_deleted);
        $this->assertSame(1, (int) $log->accounts_affected);
        $this->assertNotEmpty($log->snapshot);
        $this->assertTrue(Money::equals('1500', (string) $log->total_balance_carried));
    }

    /* ----------------------------------------------------------- guards */

    #[Test]
    public function it_refuses_without_a_completed_export(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->credit($user, $account, '500');

        $export = $this->completedExport((int) $user->id, ['status' => ExportStatus::Processing]);

        $this->expectException(FlushNotAllowedException::class);

        try {
            app(FlushService::class)->flush($user, $export);
        } finally {
            // Nothing may have been deleted on the way to the exception.
            $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
        }
    }

    #[Test]
    public function it_refuses_when_the_export_file_is_missing(): void
    {
        /*
         * The record can say "completed" while the file has been purged, moved
         * or never written. The promise is "export THEN flush", and a promise
         * resting on a file that is not there is not a promise.
         */
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->credit($user, $account, '500');

        $export = $this->completedExport((int) $user->id);
        Storage::disk('local')->delete((string) $export->file_path);

        $this->expectException(FlushNotAllowedException::class);

        try {
            app(FlushService::class)->flush($user, $export);
        } finally {
            $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
        }
    }

    #[Test]
    public function it_refuses_a_partial_export(): void
    {
        /*
         * THE ONE THAT DESTROYS DATA IF IT IS MISSING.
         *
         * Export "January only", then flush everything, and eleven months are
         * deleted that were never written to any file. The export must cover
         * what is being deleted.
         */
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->credit($user, $account, '500');

        $export = $this->completedExport((int) $user->id, [
            'type' => 'date_range',
            'filters' => ['date_from' => '2026-01-01', 'date_to' => '2026-01-31'],
        ]);

        $this->expectException(FlushNotAllowedException::class);

        try {
            app(FlushService::class)->flush($user, $export);
        } finally {
            $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
        }
    }

    #[Test]
    public function it_refuses_an_account_filtered_export(): void
    {
        $user = $this->makeUser();
        $a = $this->makeAccount($user, '1000');
        $b = $this->makeAccount($user, '2000');
        $this->credit($user, $a, '100');
        $this->credit($user, $b, '100');

        $export = $this->completedExport((int) $user->id, [
            'filters' => ['account_uuid' => (string) $a->uuid],
        ]);

        $this->expectException(FlushNotAllowedException::class);

        try {
            app(FlushService::class)->flush($user, $export);
        } finally {
            $this->assertSame(2, Entry::query()->where('user_id', $user->id)->count());
        }
    }

    #[Test]
    public function it_refuses_when_entries_were_added_after_the_export(): void
    {
        /*
         * A stale export does not authorise deletion. Anything recorded since
         * it was taken is not in the file, and flushing would destroy it with
         * no copy anywhere.
         */
        [$user, $account] = $this->makeUserWithAccount('1000');

        $export = $this->completedExport((int) $user->id, ['created_at' => now()->subHour()]);

        // Recorded AFTER the export was taken.
        $this->credit($user, $account, '500');

        $this->expectException(FlushNotAllowedException::class);

        try {
            app(FlushService::class)->flush($user, $export);
        } finally {
            $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
        }
    }

    #[Test]
    public function it_refuses_another_users_export(): void
    {
        [$alice, $aliceAccount] = $this->makeUserWithAccount('1000');
        $this->credit($alice, $aliceAccount, '500');

        $bob = $this->makeUser();
        $bobsExport = $this->completedExport((int) $bob->id);

        $this->expectException(FlushNotAllowedException::class);

        try {
            app(FlushService::class)->flush($alice, $bobsExport);
        } finally {
            $this->assertSame(1, Entry::query()->where('user_id', $alice->id)->count());
        }
    }

    /* ---------------------------------------------------- HTTP surface */

    #[Test]
    public function the_endpoint_requires_the_account_password(): void
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->credit($user, $account, '500');
        $export = $this->completedExport((int) $user->id);

        $this->setUpPassport();
        $this->actingAsUser($user);

        $this->postJson('/api/v1/data/flush', [
            'export_uuid' => (string) $export->uuid,
            'current_password' => 'wrong-password',
            'confirmation' => 'DELETE',
        ])->assertStatus(422);

        $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
    }

    #[Test]
    public function the_endpoint_requires_the_typed_confirmation(): void
    {
        // Typed, not tapped. A destructive action must never be one gesture away.
        [$user, $account] = $this->makeUserWithAccount('1000');
        $this->credit($user, $account, '500');
        $export = $this->completedExport((int) $user->id);

        $this->setUpPassport();
        $this->actingAsUser($user);

        $this->postJson('/api/v1/data/flush', [
            'export_uuid' => (string) $export->uuid,
            'current_password' => \Database\Factories\UserFactory::PASSWORD,
            'confirmation' => 'yes',
        ])->assertStatus(422);

        $this->assertSame(1, Entry::query()->where('user_id', $user->id)->count());
    }

    /**
     * A completed export with a real file behind it — the happy path.
     */
    private function completedExport(int $userId, array $overrides = []): Export
    {
        $path = "exports/{$userId}/test.xlsx";
        Storage::disk('local')->put($path, 'fake export contents');

        // forceCreate: callers may back-date `created_at`, which the model
        // rightly does not allow through mass assignment.
        return Export::query()->forceCreate(array_merge([
            'user_id' => $userId,
            'type' => 'full',
            'format' => 'xlsx',
            'filters' => [],
            'status' => ExportStatus::Completed,
            'file_path' => $path,
            'row_count' => 3,
            'expires_at' => now()->addDays(7),
        ], $overrides));
    }
}
