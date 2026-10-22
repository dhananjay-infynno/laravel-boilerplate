<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\Permission as PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveRole;
use App\Models\User;
use App\Services\Admin\RoleService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;

/**
 * Roles and permissions.
 *
 * Roles are created and re-scoped here at runtime; permissions are fixed by
 * `App\Enums\Permission`, because each one corresponds to a check in the code.
 * Inventing a permission in the database would produce a row nothing consults.
 *
 * @tags Admin / Roles
 */
#[Group('Admin / Roles', weight: 73)]
final class AdminRoleController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly RoleService $roles,
    ) {}

    /**
     * Every role, with what it can do — and the full permission catalogue.
     *
     * Both in one response on purpose: the roles screen needs the catalogue to
     * render its checkboxes, and fetching it separately means a second request
     * that can never be usefully cached apart from the first.
     */
    public function index(): JsonResponse
    {
        $catalogue = array_map(
            static fn (PermissionEnum $permission): array => [
                'name' => $permission->value,
                'label' => $permission->label(),
                'group' => $permission->group(),
                'implies' => array_map(
                    static fn (PermissionEnum $implied): string => $implied->value,
                    $permission->implies(),
                ),
            ],
            PermissionEnum::cases(),
        );

        $roles = $this->roles->all()->map(static fn (Role $role): array => [
            'id' => $role->getKey(),
            'name' => $role->name,
            'users_count' => $role->users_count,
            'permissions' => $role->permissions->pluck('name')->all(),
            /*
             * So the screen can render these read-only instead of offering a
             * Save button that is always going to come back 409.
             */
            'is_protected' => RoleService::isProtected($role),
            /*
             * `super-admin` holds everything by rule, not by row — a new case
             * in the enum is already granted. The screen says so, because a
             * list of ticked boxes looks like something somebody chose and
             * could untick.
             */
            'is_super_admin' => $role->name === PermissionEnum::SUPER_ADMIN_ROLE,
        ])->all();

        return $this->success([
            'roles' => $roles,
            'permissions' => $catalogue,
        ]);
    }

    public function store(SaveRole $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $role = $this->roles->create(
            $actor,
            (string) $request->validated('name'),
            $request->validated('permissions', []),
        );

        return $this->success([
            'id' => $role->getKey(),
            'name' => $role->name,
            'permissions' => $role->permissions->pluck('name')->all(),
        ], (string) __('entity.entityCreated', ['entity' => 'Role']), 201);
    }

    /**
     * Replace a role's permissions.
     *
     * A full replacement rather than add/remove: two admins editing the same
     * role would otherwise interleave into a set neither of them chose.
     */
    public function update(int $role, SaveRole $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $updated = $this->roles->setPermissions(
            $actor,
            Role::query()->findOrFail($role),
            $request->validated('permissions', []),
        );

        return $this->success([
            'id' => $updated->getKey(),
            'name' => $updated->name,
            'permissions' => $updated->permissions->pluck('name')->all(),
        ], (string) __('entity.entityUpdated', ['entity' => 'Role']));
    }

    public function destroy(int $role, Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $this->roles->delete($actor, Role::query()->findOrFail($role));

        return $this->success(null, (string) __('entity.entityDeleted', ['entity' => 'Role']));
    }
}
