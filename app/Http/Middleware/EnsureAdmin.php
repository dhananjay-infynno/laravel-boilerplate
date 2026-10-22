<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Permission;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The front door to `/api/v1/admin`.
 *
 * ── What this closes ────────────────────────────────────────────────────────
 *
 * The admin group was behind `auth:api` and NOTHING ELSE — which answers "is
 * somebody signed in", not "may this person be here". Every paying customer
 * could call `POST /api/v1/admin/users/{user}/change-status`, bound on a
 * sequential primary key, and deactivate any account in the system.
 *
 * ── It tests a PERMISSION, not a list of role names ────────────────────────
 *
 * The first fix checked `hasAnyRole(['super-admin', 'admin', 'support'])`. That
 * is not access control; it is a longer if-statement. Adding a "billing" role
 * meant editing PHP and deploying, and nobody could be given part of what an
 * admin can do.
 *
 * Now it asks for `admin.access`. Roles are data — created and re-scoped at
 * runtime by anyone holding `roles.manage` — and this middleware neither knows
 * nor cares what they are called. Per-route authority is Spatie's
 * `permission:` middleware; this is only the door.
 */
final class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            // Unauthenticated is `auth:api`'s answer to give, and it has
            // already given it by the time this runs.
            return $next($request);
        }

        /*
         * A suspended account holds no authority, whatever its role.
         *
         * Checked BEFORE the permission, because suspension is how access is
         * removed in a hurry — after someone leaves, or while an incident is
         * being looked at. If it did not apply here, the one account type where
         * it matters most is the one it would not cover.
         */
        if ($user->is_suspended) {
            throw new AccessDeniedHttpException('This account is suspended.');
        }

        if (! $user->can(Permission::AdminAccess->value)) {
            /*
             * 403, not 404.
             *
             * Hiding the admin API behind a 404 buys nothing here: the routes
             * are in a published OpenAPI document, and whoever is asking is
             * already authenticated and identifiable. An honest 403 is easier
             * to support and much easier to spot when someone starts probing.
             */
            throw new AccessDeniedHttpException('You do not have access to the admin area.');
        }

        return $next($request);
    }
}
