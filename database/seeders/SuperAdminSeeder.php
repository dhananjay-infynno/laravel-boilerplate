<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * The first account that can reach the admin area.
 *
 * ── Never a hardcoded password ──────────────────────────────────────────────
 *
 * The obvious version of this seeder is `'password' => 'password'` or
 * `'admin@admin.com' / 'admin123'`. That credential then exists on every
 * machine the repository is cloned to, gets copied into staging because staging
 * is seeded the same way, and is the first thing anybody scanning the internet
 * tries. It is the single most common way a small product gets owned.
 *
 * So: the password comes from `SUPER_ADMIN_PASSWORD`. If that is not set, a
 * strong random one is generated and PRINTED ONCE — it is never written to the
 * repository, and it is not recoverable afterwards, which is correct. In
 * production both the email and the password must be supplied explicitly; this
 * seeder refuses to invent either.
 *
 * ── Idempotent, and it never resets a password ─────────────────────────────
 *
 * `db:seed` runs on deploys. If this overwrote the password each time, every
 * deploy would silently lock the owner out — or worse, silently reset it to
 * something an old `.env` still holds. An existing account only has its ROLE
 * and verification re-asserted, which is the part that can be missing.
 */
class SuperAdminSeeder extends Seeder
{
    private const DEV_EMAIL = 'admin@fintrack.test';

    public function run(): void
    {
        /*
         * Checked up front, because this seeder is usually run on its own
         * (`db:seed --class=SuperAdminSeeder`) rather than through
         * DatabaseSeeder. Without the role, `assignRole` throws Spatie's
         * `RoleDoesNotExist`, which does not mention the seeder that creates it.
         */
        if (! Role::query()->where('name', RoleSeeder::SUPER_ADMIN)->where('guard_name', 'api')->exists()) {
            throw new RuntimeException(
                'The `super-admin` role does not exist yet. '
                .'Run `php artisan db:seed --class=PermissionSeeder` first.'
            );
        }

        $email = (string) (env('SUPER_ADMIN_EMAIL') ?: self::DEV_EMAIL);
        $password = env('SUPER_ADMIN_PASSWORD');
        $generated = false;

        if (app()->isProduction()) {
            /*
             * Production gets no defaults at all.
             *
             * A generated password printed into a deploy log is a password in a
             * log, and `admin@fintrack.test` in production is an account nobody
             * owns the domain for — so a password reset on it goes nowhere,
             * and it can never be recovered.
             */
            if (! env('SUPER_ADMIN_EMAIL') || ! $password) {
                throw new RuntimeException(
                    'Set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD before seeding in production.'
                );
            }
        }

        if (! $password) {
            // Random, not memorable. This is written down once by the person
            // running the seeder, then changed in the app.
            $password = Str::password(20);
            $generated = true;
        }

        $existing = User::query()->where('email', $email)->first();

        if ($existing instanceof User) {
            $this->promote($existing);

            $this->command?->warn("  {$email} already exists — role re-applied, password untouched.");

            return;
        }

        $user = User::create([
            'first_name' => (string) (env('SUPER_ADMIN_FIRST_NAME') ?: 'Super'),
            'last_name' => (string) (env('SUPER_ADMIN_LAST_NAME') ?: 'Admin'),
            'email' => $email,
            // Hashed by the model's `'password' => 'hashed'` cast.
            'password' => $password,
            'status' => UserStatus::ACTIVE,
            /*
             * Verified on creation.
             *
             * There is no inbox behind this address on a dev machine, and an
             * unverified account is bounced to the OTP screen by both clients —
             * so an admin seeded unverified cannot sign in anywhere to fix it.
             */
            'email_verified_at' => Carbon::now(),
        ]);

        $this->promote($user);

        $this->command?->newLine();
        $this->command?->info('  Super-admin created.');
        $this->command?->line("    email:    {$email}");

        if ($generated) {
            $this->command?->line("    password: {$password}");
            $this->command?->newLine();
            $this->command?->warn('  Shown once. Copy it now, then change it in the app.');
        } else {
            $this->command?->line('    password: (from SUPER_ADMIN_PASSWORD)');
        }

        $this->command?->newLine();
    }

    /**
     * Give the account the role, and make sure nothing blocks the door.
     *
     * Split out because it runs for a brand-new user AND for one that already
     * existed — somebody who registered normally and is now being made staff.
     */
    private function promote(User $user): void
    {
        /*
         * `assignRole` is additive and safe to repeat; `syncRoles` would strip
         * anything else the account holds, which on an existing user means
         * quietly removing `user` and breaking whatever reads it.
         */
        $user->assignRole(RoleSeeder::SUPER_ADMIN);

        $changes = [];

        if ($user->email_verified_at === null) {
            $changes['email_verified_at'] = Carbon::now();
        }

        if ($user->is_suspended) {
            // `EnsureAdmin` rejects suspended accounts before it looks at any
            // permission, so leaving this set makes the grant look broken.
            $changes['is_suspended'] = false;
            $changes['suspended_reason'] = null;
        }

        if ($changes !== []) {
            $user->forceFill($changes)->save();
        }
    }
}
