<?php

declare(strict_types = 1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * FinTrack has no referral programme.
 *
 * A `referrals` table and `users.referred_by_user_id` were created early on
 * for one that was never built — signup accepted a code and threw it away.
 * Both are removed. Fresh installs never create them (the original migrations
 * no longer do); this cleans up a database that ran those migrations before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('referrals');

        if (Schema::hasColumn('users', 'referred_by_user_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropForeign('fk_users_referred_by');
                $table->dropColumn('referred_by_user_id');
            });
        }
    }

    public function down(): void {}
};
