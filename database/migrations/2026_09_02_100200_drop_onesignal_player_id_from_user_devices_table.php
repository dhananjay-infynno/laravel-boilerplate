<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drop the last OneSignal remnant.
 *
 * The boilerplate shipped with OneSignal half-wired: a notification channel, a
 * `POST /onesignal-player-id` route, and this column. Nothing ever wrote to it.
 * The channel and the route are gone; this is the column.
 *
 * ── Why bother removing a column nobody reads ───────────────────────────────
 *
 * Because `push_tokens` now exists, and two places to store a push identifier
 * is an invitation. The next person to add a notification finds this column
 * first — it is on `user_devices`, which is where you would look — writes to
 * it, and spends an afternoon working out why nothing arrives. A dead column
 * is not neutral; it is a wrong answer sitting where the right one should be.
 *
 * ── Guarded, because this may already be gone ───────────────────────────────
 *
 * `hasColumn` rather than a bare `dropColumn`: the column is created by an
 * older migration in this repo, and a database built from a partial history
 * may not have it. A migration that fails halfway leaves the batch in a state
 * that has to be unpicked by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('user_devices', 'onesignal_player_id')) {
            return;
        }

        Schema::table('user_devices', function (Blueprint $table): void {
            $table->dropColumn('onesignal_player_id');
        });
    }

    /**
     * Reversible, but only structurally.
     *
     * The values are not coming back, and nothing would read them if they did.
     * This exists so `migrate:rollback` does not fail, not because rolling back
     * restores anything meaningful.
     */
    public function down(): void
    {
        if (Schema::hasColumn('user_devices', 'onesignal_player_id')) {
            return;
        }

        Schema::table('user_devices', function (Blueprint $table): void {
            $table->string('onesignal_player_id')->nullable()->after('user_id');
        });
    }
};
