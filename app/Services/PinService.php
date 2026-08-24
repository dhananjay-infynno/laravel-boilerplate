<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\Domain\InvalidCredentialsException;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * The in-app lock code — `docs/00-MASTER-PLAN.md` §4.8.
 *
 * A convenience lock over an already-authenticated session, not an
 * authentication factor. It still guards a financial ledger, so:
 *
 *   - bcrypt-hashed, never stored or logged in the clear
 *   - trivial codes refused
 *   - setting or removing requires the ACCOUNT password, so someone who picks
 *     up an unlocked phone cannot quietly change the lock
 *   - verification is throttled at the route (5/min). THAT is the real control
 *     — a 4-digit code on an unthrottled endpoint falls in minutes.
 */
final readonly class PinService
{
    /** Sequences and repeats that offer no protection at all. */
    private const FORBIDDEN = [
        '0000', '1111', '2222', '3333', '4444', '5555', '6666', '7777', '8888', '9999',
        '1234', '4321', '0123', '9876', '1122', '1212',
        '000000', '111111', '123456', '654321', '123123', '112233', '121212',
    ];

    public function set(User $user, string $pin, string $currentPassword): void
    {
        $this->assertPassword($user, $currentPassword);

        $user->forceFill([
            'app_pin_hash' => Hash::make($pin),
            'pin_enabled' => true,
        ])->save();
    }

    public function verify(User $user, string $pin): bool
    {
        if (! is_string($user->app_pin_hash) || $user->app_pin_hash === '') {
            return false;
        }

        return Hash::check($pin, $user->app_pin_hash);
    }

    public function remove(User $user, string $currentPassword): void
    {
        $this->assertPassword($user, $currentPassword);

        $user->forceFill([
            'app_pin_hash' => null,
            'pin_enabled' => false,
            // Biometric unlock is a shortcut PAST the PIN, not a replacement
            // for it. Leaving it on with no PIN behind it means a failed
            // fingerprint has no fallback.
            'biometric_enabled' => false,
        ])->save();

        /*
         * Clear the lock-on-open flag too.
         *
         * Without this a user who removes their PIN keeps `require_pin_on_open`
         * set, so the app demands a code that no longer exists — locked out of
         * their own ledger with no way back short of reinstalling. The setting
         * is meaningless without a PIN, so removing one must remove the other.
         */
        $user->settings()->update([
            'require_pin_on_open' => false,
        ]);
    }

    public static function isForbidden(string $pin): bool
    {
        return in_array($pin, self::FORBIDDEN, true);
    }

    private function assertPassword(User $user, string $password): void
    {
        if (! Hash::check($password, (string) $user->password)) {
            throw new InvalidCredentialsException;
        }
    }
}
