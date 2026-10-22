<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Every permission the system knows about.
 *
 * ── Why an enum and not just rows in a table ────────────────────────────────
 *
 * Roles are DATA — created, renamed and re-scoped by a super-admin at runtime,
 * which is the point of role-based access control. Permissions are not: each
 * one corresponds to a line of code that checks it, so a permission with no
 * check is decoration and a check with no permission is a crash. Keeping the
 * list here means the two cannot drift, the seeder has something to seed from,
 * and the admin UI has something to render checkboxes for.
 *
 * So: add a case here, tick it on a role. `super-admin` picks it up with no
 * seeder run at all — see `SUPER_ADMIN_ROLE` below — and `php artisan
 * permission:sync` creates the row every other role needs in order to be given
 * it. Never invent permission strings at the call site.
 *
 * ── This replaced hardcoded role names ─────────────────────────────────────
 *
 * The first version of the admin area checked `hasAnyRole(['super-admin',
 * 'admin', 'support'])` in middleware. That is not access control, it is a
 * longer if-statement: creating a "billing" role meant editing PHP and
 * deploying, and nobody could ever be given half of what an admin can do.
 * Every check now asks what someone may DO, never who they are.
 */
enum Permission: string
{
    /**
     * The one role name this application knows by heart.
     *
     * ── Why exactly one, and why it lives here ──────────────────────────────
     *
     * Every other role is data: named, re-scoped and deleted by a human. This
     * one is a floor. Something has to hold every permission unconditionally,
     * or the system has a state it cannot recover from — add a case to this
     * enum in a deploy, and nobody holds it, so nobody can grant it, so nobody
     * can ever hold it. The keys locked inside the building.
     *
     * So `super-admin` is resolved in code (`AppServiceProvider` installs a
     * `Gate::before` for it) rather than from rows in `role_has_permissions`.
     * A new case here is held by this role the moment the file is saved — no
     * seeder run, no migration, no window where the panel is half-broken.
     *
     * It sits on the Permission enum because this file is where the access
     * vocabulary lives, and because the two facts are one fact: the set of
     * permissions, and who is guaranteed to have all of them.
     */
    public const SUPER_ADMIN_ROLE = 'super-admin';

    /*
     * The front door. Everything else is pointless without it, and it is what
     * `EnsureAdmin` tests — so "is this person staff" is itself a permission a
     * role either carries or does not, rather than a list of names in code.
     */
    case AdminAccess = 'admin.access';

    case StatsView = 'stats.view';

    case UsersView = 'users.view';
    case UsersSuspend = 'users.suspend';

    /**
     * Change a customer's own details — name, phone, email, their display
     * settings, and their password.
     *
     * ── Separate from `users.suspend`, deliberately ─────────────────────────
     *
     * Suspension is loud and reversible: the customer is told, and restoring
     * puts everything back. Editing is quiet and is not. Changing an email
     * moves where password resets are delivered; setting a password is
     * indistinguishable, afterwards, from the customer having set it
     * themselves. Those are account-takeover primitives, and they belong to
     * whoever is trusted with them rather than to everyone who can answer a
     * support ticket.
     *
     * Every edit here is audited with before and after values — except the
     * password, which is recorded as having happened and never captured.
     */
    case UsersUpdate = 'users.update';

    /**
     * Act on an account that itself holds `admin.access`.
     *
     * Separate from `users.suspend` deliberately: without it, anyone who can
     * suspend a customer can suspend every colleague, which is both a hostage
     * situation and the first thing a compromised staff account would do.
     */
    case UsersManageStaff = 'users.manage_staff';

    /**
     * See invoices, payments and webhook deliveries.
     *
     * Separate from `users.view` deliberately. Someone answering "why can I
     * not log in" needs the customer screen; someone answering "I paid and I
     * am still locked out" needs payment history — and those are different
     * jobs in most teams. Billing data is also the most sensitive thing here:
     * amounts, methods and failure reasons.
     */
    case BillingView = 'billing.view';

    /**
     * Re-read a subscription from the gateway and apply what it says.
     *
     * Not an override — it grants nothing by hand, which is why it is a
     * separate, safe-to-give permission rather than part of a broader billing
     * write. Entitlements still come only from verified gateway truth.
     */
    case BillingReconcile = 'billing.reconcile';

