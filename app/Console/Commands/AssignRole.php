<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;

/**
 * `php artisan role:assign you@example.com super-admin`
 * `php artisan role:assign them@example.com billing --revoke`
 *
 * ── Why this is a command and not an endpoint ───────────────────────────────
 *
 * Something has to create the first account that can reach the admin area, and
 * whatever does it is the most dangerous code in the system: an HTTP route that
 * grants roles is one authorisation bug away from letting anybody grant one to
 * themselves. A console command cannot be reached over the network — you need a
 * shell on the server, which is a permission you already had to have.
 *
 * Assigning roles to colleagues afterwards belongs in the admin API, behind
 * `roles.manage`. This is the bootstrap, and the way back in on the day
 * somebody removes their own access.
 *
 * ── Any role, not a fixed list ─────────────────────────────────────────────
 *
 * This replaced `staff:grant`, which validated against a hardcoded
 * `STAFF_ROLES` constant and so could not assign a role created through the
 * UI five minutes earlier. Roles are data; the command reads them from the
 * database like everything else.
 */
final class AssignRole extends Command
{
    protected $signature = 'role:assign {email} {role} {--revoke : Remove the role instead}';

    protected $description = 'Give or take away a role on a user account';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $roleName = (string) $this->argument('role');

        $user = User::query()->where('email', $email)->first();

        if (! $user instanceof User) {
            $this->error("No user with the email {$email}.");

            return self::FAILURE;
        }

        $role = Role::query()
            ->where('name', $roleName)
            ->where('guard_name', 'api')
            ->first();

        if (! $role instanceof Role) {
            $this->error("No role called \"{$roleName}\" on the `api` guard.");

            $available = Role::query()->where('guard_name', 'api')->pluck('name');

            if ($available->isNotEmpty()) {
                $this->line('  Available: '.$available->implode(', '));
            } else {
                $this->line('  None exist yet — run `php artisan db:seed --class=PermissionSeeder`.');
            }

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $user->removeRole($role);
            Artisan::call('permission:cache-reset');

            $this->info("Removed \"{$roleName}\" from {$email}.");

            return self::SUCCESS;
        }

        $user->assignRole($role);

        /*
         * Spatie caches the permission map. Without resetting it the change
         * appears to do nothing until the cache expires — which, when you are
         * trying to get back into a locked admin panel, is indistinguishable
         * from the command having failed.
         */
        Artisan::call('permission:cache-reset');

        $this->info("{$email} now holds \"{$roleName}\".");

        $this->newLine();
        $this->line('  That role grants:');

        $permissions = $role->permissions->pluck('name');

        if ($permissions->isEmpty()) {
            $this->line('    nothing — it has no permissions yet.');
        } else {
            foreach ($permissions as $permission) {
                $this->line('    • '.$permission);
            }
        }

        $this->newLine();

        /*
         * Both of these make a correct grant look broken, and both are easy to
         * miss: `EnsureAdmin` rejects suspended accounts outright, and a role
         * without `admin.access` cannot open the door whatever else it holds.
         */
        if (! $role->hasPermissionTo(Permission::AdminAccess->value)) {
            $this->warn('  This role lacks `admin.access`, so it cannot reach the admin API.');
        }

        if ($user->is_suspended) {
            $this->warn('  This account is SUSPENDED, so it still cannot sign in.');
        }

        if ($user->email_verified_at === null) {
            $this->warn('  This account has not verified its email.');
        }

        return self::SUCCESS;
    }
}
