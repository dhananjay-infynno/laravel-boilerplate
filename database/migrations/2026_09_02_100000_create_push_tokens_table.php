<?php

declare(strict_types=1);

use App\Enums\PushPlatform;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FCM registration tokens.
 *
 * ── Why a new table rather than `user_devices` ──────────────────────────────
 *
 * `user_devices` is the boilerplate's, keyed on `onesignal_player_id`, and it
 * carries one row per device with no notion of a token going stale. An FCM
 * token is a different thing: it rotates on its own — app reinstall, cache
 * clear, a browser revoking permission — and the server MUST prune the dead
 * ones or every send accumulates failures against tokens nobody owns.
 *
 * ── ONE ROW PER TOKEN, not per device ───────────────────────────────────────
 *
 * A person legitimately has several: a phone, a laptop at work, a laptop at
 * home. All of them should buzz when a transfer needs answering. Keying on
 * device would mean the second browser silently replaced the first.
 *
 * `token` is unique GLOBALLY, not per user. If two accounts sign in on one
 * browser, FCM issues the same token for both — and the second registration
 * must MOVE it, not duplicate it, or the first user keeps receiving the
 * second user's notifications. That is a data leak, not a bug.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            /*
             * FCM tokens are long — currently ~163 chars but Google has never
             * committed to a maximum. 512 leaves room; a `text` column could
             * not carry the unique index this table depends on.
             */
            $table->string('token', 512)->unique();

            $table->string('platform', 10)->comment('See App\\Enums\\PushPlatform');

            /** Shown in Settings so a person can tell which device is which. */
            $table->string('device_name', 120)->nullable();

            /*
             * Set when FCM tells us the token is dead (UNREGISTERED or
             * INVALID_ARGUMENT). The row is kept rather than deleted so a
             * support question — "why did I stop getting these?" — has an
             * answer. `PurgePushTokens` clears them out after 30 days.
             */
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_reason', 60)->nullable();

            /** Bumped on every successful send, so dormant tokens are visible. */
            $table->timestamp('last_used_at')->nullable();

            $table->timestamps();

            // The send path: every live token for one user.
            $table->index(['user_id', 'failed_at'], 'idx_push_tokens_user_live');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_tokens');
    }
};
