<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AppSetting;
use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * The settings rows the admin screen edits.
 *
 * ── Safe to re-run, and it never overwrites a value ────────────────────────
 *
 * `firstOrCreate` on the key. A new case in `AppSetting` appears with its
 * default; a row somebody has already changed is left exactly as they set it.
 *
 * That distinction matters more here than in most seeders: these run on
 * deploys, and re-applying defaults would silently re-open registration or
 * turn transfers back on — the two switches most likely to have been turned
 * off on purpose, in a hurry, for a reason.
 */
class SettingSeeder extends Seeder
{
    public function run(): void
    {
        foreach (AppSetting::cases() as $setting) {
            Setting::firstOrCreate(
                ['key' => $setting->value],
                [
                    'value' => $setting->default(),
                    'collection' => 'app',
                    'is_public' => $setting->isPublic(),
                ],
            );
        }
    }
}
