<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One phone column.
 *
 * `users.mobile_no` came with the boilerplate; `users.phone` was added for
 * FinTrack, and for a while signup wrote one and the profile screen the other.
 * Everything now reads and writes `phone`. This copies `mobile_no` across for
 * anyone whose `phone` is still empty, so nobody's number disappears.
 *
 * `mobile_no` itself is left in place, unwritten — dropping a column holding
 * customer data is a separate, deliberate step once this has been live a while.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNotNull('mobile_no')
            ->where('mobile_no', '!=', '')
            ->where(fn ($q) => $q->whereNull('phone')->orWhere('phone', ''))
            ->orderBy('id')
            ->chunkById(500, function ($users): void {
                foreach ($users as $user) {
                    DB::table('users')->where('id', $user->id)->update([
                        // `phone` is varchar(20); `mobile_no` was 32.
                        'phone' => mb_substr(trim((string) $user->mobile_no), 0, 20),
                    ]);
                }
            });
    }

    /**
     * Nothing to undo: the copy cannot be told apart from a number typed into
     * `phone` directly, and `mobile_no` was never changed.
     */
    public function down(): void {}
};
