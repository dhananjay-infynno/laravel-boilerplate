<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Permission as PermissionEnum;
use App\Services\Admin\PermissionSync;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

/**
 * Permissions, and a starting set of roles.
 *
 * ── Safe to run against production, every deploy ────────────────────────────
 *
 * Permissions are created with `findOrCreate`, so new cases in the enum appear
 * and existing rows are untouched.
 *
 * Roles are the delicate part. They are DATA — a super-admin is expected to
 * rename them, re-scope them, and add their own — so this seeder must never
 * flatten that. It therefore only grants the default permission set to a role
 * it has just CREATED. A role that already exists is left exactly as
 * configured, even if somebody has removed everything from it.
 *
 * The one exception is `super-admin`, which is re-synced to the full set on
 * every run. That role's entire job is to be complete, and a permission added
 * in a deploy that nobody can grant because nobody holds `roles.manage` is a
 * locked building with the keys inside.
 */
class PermissionSeeder extends Seeder
{
    private const GUARD = 'api';

    /**
     * Starting points, not policy. Change them in the admin UI afterwards.
     *
     * @var array<string, list<PermissionEnum>>
     */
    private const DEFAULTS = [
        RoleSeeder::ADMIN => [
            PermissionEnum::StatsView,
            PermissionEnum::UsersView,
            PermissionEnum::UsersSuspend,
            PermissionEnum::BillingView,
            PermissionEnum::BillingReconcile,
            PermissionEnum::AuditView,
            PermissionEnum::SettingsView,
            /*
             * Deliberately WITHOUT `roles.manage` and `users.manage_staff`.
             *
             * Both let the holder act on the people who could otherwise stop
             * them — `roles.manage` most of all, since it can grant itself
             * everything else. An admin should be able to run the business
             * day to day without being able to rewrite who they are.
             */
        ],

        RoleSeeder::SUPPORT => [
            PermissionEnum::UsersView,
            PermissionEnum::StatsView,
            /*
             * Read-only by default. Support answering "is my subscription
             * active" needs to look things up; suspending an account is a
             * decision, and a role can always be given it explicitly.
             */
        ],

        // The customer role. Holds nothing: it must not reach the admin area.
        RoleSeeder::USER => [],
    ];

    public function run(): void
    {
        /*
         * Rows for every enum case, and `super-admin` pointed at all of them.
         *
         * Shared with `php artisan permission:sync` and with the roles screen,
         * so all three heal the same way. It used to be a loop here and nowhere
         * else, which meant the only cure for a newly-added permission was
         * remembering to run this seeder.
         */
        app(PermissionSync::class)->registerMissing();

        foreach (self::DEFAULTS as $roleName => $permissions) {
            $role = Role::findOrCreate($roleName, self::GUARD);

            /*
             * Seed defaults only into a role that has NOTHING yet.
             *
             * "Does it exist" is the wrong test, and it cost a fresh install:
             * `RoleSeeder` runs first and creates all four roles with no
             * permissions, so this would find them, call them configured, and
             * leave every one of them empty — an admin role that grants nothing
             * and nobody able to reach the admin area to fix it.
             *
             * Emptiness is the honest signal for "never set up". A role a human
             * has actually configured is left exactly as they left it, which is
             * the property that matters on every deploy after the first.
             */
            if ($role->permissions()->exists()) {
                continue;
            }

            $expanded = PermissionEnum::expand($permissions);

            if ($expanded !== []) {
                $role->syncPermissions($expanded);
            }
        }

        /*
         * `super-admin` is the exception — always complete. See the class
         * docblock for why this one is re-synced rather than left alone.
         *
         * Note this is now the SECOND line of defence, not the only one: the
         * role holds every permission at runtime through a `Gate::before` rule
         * in `AppServiceProvider`, whether or not this seeder has ever run.
         * Keeping the rows in step still matters — `isLastHolderOf()` and the
         * roles screen both read them.
         *
         * `PermissionSync` also resets Spatie's permission cache, without which
         * the seeder appears to do nothing until the cache expires — which,
         * during a deploy, reads exactly like a broken migration.
         */
        app(PermissionSync::class)->refreshSuperAdmin();
    }
}
