<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Carries out the deletion the customer was promised.
 *
 * ── The promise that was not being kept ─────────────────────────────────────
 *
 * `AccountDeletionController` tells the customer, in the app, that their
 * account "will be permanently deleted in 30 days". It then suspends them and
 * logs a TODO. Nothing purged anything: `system:hard-delete-data` is commented
 * out of the schedule, and it operates on `onlyTrashed()` rows — these accounts
 * are suspended, not soft-deleted, so it would never have found them even if
 * it were running.
 *
 * Under the DPDP Act and GDPR that is an erasure request that was acknowledged
 * and not performed.
 *
 * ── The ledger goes. The invoices stay. ────────────────────────────────────
 *
 * Their books, accounts, balances and sessions are destroyed outright — that is
 * the personal data they asked us to get rid of.
 *
 * Invoices are kept, and deliberately. They are the seller's own accounting
 * records, which have to be retained for years after the fact; a customer's
 * right to erasure does not extend to deleting them. The invoices already carry
 * a billing-name snapshot taken at issue time, so they stay readable after the
 * account behind them is anonymised.
 *
 * ── The user row is ANONYMISED, not dropped ────────────────────────────────
 *
 * Deleting it would break foreign keys that must survive: `admin_audit_logs`
 * is `restrictOnDelete` by design, and invoices reference the account. So the
 * row is stripped of everything that identifies a person — email, names,
 * phone, billing address, password — and left as a tombstone. That is
 * the standard answer when records must be retained for legal reasons, and it
 * satisfies erasure: what remains identifies nobody.
 */
final class PurgeDeletedAccounts extends Command
{
    protected $signature = 'accounts:purge {--dry-run : List what would be purged and change nothing}';

    protected $description = 'Permanently erase accounts whose 30-day deletion grace period has passed';

    /** Matches `AccountDeletionController::GRACE_DAYS`. */
    private const GRACE_DAYS = 30;

    /**
     * Wiped completely, in this order.
     *
     * Children before parents — `entry_balances` references `entries`, which
     * reference `accounts`. Deleting an account first would either fail on the
     * constraint or cascade in an order nobody chose.
     *
     * @var list<string>
     */
    private const PURGE_TABLES = [
        'entry_balances',
        'daily_account_summaries',
        // Before `entries` (they reference entries) and before `parties`.
        'party_transactions',
        'entry_attachments',
        'entries',
        // Names and phone numbers of the customer's own customers — third
        // parties' personal data, so it goes with the account.
        'parties',
        // Only the customer's own categories: system ones have user_id NULL.
        'categories',
        'accounts',
        'user_sequences',
        'user_settings',
        'user_devices',
        'push_tokens',
        'user_sessions',
        'user_otps',
        'notifications',
        'exports',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = Carbon::now()->subDays(self::GRACE_DAYS);

        $users = User::query()
            ->withTrashed()
            ->whereNotNull('deletion_requested_at')
            ->where('deletion_requested_at', '<=', $cutoff)
            /*
             * Already done? Skip.
             *
             * The tombstone keeps `deletion_requested_at` so the record of
             * when it happened survives, so without this the command would
             * re-purge the same rows every night — harmless but noisy, and it
             * would re-log a deletion that happened months ago.
             */
            ->where('email', 'not like', 'deleted-%@deleted.invalid')
            ->get();

        if ($users->isEmpty()) {
            $this->info('Nothing to purge.');

            return self::SUCCESS;
        }

        $this->line(
            $dryRun
                ? "Dry run — {$users->count()} account(s) past the {$cutoff->format('d-m-Y')} cutoff:"
                : "Purging {$users->count()} account(s) requested before {$cutoff->format('d-m-Y')}:"
        );

        foreach ($users as $user) {
            $this->line("  • {$user->email} (requested {$user->deletion_requested_at?->format('d-m-Y')})");

            if ($dryRun) {
                continue;
            }

            try {
                $this->purge($user);
                $this->line('    erased');
            } catch (Throwable $exception) {
                /*
                 * One failure must not stop the rest.
                 *
                 * These run unattended overnight. An account with an unusual
                 * FK state should not mean that nobody else's deletion request
                 * is honoured tonight, or for every night after.
                 */
                Log::error('Account purge failed.', [
                    'user_id' => $user->id,
                    'message' => $exception->getMessage(),
                ]);

                $this->error("    failed: {$exception->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function purge(User $user): void
    {
        // Receipt files live on disk, not in the tables below.
        app(\App\Services\AttachmentService::class)->deleteAllFilesFor($user);

        DB::transaction(function () use ($user): void {
            foreach (self::PURGE_TABLES as $table) {
                // Guarded: this list spans features that may not exist in every
                // deployment, and a missing table must not abort an erasure.
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'user_id')) {
                    DB::table($table)->where('user_id', $user->id)->delete();
                }
            }

            /*
             * The tombstone.
             *
             * A unique, non-routable address so the unique index still holds
             * and no mail can ever be sent to it. `@deleted.invalid` uses the
             * reserved `.invalid` TLD, which by RFC 2606 can never resolve.
             */
            $user->forceFill([
                'first_name' => 'Deleted',
                'last_name' => 'account',
                'username' => null,
                'email' => 'deleted-'.$user->uuid.'@deleted.invalid',
                'mobile_no' => null,
                'country_code' => null,
                'phone' => null,
                'phone_verified_at' => null,
                'email_verified_at' => null,
                // Not blank: a blank hash can match nothing, but a random one
                // cannot be reasoned about at all, which is the safer property.
                'password' => Str::password(40),
                'remember_token' => null,
                'app_pin_hash' => null,
                'current_session_id' => null,
                'last_login_ip' => null,
                // Billing identity. Invoices keep their own snapshot.
                'billing_name' => null,
                'billing_address' => null,
                'billing_city' => null,
                'billing_postal_code' => null,
                'is_suspended' => true,
                'suspended_reason' => 'deleted',
            ])->save();

            // Roles carry no personal data but they do carry access. An
            // anonymised row should not still be staff.
            $user->syncRoles([]);
        });

        Log::info('Account purged after grace period.', [
            'user_id' => $user->id,
            'uuid' => $user->uuid,
        ]);
    }
}
