<?php

namespace App\Http\Controllers\Api\V1;

use App\Traits\ApiResponser;
use Illuminate\Http\Request;
use App\Services\EntitlementService;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Support\Facades\Auth;
use App\Http\Requests\User\UpdateProfile;
use Dedoc\Scramble\Attributes\QueryParameter;
use App\Http\Resources\User\Resource as UserResource;
use App\Http\Resources\Setting\UserSettingResource;
use App\Http\Requests\User\ChangePassword as UserChangePassword;

/**
 * @tags Auth
 */
#[Group('Auth', weight: 10)]
class UserController extends Controller
{
    use ApiResponser;

    private UserService $userService;

    public function __construct(private readonly EntitlementService $entitlements)
    {
        $this->userService = new UserService;
    }

    /**
     * Profile — the client's single source of truth.
     *
     * Returns user + subscription + settings in ONE response, exactly matching
     * the shape of the login/verify payload built by AuthService::authPayload().
     *
     * That symmetry is the point. The app writes both into the same store slice
     * through the same code path, so one shape means one mirror function. This
     * previously returned a bare UserResource, which meant `/me` and login
     * disagreed and every consumer of `data.user` read undefined — it crashed
     * the app on boot with "Cannot read property 'locale' of undefined".
     *
     * It is also not a waterfall: three sequential round trips on a slow mobile
     * connection is the difference between an app that feels instant and one
     * that feels broken.
     */
    #[QueryParameter('media')]
    public function me(): JsonResponse
    {
        $userId = (int) Auth::id();
        $user = $this->userService->resource($userId);

        return $this->success([
            'user' => new UserResource($user),
            // Entitlements, not the raw subscription row: the client needs
            // "what may I do" (max_accounts, can_write, status), not gateway
            // ids and mandate columns it has no business seeing.
            'subscription' => $this->entitlements->for($userId)->toArray(),
            /*
             * THE RESOURCE, not `$user->settings`.
             *
             * The raw model has no `pin_set` — it is derived from
             * `users.app_pin_hash` — and no `biometric_enabled`, which is also
             * a `users` column. The app mirrors whichever settings payload
             * arrived last into one store slot, and this endpoint fires on
             * every cold start, so it landed a second after boot and replaced
             * the object from `GET /settings` with one missing both fields.
             *
             * `useLockConfig` reads `pin_set === true`, so the in-app lock
             * turned itself off: keypad for one frame, then straight into the
             * ledger. Same class, both endpoints, no drift.
             */
            'settings' => $user->settings === null
                ? null
                : new UserSettingResource($user->settings),

            /*
             * Must match `AuthService::authPayload()` — see the symmetry note
             * above, which is the whole reason this method exists in this shape.
             *
             * The clients mirror both payloads into the same store slot, so a
             * field present at login and absent here is worse than a field
             * missing from both: the admin nav would appear on sign-in and
             * vanish a second later when `/me` landed and overwrote it.
             *
             * A rendering hint only. Every admin route re-checks server-side.
             */
            'permissions' => $user->staffPermissions(),
        ]);
    }

    /**
     * Update profile.
     *
     * @response array{message: string, user: UserResource}
     */
    public function updateProfile(UpdateProfile $request): JsonResponse
    {
        // `payload()`, not `validated()`: the app sends `name`, which is split
        // into first/last during validation and is not a column. Passing it
        // through would have Eloquent silently drop it while the real columns
        // went unwritten.
        $data = $this->userService->update(Auth::id(), $request->payload());

        /*
         * Returns the USER, not `{message, user}`.
         *
         * `success(data, message, status)` — the second argument is the message,
         * and this call site passed `200` into it, so every response came back
         * with `"message": "200"` on screen. Unwrapping also matches the client,
         * which types this endpoint as returning a User.
         */
        return $this->success($data['user'], (string) $data['message']);
    }

    /**
     * Change password.
     *
     * @response array{message: string}
     */
    public function changePassword(UserChangePassword $request): JsonResponse
    {
        $data = $this->userService->changePassword($request->validated());

        return $this->success($data);
    }

    /**
     * Update locale.
     *
     * @response array{message: string}
     */
    public function updateLocale(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', 'max:5', new \App\Rules\EnabledLanguage],
        ]);

        $data = $this->userService->updateLocale($validated);

        return $this->success($data);
    }
}
