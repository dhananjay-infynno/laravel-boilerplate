<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Order matters: roles before anything that assigns one, plans before
        // any subscription. DemoSeeder is deliberately NOT registered — it
        // generates ~1M rows and is invoked explicitly in local dev only.
        $this->call([
            CountrySeeder::class,
            RoleSeeder::class,
            // Straight after RoleSeeder, which creates the roles EMPTY. This
            // is what puts permissions in them, and it is idempotent — a role
            // somebody has configured by hand is never overwritten.
            PermissionSeeder::class,
            // After PermissionSeeder: it assigns the `super-admin` role, which
            // has to exist and already carry its permissions.
            SuperAdminSeeder::class,
            PlanSeeder::class,
            CategorySeeder::class,
            // Global switches the admin panel edits. `firstOrCreate`, so a
            // value somebody has changed is never reset by a deploy — which
            // matters most for the two that get turned off in a hurry.
            SettingSeeder::class,
        ]);
    }
}
