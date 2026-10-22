<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\Permission as PermissionEnum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Keeps the `permissions` table in step with `App\Enums\Permission`.
 *
 * ── The gap this closes ─────────────────────────────────────────────────────
 *
 * The enum is the source of truth, but Spatie resolves permissions from ROWS.
 * `$role->syncPermissions(['ledger.view'])` does not create anything — it looks
 * the name up and throws `PermissionDoesNotExist` when it is missing. So a case
 * added to the enum in a deploy produces an admin UI that renders the new
 * checkbox, accepts the tick, and then 500s on save. Which is what happened.
 *
 * A `Gate::before` makes `super-admin` hold every case regardless (see
 * `AppServiceProvider`), but that only fixes who may GRANT it. Actually writing
 * it onto another role still needs the row. Hence this.
 *
 * ── Safe to run whenever ────────────────────────────────────────────────────
 *
 * `findOrCreate` per case: existing rows are untouched, missing ones appear.
 * It can only ever create names that are in the enum, so it cannot invent a
 * permission nothing checks. Called from the seeder, from `permission:sync`,
 * and lazily from `RoleService` on the way into a save — the last of which is
 * what makes the panel self-healing rather than dependent on somebody
 * remembering a console command.
 */
final class PermissionSync
{
    public const GUARD = 'api';

    /**
     * Create any enum case that has no row yet.
     *
     * @param  list<string>|null  $only  limit to these names; null means all cases
     * @return list<string> the names actually created
     */
    public function registerMissing(?array $only = null): array
    {
        $wanted = $only === null
            ? PermissionEnum::values()
            : array_values(array_intersect(PermissionEnum::values(), $only));

        if ($wanted === []) {
            return [];
        }

        /*
         * One query to find out what is already there, rather than a
         * `findOrCreate` round trip per case. This runs on the way into every
         * role save.
         */
        $existing = Permission::query()
            ->where('guard_name', self::GUARD)
            ->whereIn('name', $wanted)
            ->pluck('name')
            ->all();

        $missing = array_values(array_diff($wanted, $existing));

        foreach ($missing as $name) {
            Permission::findOrCreate($name, self::GUARD);
        }

        if ($missing !== []) {
            $this->forgetCache();
        }

        return $missing;
    }

    /**
     * Re-point `super-admin` at the full set.
     *
     * Belt to the `Gate::before` braces. The gate is what makes the role
     * complete at runtime; this keeps the rows honest so the roles screen shows
     * the same thing the server enforces, and so anything reading
     * `role_has_permissions` directly — a report, a future export, a person
     * with a SQL client — is not told a different story.
     *
     * @return bool whether anything changed
     */
    public function refreshSuperAdmin(): bool
    {
        $role = Role::findOrCreate(PermissionEnum::SUPER_ADMIN_ROLE, self::GUARD);

        /*
         * `loadMissing`, not a bare `$role->permissions`.
         *
         * `Model::shouldBeStrict()` is on outside production, so touching an
         * unloaded relation on an existing model throws
         * `LazyLoadingViolationException` — and `findOrCreate` returns an
         * existing row far more often than a new one. An explicit load is
         * exempt from the check, which is the whole point of the distinction.
         */
        $role->loadMissing('permissions');

        $before = $role->permissions->pluck('name')->sort()->values()->all();
        $all = PermissionEnum::values();

        sort($all);

        if ($before === $all) {
            return false;
        }

        $role->syncPermissions(PermissionEnum::values());
        $this->forgetCache();

        return true;
    }

    /**
     * Both, in the order they have to happen.
     *
     * @return array{created: list<string>, super_admin_changed: bool}
     */
    public function run(): array
    {
        $created = $this->registerMissing();
        $changed = $this->refreshSuperAdmin();

        return ['created' => $created, 'super_admin_changed' => $changed];
    }

    /**
     * Spatie caches the whole permission map.
     *
     * Without this, a permission created in this request is invisible to the
     * check that happens two lines later — which reads exactly like the write
     * having silently failed.
     *
     * The registrar directly rather than `Artisan::call('permission:cache-reset')`:
     * this runs inside web requests now (the roles screen, every role save), and
     * booting a console command to clear a cache key is a lot of machinery for
     * one `forget`.
     */
    private function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
