<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the customer asked to be deleted.
 *
 * ── Why a column, and not `updated_at` ──────────────────────────────────────
 *
 * The 30-day clock has to start at the request and never move. `updated_at` is
 * bumped by anything that writes to the row — a webhook, a subscription state
 * change, an admin looking at the account — so a purge keyed on it would
 * silently restart the countdown, and an account requested for deletion in
 * January could still be sitting there in June.
 *
 * ── Why not `deleted_at` ────────────────────────────────────────────────────
 *
 * `users` soft-deletes, and `deleted_at` already means something else here:
 * rows removed by an admin or by the boilerplate's own tooling. Deletion
 * REQUESTED and deletion PERFORMED are different states — the first is
 * reversible by support, the second is not — and collapsing them into one
 * column makes "has this person asked to leave" unanswerable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'deletion_requested_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('deletion_requested_at')->nullable()->after('suspended_reason');

            // The purge scans for "requested, and old enough". Without this it
            // is a full table scan every night, forever.
            $table->index('deletion_requested_at', 'idx_users_deletion_requested');
        });

        /*
         * Backfill anybody already waiting.
         *
         * `AccountDeletionController` has been setting `suspended_reason =
         * 'deletion_requested'` since it was written, with nothing to act on
         * it. Those accounts have been told they would be erased in 30 days.
         * Dating them from now rather than from their original request is the
         * cautious direction: it gives a real person another 30 days to notice
         * and ask for the account back, instead of purging a backlog the
         * moment the scheduler first runs.
         */
        DB::table('users')
            ->where('suspended_reason', 'deletion_requested')
            ->whereNull('deletion_requested_at')
            ->update(['deletion_requested_at' => now()]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'deletion_requested_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex('idx_users_deletion_requested');
            $table->dropColumn('deletion_requested_at');
        });
    }
};
