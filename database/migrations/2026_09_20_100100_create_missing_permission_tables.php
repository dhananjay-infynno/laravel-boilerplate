<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The three permission tables the boilerplate left out.
 *
 * ── What was wrong ──────────────────────────────────────────────────────────
 *
 * `spatie/laravel-permission` was installed ROLES-ONLY. In
 * `2024_04_03_061225_create_permission_tables` the `Schema::create` calls for
 * `permissions`, `model_has_permissions` and `role_has_permissions` are all
 * commented out, and the matching keys in `config/permission.php` were
 * commented out to match. So the package was carrying half its feature set,
 * and `Permission::findOrCreate()` failed with:
 *
 *     SQLSTATE[42S02]: Table 'main.permissions' doesn't exist
 *
 * Roles worked, which is why nobody noticed: every check in the app was
 * `hasRole()`, so the missing half was never touched.
 *
 * ── Why a NEW migration rather than editing the old one ────────────────────
 *
 * The original has already run on every existing database, so its row is in
 * `migrations` and Laravel will never execute it again. Un-commenting it would
 * change nothing locally and would rebuild a different schema on a fresh
 * install than the one everybody else is running — the worst kind of drift,
 * because it only shows up on somebody's first day.
 *
 * ── Faithful to the package's own schema ───────────────────────────────────
 *
 * Column types, composite primary keys and index names are copied exactly from
 * the commented-out blocks. Spatie's queries and its cache assume those names;
 * an equivalent-but-different schema works until the day it does not.
 */
return new class extends Migration
{
    public function up(): void
    {
        $teams = config('permission.teams');
        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');
        $pivotRole = $columnNames['role_pivot_key'] ?? 'role_id';
        $pivotPermission = $columnNames['permission_pivot_key'] ?? 'permission_id';

        if (empty($tableNames['permissions'])) {
            throw new Exception(
                'config/permission.php has no `table_names.permissions`. Un-comment it, '
                .'then run `php artisan config:clear` and try again.'
            );
        }

        if (! Schema::hasTable($tableNames['permissions'])) {
            Schema::create($tableNames['permissions'], function (Blueprint $table): void {
                $table->bigIncrements('id');
                // 125, not the default 255: this pair is a composite unique
                // key, and 2 x 255 x 4 bytes under utf8mb4 exceeds InnoDB's
                // index limit on older row formats.
                $table->string('name', 125);
                $table->string('guard_name', 125);
                $table->timestamps();

                $table->unique(['name', 'guard_name']);
            });
        }

        if (! Schema::hasTable($tableNames['model_has_permissions'])) {
            Schema::create(
                $tableNames['model_has_permissions'],
                function (Blueprint $table) use ($tableNames, $columnNames, $pivotPermission, $teams): void {
                    $table->unsignedBigInteger($pivotPermission);

                    $table->string('model_type');
                    $table->unsignedBigInteger($columnNames['model_morph_key']);
                    $table->index(
                        [$columnNames['model_morph_key'], 'model_type'],
                        'model_has_permissions_model_id_model_type_index',
                    );

                    $table->foreign($pivotPermission)
                        ->references('id')
                        ->on($tableNames['permissions'])
                        ->onDelete('cascade');

                    if ($teams) {
                        $table->unsignedBigInteger($columnNames['team_foreign_key']);
                        $table->index(
                            $columnNames['team_foreign_key'],
                            'model_has_permissions_team_foreign_key_index',
                        );

                        $table->primary(
                            [
                                $columnNames['team_foreign_key'],
                                $pivotPermission,
                                $columnNames['model_morph_key'],
                                'model_type',
                            ],
                            'model_has_permissions_permission_model_type_primary',
                        );
                    } else {
                        $table->primary(
                            [$pivotPermission, $columnNames['model_morph_key'], 'model_type'],
                            'model_has_permissions_permission_model_type_primary',
                        );
                    }
                },
            );
        }

        if (! Schema::hasTable($tableNames['role_has_permissions'])) {
            Schema::create(
                $tableNames['role_has_permissions'],
                function (Blueprint $table) use ($tableNames, $pivotRole, $pivotPermission): void {
                    $table->unsignedBigInteger($pivotPermission);
                    $table->unsignedBigInteger($pivotRole);

                    $table->foreign($pivotPermission)
                        ->references('id')
                        ->on($tableNames['permissions'])
                        ->onDelete('cascade');

                    $table->foreign($pivotRole)
                        ->references('id')
                        ->on($tableNames['roles'])
                        ->onDelete('cascade');

                    $table->primary(
                        [$pivotPermission, $pivotRole],
                        'role_has_permissions_permission_id_role_id_primary',
                    );
                },
            );
        }

        /*
         * Spatie caches the whole permission map. Without this the tables exist
         * but the package keeps serving the empty set it cached a moment ago —
         * which looks exactly like the migration having done nothing.
         */
        app('cache')
            ->store(config('permission.cache.store') !== 'default' ? config('permission.cache.store') : null)
            ->forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        $tableNames = config('permission.table_names');

        // Children first: both hold foreign keys into `permissions`.
        Schema::dropIfExists($tableNames['role_has_permissions'] ?? 'role_has_permissions');
        Schema::dropIfExists($tableNames['model_has_permissions'] ?? 'model_has_permissions');
        Schema::dropIfExists($tableNames['permissions'] ?? 'permissions');
    }
};
