<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Setting\SetPin;
use App\Http\Requests\Setting\UpdateSettings;
use App\Http\Resources\Setting\UserSettingResource;
use App\Models\UserSetting;
use App\Services\PinService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Settings
 */
#[Group('Settings', weight: 60)]
final class SettingController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly PinService $pins,
    ) {}

    /**
     * Get the caller's settings.
     *
     * The row is guaranteed to exist — UserObserver creates it on registration
     * — so nothing downstream has to null-check.
     */
    public function show(Request $request): JsonResponse
    {
        return $this->success($this->present($request->user()->settings));
    }

    /**
     * Update settings.
     */
    public function update(UpdateSettings $request): JsonResponse
    {
        $user = $request->user();
        $settings = $user->settings;

        $settings->update($request->payload());

        /*
         * `biometric_enabled` lives on `users`, not `user_settings`, so it is
         * applied separately. It is also GUARDED: biometric unlock is a
         * shortcut past the PIN, not a replacement for it, so enabling it
         * without a PIN set would leave a failed fingerprint with no fallback
         * and the user locked out.
         */
        if ($request->has('biometric_enabled')) {
            $wanted = $request->boolean('biometric_enabled');

            $user->forceFill([
                'biometric_enabled' => $wanted && filled($user->app_pin_hash),
            ])->save();
        }

        return $this->success($this->present($settings->refresh()), (string) __('setting.updated'));
    }

    /**
     * Set or change the in-app lock code.
     */
    public function setPin(SetPin $request): JsonResponse
    {
        $this->pins->set(
            $request->user(),
            (string) $request->validated('pin'),
            (string) $request->validated('current_password'),
        );

        return $this->success(null, (string) __('setting.pin_set'));
    }

    /**
     * Verify the lock code.
     *
     * Throttled hard at the route — that limit, not the code length, is what
     * makes a 4-digit PIN acceptable at all.
     */
    public function verifyPin(Request $request): JsonResponse
    {
        $validated = $request->validate(['pin' => ['required', 'string']]);

        return $this->success([
            'valid' => $this->pins->verify($request->user(), (string) $validated['pin']),
        ]);
    }

    /**
     * Remove the lock code.
     */
    public function removePin(Request $request): JsonResponse
    {
        $validated = $request->validate(['current_password' => ['required', 'string']]);

        $this->pins->remove($request->user(), (string) $validated['current_password']);

        return $this->success(null, (string) __('setting.pin_removed'));
    }

    /**
     * ONE shape for the settings payload, shared with `GET /me`.
     *
     * This used to build the array inline while `/me` returned the raw model,
     * so the two disagreed about `pin_set` — and `/me`, arriving second on
     * every cold start, turned the in-app lock off. See UserSettingResource.
     *
     * @return array<string, mixed>
     */
    private function present(UserSetting $settings): array
    {
        return (new UserSettingResource($settings))->toArray(request());
    }
}
