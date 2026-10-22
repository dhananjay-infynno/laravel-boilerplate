<?php

namespace App\Services;

use App\Models\User;
use App\Libraries\MediaHelper;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use App\Http\Resources\User\Resource;

class UserService
{
    private User $userObj;

    public function __construct()
    {
        $this->userObj = new User;
    }

    public function resource(int $id)
    {
        $user = $this->userObj->findOrFail($id);

        return $user;
    }

    public function update(int $id, array $inputs = []): array
    {
        $user = $this->resource($id);

        if (isset($inputs[config('media.tags.profile')])) {
            $mediaId = MediaHelper::attachMedia($inputs[config('media.tags.profile')]);
            $user->syncMedia($mediaId, config('media.tags.profile'));
        }

        unset($inputs[config('media.tags.profile')]);
        $user->update($inputs);

        // Guarded. `locale` used to be a required field, so this was safe; it is
        // now optional (a user changing only their timezone should not have to
        // resend it) and an unguarded read here would fatal on "Undefined array
        // key locale".
        if (! empty($inputs['locale'])) {
            App::setLocale($inputs['locale']);
        }

        $data = [
            'message' => __('message.user_profile_update'),
            // refresh() so the response reflects what was written rather than
            // the pre-update model still held in memory.
            'user' => new Resource($user->refresh()),
        ];

        return $data;
    }

    public function changeStatus(object $user, array $inputs = [])
    {
        $user->update($inputs);
        $data = [
            'message' => __('entity.entityUpdated', ['entity' => 'User status']),
            'user' => new Resource($user),
        ];

        return $data;
    }

    public function changePassword(array $inputs): array
    {
        $user = Auth::user();

        $user->update([
            'password' => $inputs['password'],
        ]);

        $data['message'] = __('message.password_change_success');

        return $data;
    }

    public function updateLocale(array $inputs): array
    {
        // Validated by the controller against the operator's allow-list; the
        // raw value used to go straight into the column and into setLocale().
        $locale = strtolower((string) $inputs['locale']);

        Auth::user()->update(['locale' => $locale]);
        App::setLocale($locale);

        $data['message'] = __('setting.updated');

        return $data;
    }
}
