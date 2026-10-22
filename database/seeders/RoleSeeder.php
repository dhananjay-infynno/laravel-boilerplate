<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Permission as PermissionEnum;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

/**
 * Roles, guard `api`.
 *
 * Idempotent by design. The previous version truncated `roles` with foreign key
 * checks disabled, which on any database holding data would silently orphan
 * every `model_has_roles` row — every user would quietly lose their role.
 * `findOrCreate` is safe to run against production.
 */
class RoleSeeder extends Seeder
{
    private const GUARD = 'api';

    /**
     * Defined on the enum, not here.
     *
     * The application resolves this role in code — `AppServiceProvider` grants
     * it every permission through a `Gate::before` — so the name is part of the
     * access vocabulary, not seed data. Two literals would be two chances for a
     * rename to silently remove everybody's access.
     */
    public const SUPER_ADMIN = PermissionEnum::SUPER_ADMIN_ROLE;

    public const ADMIN = 'admin';

    public const SUPPORT = 'support';

    public const USER = 'user';

    public function run(): void
    {
        foreach ([self::SUPER_ADMIN, self::ADMIN, self::SUPPORT, self::USER] as $name) {
            Role::findOrCreate($name, self::GUARD);
        }
    }
}
