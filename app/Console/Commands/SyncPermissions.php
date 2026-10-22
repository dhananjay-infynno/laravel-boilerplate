<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Permission as PermissionEnum;
use App\Services\Admin\PermissionSync;
use Illuminate\Console\Command;

/**
 * `php artisan permission:sync`
 *
 * Brings the `permissions` table in line with `App\Enums\Permission` and
 * re-points `super-admin` at the full set.
 *
 * ── When you need it ────────────────────────────────────────────────────────
 *
 * After a deploy that added a case to the enum. The panel heals itself when
 * somebody opens the roles screen, and `super-admin` holds every permission at
 * runtime regardless, so this is the belt rather than the braces — useful in a
 * deploy script, where doing it deliberately beats waiting for a human to click
 * the right page.
 *
 * Safe to run any number of times, and safe against production: it creates rows
 * and never deletes them, and it cannot invent a name that is not in the enum.
 */
final class SyncPermissions extends Command
{
    protected $signature = 'permission:sync';

    protected $description = 'Create permission rows for any new enum case and re-sync super-admin.';

    public function handle(PermissionSync $sync): int
    {
        $result = $sync->run();

        if ($result['created'] === []) {
            $this->info('Permissions already in step with the enum — nothing created.');
        } else {
            $this->info(sprintf('Created %d permission(s):', count($result['created'])));

            foreach ($result['created'] as $name) {
                $this->line('  + '.$name);
            }
        }

        $this->info(
            $result['super_admin_changed']
                ? sprintf(
                    '"%s" re-synced to all %d permissions.',
                    PermissionEnum::SUPER_ADMIN_ROLE,
                    count(PermissionEnum::values()),
                )
                : sprintf('"%s" was already complete.', PermissionEnum::SUPER_ADMIN_ROLE),
        );

        return self::SUCCESS;
    }
}
