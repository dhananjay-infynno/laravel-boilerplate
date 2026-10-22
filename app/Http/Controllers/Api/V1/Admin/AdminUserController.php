<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SetUserPassword;
use App\Http\Requests\Admin\SetUserRoles;
use App\Http\Requests\Admin\SuspendUser;
use App\Http\Requests\Admin\UpdateUser;
use App\Http\Resources\Admin\AdminUserResource;
use App\Models\User;
use App\Services\Admin\AdminUserService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer administration.
 *
 * The whole group sits behind `admin` (see `bootstrap/app.php`), which requires
 * a staff role and a non-suspended account. Before that middleware existed this
 * area was `auth:api` only — every paying customer could reach it.
 *
 * @tags Admin / Users
 */
#[Group('Admin / Users', weight: 71)]
final class AdminUserController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly AdminUserService $users,
    ) {}

    /**
     * Search customers.
     *
     * Cursor-paginated. Staff accounts are excluded unless `include_staff=1`.
     */
    #[QueryParameter('search', description: 'Email, name, phone, or an exact uuid.')]
    #[QueryParameter('is_suspended', description: 'Filter by suspension state.')]
    #[QueryParameter('status', description: 'active | inactive')]
    #[QueryParameter('include_staff', description: 'Include staff accounts in the results.')]
    #[QueryParameter('per_page', description: 'Default 25, max 100.')]
    public function index(Request $request): JsonResponse
    {
        $page = $this->users->paginate($request->only([
            'search', 'is_suspended', 'status', 'include_staff', 'per_page',
        ]));

        /*
         * Cursors, not page numbers — and no total.
         *
         * `COUNT(*)` over `users` on every keystroke of a search box is the
         * query that takes a table down. The UI shows "load more", which is
         * what an admin scrolling a list actually does.
         *
         * `meta` is the FOURTH argument of `success()`; the third is the HTTP
         * status. Passing it third would have answered 200-shaped data with a
         * status of "array".
         */
        return $this->success(
            AdminUserResource::collection($page->items()),
            null,
            200,
            ['next_cursor' => $page->nextCursor()?->encode()],
        );
    }

    /**
     * One customer: profile, subscription, counts and live sessions.
     *
     * Bound on `uuid` — `User::getRouteKeyName()` is overridden to `id` for the
     * legacy admin routes, so this resolves explicitly rather than relying on
     * a binding that means something different here.
     */
    public function show(string $uuid): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        $data = $this->users->show($user);

        return $this->success([
            'user' => new AdminUserResource($data['user']),
            'counts' => $data['counts'],
            'sessions' => $data['sessions'],
            /*
             * How THIS customer reads money.
             *
             * A support call is two people looking at the same row. If the
             * staff member's `decimal_places` is 2 and the customer's is 0, the
             * customer says "the entry is one thousand" and the panel says
             * `10.00` — and the call is now about the software rather than the
             * problem. Every amount on the customer screens is formatted with
             * these, never with whatever the staff member has set for their own
             * account.
             */
            'display' => $this->users->displaySettings($user),
        ]);
    }

    /**
     * Edit a customer's details and display settings.
     *
     * A patch — only what was submitted changes. Changing the email clears
     * `email_verified_at`, because the new address has not proved it belongs to
     * anybody yet.
     */
    public function update(string $uuid, UpdateUser $request): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $updated = $this->users->updateDetails($actor, $user, $request->validated());

        return $this->success([
            'user' => new AdminUserResource($updated),
            'display' => $this->users->displaySettings($updated),
        ], (string) __('entity.entityUpdated', ['entity' => 'Customer']));
    }

    /**
     * Set a customer's password.
     *
     * Revokes every session and clears the in-app lock. The new password is
     * never returned, never logged, and never echoed — whoever set it has to
     * pass it on out of band, which is the same constraint a reset link
     * imposes and the reason `resetLink` below is the better first choice.
     */
    public function setPassword(string $uuid, SetUserPassword $request): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $this->users->setPassword($actor, $user, (string) $request->validated('password'));

        return $this->success(
            null,
            'Password set. Every session was signed out and the in-app lock cleared.',
        );
    }

    /**
     * Email the customer a password-reset link.
     *
     * Preferred over setting one directly: nobody learns the password, and it
     * proves the customer still controls the address.
     */
    public function resetLink(string $uuid, Request $request): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $this->users->sendResetLink($actor, $user);

        return $this->success(null, 'Reset link sent to '.$user->email.'.');
    }

    /**
     * Suspend or restore an account.
     *
     * Suspending ends every session immediately. Without that the block would
     * only bite when the customer's token expired, which is up to six months.
     */
    public function suspend(string $uuid, SuspendUser $request): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $updated = $this->users->setSuspended(
            $actor,
            $user,
            (bool) $request->validated('is_suspended'),
            $request->validated('reason'),
        );

        return $this->success(
            new AdminUserResource($updated),
            (string) __('entity.entityUpdated', ['entity' => 'Account']),
        );
    }

    /**
     * Replace the roles held by this account.
     *
     * Until this existed, roles could be created in the admin UI and assigned
     * only by `php artisan role:assign` — so every staffing change needed a
     * shell on the server, and in practice people share one login instead.
     *
     * The escalation guards live in the service: not your own roles, not a
     * colleague without `users.manage_staff`, and never a role granting a
     * permission you do not hold yourself.
     */
    public function setRoles(string $uuid, SetUserRoles $request): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $updated = $this->users->setRoles($actor, $user, $request->validated('roles', []));

        return $this->success(
            new AdminUserResource($updated),
            (string) __('entity.entityUpdated', ['entity' => 'Roles']),
        );
    }
}
