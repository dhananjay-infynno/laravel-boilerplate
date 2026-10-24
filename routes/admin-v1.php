<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\AdminAuditController;
use App\Http\Controllers\Api\V1\Admin\AdminBillingController;
use App\Http\Controllers\Api\V1\Admin\AdminLedgerController;
use App\Http\Controllers\Api\V1\Admin\AdminRoleController;
use App\Http\Controllers\Api\V1\Admin\AdminStatsController;
use App\Http\Controllers\Api\V1\Admin\AdminUserController;
use App\Http\Controllers\Api\V1\Admin\SettingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| /api/v1/admin
|--------------------------------------------------------------------------
|
| ── Two layers, and they answer different questions ───────────────────────
|
| `admin`      may this person be in here at all — authenticated, not
|              suspended, and holding `admin.access`.
| `permission` may they do THIS — named per route.
|
| Routes name a PERMISSION, never a role. Roles are data: created and
| re-scoped at runtime by anyone holding `roles.manage`, so a "billing" role
| that can read the dashboard and nothing else is a few clicks rather than a
| deploy. Nothing in this file needs to know such a role exists.
|
| ── What this replaced ────────────────────────────────────────────────────
|
| Originally `['auth:api', 'notification-read']` and nothing more. `auth:api`
| answers "is somebody signed in", so every customer in the system could call
| `POST /admin/users/{id}/change-status` — bound on a sequential primary key —
| and deactivate any account. The first fix hardcoded role names in middleware,
| which was not much better: adding a role meant editing PHP.
*/
Route::group(['middleware' => ['auth:api', 'admin', 'notification-read']], function (): void {
    Route::get('stats', AdminStatsController::class)
        ->middleware('permission:stats.view');

    Route::controller(AdminUserController::class)->group(function (): void {
        Route::get('users', 'index')->middleware('permission:users.view');
        Route::get('users/{uuid}', 'show')->middleware('permission:users.view');

        /*
         * `users.suspend` covers customers. Acting on a COLLEAGUE additionally
         * needs `users.manage_staff`, checked in `AdminUserService` — the
         * distinction depends on who the subject is, which a route cannot know.
         */
        Route::post('users/{uuid}/suspend', 'suspend')
            ->middleware('permission:users.suspend');

        /*
         * Editing a customer's own details.
         *
         * `users.update`, not `users.suspend`. Suspension is loud and
         * reversible; changing an email moves where password resets are
         * delivered, and setting a password is an account takeover with a
         * form around it. Different powers, different permission — and the
         * same `users.manage_staff` rule applies on top when the target is a
         * colleague, checked in the service.
         */
        Route::patch('users/{uuid}', 'update')
            ->middleware('permission:users.update');

        Route::post('users/{uuid}/password', 'setPassword')
            ->middleware('permission:users.update');

        // The safer half of the same job: nobody learns the password.
        Route::post('users/{uuid}/reset-link', 'resetLink')
            ->middleware('permission:users.update');

        /*
         * Staffing. `roles.manage`, not `users.suspend` — handing somebody a
         * role is the same authority as editing what that role grants, and
         * anyone who can do one can reach the other through it.
         */
        Route::put('users/{uuid}/roles', 'setRoles')
            ->middleware('permission:roles.manage');
    });

    Route::get('audit', [AdminAuditController::class, 'index'])
        ->middleware('permission:audit.view');

    /*
     * The customer's own books. `ledger.view` is separate from `users.view`
     * and off by default in every seeded role — see the permission's docblock.
     * Every open is written to the audit log.
     */
    Route::controller(AdminLedgerController::class)->group(function (): void {
        Route::get('users/{uuid}/accounts', 'accounts')->middleware('permission:ledger.view');
        Route::get('users/{uuid}/entries', 'entries')->middleware('permission:ledger.view');
        Route::get('users/{uuid}/parties', 'parties')->middleware('permission:ledger.view');
        Route::get('transactions', 'allEntries')->middleware('permission:ledger.view');
    });

    /*
     * Billing. Read-only apart from `reconcile`, which sets nothing by hand —
     * it re-reads the gateway and applies what it says, so entitlements still
     * come only from verified gateway truth.
     */
    Route::controller(AdminBillingController::class)->group(function (): void {
        Route::get('users/{uuid}/billing', 'forUser')->middleware('permission:billing.view');
        Route::get('payments', 'payments')->middleware('permission:billing.view');
        Route::get('payment-events', 'events')->middleware('permission:billing.view');
        Route::get('upcoming-payments', 'upcoming')->middleware('permission:billing.view');

        /*
         * Renew: recover charges Razorpay made that we never recorded, sync,
         * and optionally send the customer the link for an unpaid cycle.
         * `billing.reconcile` — it grants nothing Razorpay was not paid for, so
         * it is the same power as the reconcile it replaces, plus a message.
         */
        Route::post('subscriptions/{uuid}/renew', 'renew')
            ->middleware('permission:billing.reconcile');

        // Old path, same action without the link. See the controller.
        Route::post('subscriptions/{uuid}/reconcile', 'reconcile')
            ->middleware('permission:billing.reconcile');
    });

    Route::controller(AdminRoleController::class)->group(function (): void {
        Route::get('roles', 'index')->middleware('permission:roles.view');
        Route::post('roles', 'store')->middleware('permission:roles.manage');
        Route::put('roles/{role}', 'update')->middleware('permission:roles.manage');
        Route::delete('roles/{role}', 'destroy')->middleware('permission:roles.manage');
    });

    Route::controller(SettingController::class)->group(function (): void {
        Route::get('settings', 'index')->middleware('permission:settings.view');
        Route::put('settings', 'update')->middleware('permission:settings.update');
    });
});
