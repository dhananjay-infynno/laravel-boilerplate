<?php

namespace App\Services;

use App\Enums\AppSetting;
use App\Models\Setting;
use App\Support\Language;
use App\Traits\PaginationTrait;
use Illuminate\Support\Facades\Auth;

class SettingService
{
    use PaginationTrait;

    private Setting $settingObj;

    public function __construct()
    {
        $this->settingObj = new Setting;
    }

    public function collection(array $inputs)
    {
        $settings = $this->settingObj->getQB();

        if (! Auth::guard('api')->check()) {
            $settings = $settings->where('is_public', true);
        }

        return $this->paginationAttribute($settings);
    }

    /**
     * Save whatever was submitted.
     *
     * ── This used to crash on the first unseeded key ────────────────────────
     *
     * The previous version fetched the matching rows, keyed them, and then did
     * `$settings[$key]->update(...)` for every submitted key — including ones
     * with no row, which is null. The `settings` table has no seeder, so on any
     * fresh database that was "Call to a member function update() on null" the
     * first time somebody pressed Save.
     *
     * `updateOrCreate` removes the case entirely: a missing row is created
     * rather than dereferenced. `SettingSeeder` puts the defaults in, and this
     * no longer depends on it having run.
     *
     * @param  array<string, mixed>  $inputs
     * @return array<string, string>
     */
    public function update(array $inputs): array
    {
        foreach ($inputs as $key => $value) {
            $setting = AppSetting::tryFrom((string) $key);

            // Unknown keys are ignored rather than stored. The form request
            // already rejects them; this is the second lock, so a future caller
            // that skips validation cannot fill the table with junk.
            if ($setting === null) {
                continue;
            }

            Setting::updateOrCreate(
                ['key' => $setting->value],
                [
                    'value' => $value === null ? '' : (string) $value,
                    'collection' => 'app',
                    'is_public' => $setting->isPublic(),
                ],
            );

            // Read on every request by SetLocale, so it is cached; a change
            // from the admin screen must apply immediately.
            if ($setting === AppSetting::EnabledLanguages) {
                Language::forget();
            }
        }

        $data['message'] = __('entity.entityUpdated', ['entity' => 'Setting']);

        return $data;
    }
}
