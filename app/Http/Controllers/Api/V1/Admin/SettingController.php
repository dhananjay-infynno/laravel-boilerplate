<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AppSetting;
use App\Http\Controllers\Controller;
use App\Http\Requests\Setting\Request as SettingRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\Admin\AuditLogger;
use App\Services\SettingService;
use App\Support\Currency;
use App\Support\Language;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

/**
 * Global settings.
 *
 * ── Catalogue and values together ───────────────────────────────────────────
 *
 * One response carries both what the settings ARE (label, help text, type) and
 * what they are currently set to. The screen needs both to render a control,
 * and fetching them separately means a second request that can never be
 * usefully cached apart from the first.
 *
 * Values fall back to the enum's default when a row is missing, so the screen
 * works on a database where `SettingSeeder` has never run.
 *
 * ── Every change is audited ─────────────────────────────────────────────────
 *
 * These apply to every customer at once — closing registration or switching
 * off transfers is the most consequential thing anybody does in this panel,
 * and it was the one action with no record of who did it.
 *
 * @tags Admin / Settings
 */
#[Group('Admin / Settings', weight: 80)]
final class SettingController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly SettingService $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): JsonResponse
    {
        $stored = Setting::query()
            ->whereIn('key', AppSetting::values())
            ->pluck('value', 'key');

        $settings = array_map(
            static fn (AppSetting $setting): array => [
                'key' => $setting->value,
                'label' => $setting->label(),
                'help' => $setting->help(),
                'type' => $setting->type(),
                'value' => (string) ($stored[$setting->value] ?? $setting->default()),
            ],
            AppSetting::cases(),
        );

        return $this->success($settings, null, 200, [
            /*
             * The full catalogue, including what is switched OFF.
             *
             * The customer-facing payload sends only enabled currencies, which
             * is right for a picker and useless for the screen that decides
             * which are enabled — you cannot tick a box that is not rendered.
             * Each row carries its own `enabled` flag, so this one response
             * drives both the checkboxes and their state.
             */
            'currencies' => Currency::forClient(onlyEnabled: false),
            // Every translated language, on or off — this is the screen that
            // decides which ones customers get.
            'languages' => Language::forClient(onlyEnabled: false),
        ]);
    }

    public function update(SettingRequest $request): JsonResponse
    {
        $submitted = $request->validated();

        /*
         * Read BEFORE the write, so the audit entry can say what changed
         * rather than only what it was changed to. "Transfers switched off" is
         * useful; "transfers are off" is a fact you could have got from the
         * table.
         */
        $before = Setting::query()
            ->whereIn('key', array_keys($submitted))
            ->pluck('value', 'key')
            ->all();

        $this->settings->update($submitted);

        /** @var User $actor */
        $actor = $request->user();

        $this->audit->record($actor, 'settings.updated', null, [
            'changed' => array_keys($submitted),
            'before' => $before,
            'after' => $submitted,
        ]);

        return $this->success(null, (string) __('entity.entityUpdated', ['entity' => 'Settings']));
    }
}
