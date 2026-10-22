<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\Permission as PermissionEnum;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Roles as data: created, re-scoped and deleted at runtime.
 *
 * This is what separates RBAC from a list of names in an if-statement. A
 * "billing" role that can read the dashboard and nothing else should be five
 * clicks, not a deploy.
 *
 * ── The guards here are the whole job ───────────────────────────────────────
 *
 * Everything below exists to stop somebody with `roles.manage` locking the
 * building with the keys inside, or quietly promoting themselves past the
 * person who hired them. A role editor without these is a privilege-escalation
 * endpoint with a nice form on top.
 */
final readonly class RoleService
{
    private const GUARD = 'api';

    /**
     * Roles the application itself depends on.
     *
     * `user` is the customer role — registration assigns it by name, so
     * renaming or deleting it breaks signup.
     *
     * `super-admin` is the recovery floor. Its permissions come from a
     * `Gate::before` rule, not from rows (see `App\Enums\Permission`), so
     * editing it here would produce a screen that appears to remove access and
     * changes nothing — and deleting it would leave a system where a permission
     * added in a later deploy can never be granted by anyone.
     */
    private const PROTECTED_ROLES = ['user', PermissionEnum::SUPER_ADMIN_ROLE];

    public function __construct(
        private AuditLogger $audit,
        private PermissionSync $sync,
    ) {}

    /** @return Collection<int, Role> */
    public function all(): Collection
    {
        /*
         * Self-heal on the way in.
         *
         * The roles screen is where somebody goes when a permission is missing,
         * so it is the right place to make the table match the enum: create any
         * row a new case needs, and re-point `super-admin` at the full set.
         *
         * That second part matters beyond cosmetics. `isLastHolderOf()` counts
         * holders from `role_has_permissions`, and a super-admin whose rows say
         * it holds nothing would not count — so the "this is the only role that
         * can manage roles" guard would fire on a role it should have allowed.
         */
        $this->sync->run();

        return Role::query()
            ->where('guard_name', self::GUARD)
            ->with('permissions:id,name')
            ->withCount('users')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  list<string>  $permissions
     */
    public function create(User $actor, string $name, array $permissions): Role
    {
        $name = trim($name);

        if (Role::query()->where('name', $name)->where('guard_name', self::GUARD)->exists()) {
            throw new ConflictHttpException("A role called \"{$name}\" already exists.");
        }

        $granted = $this->resolve($actor, $permissions);

        $role = DB::transaction(function () use ($name, $granted): Role {
            $role = Role::create(['name' => $name, 'guard_name' => self::GUARD]);
            $role->syncPermissions($granted);

            return $role;
        });

        $this->audit->record($actor, 'role.created', $role, [
            'name' => $name,
            'permissions' => $granted,
        ]);

        return $role->load('permissions:id,name');
    }

    /**
     * Replace a role's permissions.
     *
     * @param  list<string>  $permissions
     */
    public function setPermissions(User $actor, Role $role, array $permissions): Role
    {
        $this->guardProtected($role, 'change');

        // The controller resolves this with `findOrFail`, so the relation is
        // not loaded — and strict mode turns a bare `$role->permissions` into
        // a LazyLoadingViolationException outside production.
        $role->loadMissing('permissions');

        $before = $role->permissions->pluck('name')->sort()->values()->all();
        $granted = $this->resolve($actor, $permissions);

        /*
         * You cannot remove your OWN ability to manage roles.
         *
         * Doing so is unrecoverable through the UI — the only role that could
         * put it back is the one just edited — and it is a mistake somebody
         * makes while tidying up rather than a decision. Removing it from
         * somebody else is allowed; removing the last holder is caught below.
         */
        $losingRolesManage = in_array(PermissionEnum::RolesManage->value, $before, true)
            && ! in_array(PermissionEnum::RolesManage->value, $granted, true);

        if ($losingRolesManage && $actor->hasRole($role->name)) {
            throw new ConflictHttpException(
                'You cannot remove role management from a role you hold yourself.'
            );
        }

        if ($losingRolesManage && $this->isLastHolderOf(PermissionEnum::RolesManage, $role)) {
            /*
             * The locked-building check.
             *
             * If this is the only role that can manage roles, taking the
             * permission away leaves nobody able to grant it back, and the only
             * repair is a console command or a database edit.
             */
            throw new ConflictHttpException(
                'This is the only role that can manage roles. Grant it elsewhere first.'
            );
        }

        DB::transaction(fn () => $role->syncPermissions($granted));

        $this->audit->record($actor, 'role.permissions_changed', $role, [
            'name' => $role->name,
            'before' => $before,
            'after' => $granted,
        ]);

        return $role->load('permissions:id,name');
    }

    public function delete(User $actor, Role $role): void
    {
        $this->guardProtected($role, 'delete');

        if ($role->users()->exists()) {
            /*
             * Spatie would happily delete the role and leave `model_has_roles`
             * rows pointing at nothing, silently stripping everybody who held
             * it. Making the caller reassign first means the consequence is
             * visible before it happens.
             */
            throw new ConflictHttpException(
                'This role is still assigned to somebody. Move them off it first.'
            );
        }

        if ($this->isLastHolderOf(PermissionEnum::RolesManage, $role)) {
            throw new ConflictHttpException(
                'This is the only role that can manage roles. It cannot be deleted.'
            );
        }

        $name = $role->name;

        $role->delete();

        $this->audit->record($actor, 'role.deleted', null, ['name' => $name]);
    }

    /**
     * Validate, expand, and refuse privilege escalation.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private function resolve(User $actor, array $permissions): array
    {
        $granted = PermissionEnum::expand($permissions);

        /*
         * NOBODY GRANTS WHAT THEY DO NOT HOLD.
         *
         * Without this, `roles.manage` is not one permission — it is all of
         * them, because the holder can mint a role carrying anything in the
         * enum and assign it to themselves. This is the single check that
         * decides whether the permission system means anything.
         */
        $exceeded = array_values(array_filter(
            $granted,
            static fn (string $permission): bool => ! $actor->can($permission),
        ));

        if ($exceeded !== []) {
            throw new ConflictHttpException(
                'You cannot grant permissions you do not hold yourself: '
                .implode(', ', $exceeded)
            );
        }

        /*
         * Make sure Spatie has a ROW for each of these before anything tries to
         * sync them.
         *
         * `syncPermissions` resolves names against the `permissions` table and
         * throws `PermissionDoesNotExist` on a miss — it does not create. So a
         * case added to the enum since the last seeder run renders as a
         * checkbox, accepts the tick, and then 500s on save. `ledger.view` did
         * exactly that.
         *
         * Safe because `expand()` has already dropped anything that is not a
         * real enum case, so this can only ever create a permission the code
         * actually checks somewhere.
         */
        $this->sync->registerMissing($granted);

        return $granted;
    }

    /**
     * Is this role part of how the app works, rather than something a human
     * configured?
     *
     * Exposed so the roles screen can render it read-only up front. The client
     * hard-coding the names would be the same list in two repositories, and the
     * one that drifts is the one that offers a Save button that always 409s.
     */
    public static function isProtected(Role|string $role): bool
    {
        return in_array(
            $role instanceof Role ? $role->name : $role,
            self::PROTECTED_ROLES,
            true,
        );
    }

    private function guardProtected(Role $role, string $verb): void
    {
        if (self::isProtected($role)) {
            throw new ConflictHttpException(
                "The \"{$role->name}\" role is part of how the app works and cannot be {$verb}d."
            );
        }
    }

    /** Is `$role` the only one carrying `$permission`? */
    private function isLastHolderOf(PermissionEnum $permission, Role $role): bool
    {
        return ! Role::query()
            ->where('guard_name', self::GUARD)
            ->whereKeyNot($role->getKey())
            ->whereHas(
                'permissions',
                fn ($query) => $query->where('name', $permission->value),
            )
            ->exists();
    }
}
