<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who did what to whose account.
 *
 * ── Why this exists before the admin UI does ────────────────────────────────
 *
 * The admin API can suspend an account, which locks a person out of their own
 * financial records. Until now that was a bare `$user->update()` with nothing
 * recording who called it — and the route was reachable by any signed-in
 * customer, so "who" was not even answerable in principle.
 *
 * An admin panel without an audit trail is a liability rather than a tool: the
 * first time a customer asks why they were locked out, or a staff account is
 * compromised, the only honest answer is "we don't know". Under the DPDP Act
 * this is also the record that shows access to personal data was accountable.
 *
 * ── Deliberately append-only ────────────────────────────────────────────────
 *
 * No `updated_at`, no soft delete, nothing in the app ever writes to a row
 * twice. A log an administrator can quietly edit is not a log.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Clear up after a half-finished run.
         *
         * MySQL DDL is NOT transactional. If a migration creates a table and
         * then fails on a later statement — an index, a foreign key, a dropped
         * connection, someone hitting Ctrl+C — the table survives and the
         * `migrations` row is never written. The next `php artisan migrate`
         * then dies with:
         *
         *     SQLSTATE[42S01]: Base table or view already exists: 1050
         *
         * and stays stuck there forever, because every attempt fails at the
         * same first statement. That is what happened here.
         *
         * An EMPTY table is debris from that: nothing has ever written to it,
         * so dropping it and starting again loses nothing. A table with rows in
         * it is real audit history, and a migration must never delete that — so
         * that case is left exactly alone and treated as already applied.
         */
        if (Schema::hasTable('admin_audit_logs')) {
            if (DB::table('admin_audit_logs')->exists()) {
                return;
            }

            Schema::drop('admin_audit_logs');
        }

        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->char('uuid', 36)->unique();

            /*
             * The staff member. NOT nullable: an unattributed entry is the one
             * kind this table must never contain.
             *
             * `restrictOnDelete` rather than cascade — deleting a staff account
             * must not erase what they did. If someone genuinely has to go,
             * their log entries have to be dealt with as a deliberate act.
             */
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();

            /** e.g. `user.suspended`, `user.restored`, `settings.updated`. */
            $table->string('action', 64);

            /*
             * The affected record, polymorphic and nullable.
             *
             * Nullable because some actions have no single subject — a settings
             * change applies to everyone. Indexed together so "everything ever
             * done to this account" is one lookup, which is the question
             * actually asked when a customer complains.
             */
            $table->nullableMorphs('subject');

            /** Whatever the action needs to be understood later: reason, before/after. */
            $table->json('context')->nullable();

            /*
             * Where from. Useful when a staff account is compromised and the
             * question is which actions were the attacker's.
             */
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['actor_id', 'created_at'], 'idx_audit_actor_time');
            $table->index('created_at', 'idx_audit_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
    }
};