    /**
     * Read a customer's accounts, balances and transactions.
     *
     * ── The most sensitive permission here, by a distance ───────────────────
     *
     * Everything else in this panel is metadata about an account. This is the
     * cashbook itself: what somebody earns, what they spend it on, who they
     * pay. The admin API was built without it on purpose — counts answered
     * every support question that had come up, and reading the ledger is a
     * different kind of power from suspending a login.
     *
     * It exists now because disputes need it: "the app lost my entry", "my
     * balance is wrong", "this transfer never arrived". Those cannot be
     * answered from a count.
     *
     * So it is its own permission, off by default in every seeded role
     * including `admin`, and every time somebody opens a customer's books it
     * is written to the audit log. Read access that leaves no trace is the
     * kind that gets misused.
     */
    case LedgerView = 'ledger.view';

    case RolesView = 'roles.view';

    /**
     * Create roles and change what they can do — including their own.
     *
     * The keys to the building. Anyone holding this can grant themselves
     * anything else in this enum, so it belongs to one or two people.
     */
    case RolesManage = 'roles.manage';

    case AuditView = 'audit.view';

    case SettingsView = 'settings.view';

    /** Applies to every customer at once, which is why it is its own permission. */
    case SettingsUpdate = 'settings.update';

    /**
     * Human label for the admin UI. Checkboxes reading `users.manage_staff`
     * are how someone ticks the wrong one.
     */
    public function label(): string
    {
        return match ($this) {
            self::AdminAccess => 'Sign in to the admin area',
            self::StatsView => 'See the dashboard figures',
            self::UsersView => 'Search and view customers',
            self::UsersSuspend => 'Suspend and restore customers',
            self::UsersUpdate => 'Edit customer details and reset passwords',
            self::UsersManageStaff => 'Act on staff accounts',
            self::BillingView => 'See invoices, payments and webhooks',
            self::BillingReconcile => 'Renew subscriptions from the gateway and send payment links',
            self::LedgerView => 'Read customer accounts and transactions',
            self::RolesView => 'View roles and permissions',
            self::RolesManage => 'Create roles and change permissions',
            self::AuditView => 'Read the audit log',
            self::SettingsView => 'View global settings',
            self::SettingsUpdate => 'Change global settings',
        };
    }

    /** Grouping for the permissions screen. */
    public function group(): string
    {
        return match ($this) {
            self::AdminAccess, self::StatsView => 'Access',
            self::UsersView, self::UsersSuspend, self::UsersUpdate, self::UsersManageStaff => 'Customers',
            self::BillingView, self::BillingReconcile => 'Billing',
            self::LedgerView => 'Ledger',
            self::RolesView, self::RolesManage => 'Roles',
            self::AuditView => 'Audit',
            self::SettingsView, self::SettingsUpdate => 'Settings',
        };
    }

    /**
     * Granting this implies the others.
     *
     * Managing roles without seeing them, or suspending customers without being
     * able to find one, are states the UI should never be able to produce. The
     * seeder and the role service both expand through this, so a role saved
     * with a nonsense combination is not possible rather than merely discouraged.
     *
     * @return list<self>
     */
    public function implies(): array
    {
        return match ($this) {
            self::RolesManage => [self::RolesView],
            self::SettingsUpdate => [self::SettingsView],
            self::UsersSuspend, self::UsersUpdate, self::UsersManageStaff => [self::UsersView],
            // Reconciling without being able to see the result is a button
            // that reports "changed" into a screen you cannot open.
            self::BillingReconcile => [self::BillingView],
            // Reading somebody's books without being able to find them is not
            // a state worth allowing.
            self::LedgerView => [self::UsersView],
            default => [],
        };
    }

    /**
     * Expand a set of permissions to include everything they imply.
     *
     * `admin.access` is added to any non-empty set: a role that can do
     * something in the admin area but cannot reach it is a role that silently
     * does nothing.
     *
     * @param  iterable<self|string>  $permissions
     * @return list<string>
     */
    public static function expand(iterable $permissions): array
    {
        $resolved = [];

        foreach ($permissions as $permission) {
            $case = $permission instanceof self ? $permission : self::tryFrom((string) $permission);

            if ($case === null) {
                continue;
            }

            $resolved[$case->value] = true;

            foreach ($case->implies() as $implied) {
                $resolved[$implied->value] = true;
            }
        }

        if ($resolved !== []) {
            $resolved[self::AdminAccess->value] = true;
        }

        return array_keys($resolved);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
