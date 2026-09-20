<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the "expires in 24 hours" warning was sent for a pending transfer.
 *
 * ── Why a column and not the cache ──────────────────────────────────────────
 *
 * `transfers:notify-expiring` runs hourly against a one-hour window, so a
 * transfer should cross that window exactly once. Should. A missed run — a
 * deploy, a restarted worker — lets one slip through unwarned, and an overlap
 * sends it twice.
 *
 * Twice is the one that matters: telling someone about their money a second
 * time makes them check whether there are two transfers. So the send is
 * recorded durably. The cache would lose it on a flush, which is a thing that
 * happens on every deploy.
 *
 * ── Nullable, no index, no default ──────────────────────────────────────────
 *
 * `entries` is the hottest table in the product. This column is read only by an
 * hourly command that has already narrowed to a one-hour band on `expires_at`,
 * so an index would cost every insert to save nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table): void {
            $table->timestamp('expiry_warned_at')
                ->nullable()
                ->after('responded_at')
                ->comment('External transfers only: when the 24h warning was sent');
        });
    }

    public function down(): void
    {
        Schema::table('entries', function (Blueprint $table): void {
            $table->dropColumn('expiry_warned_at');
        });
    }
};
