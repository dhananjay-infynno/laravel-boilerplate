<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\Permission;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Subscription;
use App\Models\User;
use App\Services\UserSessionService;
use App\Support\Currency;
use App\Support\Language;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Staff-side reads and writes against customer accounts.
 *
 * ── The ledger is NOT readable from here ────────────────────────────────────
 *
 * Nothing in this class returns entries, amounts or balances. Support can see
 * that an account exists, whether it is paid for, how many accounts and entries
 * it holds, and when it was last used — the facts needed to answer "is my
 * subscription active" and "why can I not log in".
 *
 * Reading somebody's actual cashbook is a different power with different
 * consequences, and the counts below answer every support question that has
 * come up without it. If a genuine need appears, it should arrive as its own
 * endpoint with its own permission, written to the audit log on every read —
 * not by quietly widening this one.
 */
final readonly class AdminUserService
{
    public function __construct(
        private AuditLogger $audit,
        private UserSessionService $sessions,
    ) {}

    /**
     * Search customers.
     *
     * Cursor pagination, like every other list in this app: an admin scrolling
     * a user table is the one place someone WILL page deeply, and `OFFSET` gets
     * linearly slower the further they go.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, User>
     */
    public function paginate(array $filters): CursorPaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return User::query()
            /*
             * `activeSubscription`, not `subscriptions`.
             *
             * It is a `latestOfMany` HasOne scoped to the non-terminal
             * statuses, so the list shows the one that governs access rather
             * than whichever cancelled row happens to sort first. Eager loaded
             * because a user table without it is one query per row.
             *
             * ── The columns MUST be table-qualified ────────────────────────
             *
             * `latestOfMany` does not fetch rows directly — it joins the
             * relation against a `MAX(id) … GROUP BY user_id` subquery aliased
             * `latestOfMany`. That alias also exposes `user_id`, so the short
             * form `activeSubscription:id,user_id,…` compiles to a SELECT with
             * two candidate `user_id` columns:
             *
             *   SQLSTATE[23000]: 1052 Column 'user_id' in field list is ambiguous
             *
             * The colon syntax cannot express a prefix, so this is a closure.
             * `plan` comes with it: the table shows the plan name, and the
             * resource returns null for it unless the relation is loaded —
             * which is why the column read "active" with no plan beside it.
             */
            ->with([
                'activeSubscription' => fn ($query) => $query->select([
                    'subscriptions.id',
                    'subscriptions.user_id',
                    'subscriptions.uuid',
                    'subscriptions.plan_id',
                    'subscriptions.status',
                    'subscriptions.current_period_end',
                    'subscriptions.trial_ends_at',
                ]),
                'activeSubscription.plan:id,code,name',
            ])
            ->withCount(['accounts', 'entries'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                /*
                 * Grouped, and that matters.
                 *
                 * Without the closure these ORs would escape the surrounding
                 * WHERE and dissolve every filter beside them — a suspended-only
                 * search would quietly return everybody whose email matched.
                 */
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('email', 'like', "{$search}%")
                        ->orWhere('first_name', 'like', "{$search}%")
                        ->orWhere('last_name', 'like', "{$search}%")
                        ->orWhere('mobile_no', 'like', "{$search}%")
                        // Exact only: a uuid prefix search cannot use the index
                        // and there is no reason to type half of one.
                        ->orWhere('uuid', $search);
                });
            })
            ->when(
                isset($filters['is_suspended']),
                fn (Builder $query) => $query->where('is_suspended', (bool) $filters['is_suspended']),
            )
            ->when(
                ! empty($filters['status']),
                fn (Builder $query) => $query->where('status', $filters['status']),
            )
            /*
             * Staff are hidden from the customer list by default.
             *
             * They are not customers, and leaving them in means the first page
             * of a support search is full of colleagues. `include_staff` brings
             * them back for the rare case of looking one up.
             *
             * Defined by the PERMISSION, not by a list of role names: "staff"
             * means "can reach the admin area", so a role invented next month
             * is covered without anyone remembering to add it here.
             */
            ->when(
                empty($filters['include_staff']),
                fn (Builder $query) => $query->whereDoesntHave(
                    'roles',
                    fn (Builder $roles) => $roles->whereHas(
                        'permissions',
                        fn (Builder $permissions) => $permissions->where(
                            'name',
                            Permission::AdminAccess->value,
                        ),
                    ),
                ),
            )
            ->orderByDesc('id')
            ->cursorPaginate(min((int) ($filters['per_page'] ?? 25), 100));
    }

    /**
     * One customer, with the facts support actually needs.
     *
     * @return array<string, mixed>
     */
    public function show(User $user): array
    {
        $user->loadMissing([
            'activeSubscription.plan:id,code,name',
            'roles:id,name',
        ]);

        return [
            'user' => $user,
            'counts' => [
                'accounts' => Account::query()->where('user_id', $user->id)->count(),
                'entries' => Entry::query()->where('user_id', $user->id)->count(),
            ],
            /*
             * Live sessions, read straight off the model's own scopes.
             *
             * `UserSessionService` has no list method — it starts, ends and
             * revokes. Adding one there purely for this screen would put a
             * read-only admin concern in the middle of the class that owns
             * session lifecycle.
             */
            'sessions' => $user->sessions()
                ->active()
                ->latest('last_activity_at')
                ->limit(10)
                ->get(),
        ];
    }

    /**
     * How one customer reads money, for the admin screens.
     *
     * ── Staff must never see their own settings on a customer's books ───────
     *
     * `decimal_places` shifts where the decimal point falls, so the SAME stored
     * row renders as `1,000`, `100.0` or `10.00` depending on whose preference
     * is applied. Applying the staff member's would mean the panel and the
     * customer's own app disagree about a figure — on the one screen whose job
     * is to settle exactly that kind of disagreement.
     *
     * Returned on the customer detail response and consumed by
     * `useCustomerMoneyFormat` on the web side.
     *
     * @return array{decimal_places: int, currency_code: string, currency_symbol: string, locale: string, language: string}
     */
    public function displaySettings(User $user): array
    {
        $user->loadMissing('settings');

        $code = strtoupper((string) ($user->currency_code ?: Currency::fallback()));

        return [
            'decimal_places' => (int) ($user->settings->decimal_places ?? 2),
            'currency_code' => $code,
            'currency_symbol' => Currency::symbol($code),
            /*
             * A BCP 47 tag for dates and numbers, derived from the customer's
             * language — `hi` becomes `hi-IN`. It used to send the raw `en`
             * from `user_settings.language`, which is not a formatting locale.
             * Digit grouping itself follows the currency (1,00,000 for INR),
             * which the client resolves from `currency_code`.
             */
            'locale' => Language::intl($user->locale),
            // What they chose, even if it has since been switched off.
            'language' => Language::exists($user->locale) ? strtolower((string) $user->locale) : Language::fallback(),
        ];
    }

    /**
     * Edit a customer's own details.
     *
     * ── What this can change, and the two that need care ────────────────────
     *
     * Name, phone and their display settings are ordinary corrections — a typo
     * at signup, a number that changed, a decimal setting somebody cannot find.
     *
     * EMAIL is different. It is the login identifier and it is where password
     * resets are delivered, so changing it moves control of the account. It is
     * therefore audited with both addresses, and `email_verified_at` is cleared
     * — the new address has not proved it belongs to anybody, and a verified
     * flag that was never earned is worse than no flag. The customer verifies
     * it the ordinary way.
     *
     * PASSWORD is handled separately, in `setPassword()`, because it deserves
     * its own guards and its own audit shape.
     *
     * @param  array<string, mixed>  $input
     * @return User the refreshed record
     */
    public function updateDetails(User $actor, User $user, array $input): User
    {
        $this->guardTarget($actor, $user, 'edit');

        $user->loadMissing('settings');

        $before = [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'mobile_no' => $user->mobile_no,
            'email' => $user->email,
        ];

        $userChanges = array_intersect_key($input, array_flip([
            'first_name', 'last_name', 'mobile_no', 'country_code', 'currency_code',
        ]));

        // Language is `users.locale` — it decides which language their emails
        // and push arrive in, not just the app.
        if (array_key_exists('language', $input)) {
            $userChanges['locale'] = strtolower((string) $input['language']);
        }

        $emailChanged = array_key_exists('email', $input)
            && strcasecmp((string) $input['email'], (string) $user->email) !== 0;

        if ($emailChanged) {
            $userChanges['email'] = $input['email'];
            /*
             * Unverified again, always.
             *
             * Carrying the old verification across would mark an address as
             * proven that nobody has ever clicked a link on — and every
             * "verified email" check downstream would be answering about a
             * different address than the one it is looking at.
             */
            $userChanges['email_verified_at'] = null;
        }

        if ($userChanges !== []) {
            $user->forceFill($userChanges)->save();
        }

        // Display settings live on `user_settings`, and only these are
        // staff-editable. Theme and the lock belong to the person using the app.
        $settingChanges = array_intersect_key($input, array_flip([
            'decimal_places', 'date_format',
        ]));

        if ($settingChanges !== [] && $user->settings !== null) {
            $user->settings->update($settingChanges);
        }

        $user->refresh()->loadMissing('settings');

        $this->audit->record($actor, 'user.updated', $user, [
            'before' => $before,
            'after' => [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'mobile_no' => $user->mobile_no,
                'email' => $user->email,
            ],
            'settings' => $settingChanges + (array_key_exists('locale', $userChanges) ? ['language' => $userChanges['locale']] : []),
            'email_reverified' => $emailChanged,
        ]);

        return $user;
    }

    /**
     * Set a customer's password on their behalf.
     *
     * ── Why this exists at all, and what it costs ───────────────────────────
     *
     * A password somebody else chose is indistinguishable, afterwards, from one
     * the customer chose — so this is the single most abusable action in the
     * panel, and the only defence is that it is narrow, guarded and recorded.
     *
     * Three guards, each for a different failure:
     *
     * 1. `guardTarget` — not yourself (use the ordinary change-password flow,
     *    which asks for the current one), and not a colleague unless you hold
     *    `users.manage_staff`.
     * 2. Every session is revoked. Without that, a device already signed in
     *    keeps its bearer token and the reset achieves nothing against the
     *    thing it is usually reached for — a suspected compromise.
     * 3. The audit entry records THAT it happened and never what to. The plain
     *    password is not logged, not echoed in the response, and not returned
     *    to the caller; whoever set it has to communicate it out of band, which
     *    is the same constraint a reset link would impose.
     *
     * `sendResetLink()` is the better tool for most cases and the UI offers it
     * first — nobody learns the password, including the staff member.
     */
    public function setPassword(User $actor, User $user, string $password): void
    {
        $this->guardTarget($actor, $user, 'set a password for');

        $user->forceFill([
            'password' => Hash::make($password),
            // Whatever the lock code was, the person who knew it may be the
            // reason this reset is happening.
            'app_pin_hash' => null,
            'pin_enabled' => false,
            'biometric_enabled' => false,
        ])->save();

        $this->sessions->endAll($user);

        $this->audit->record($actor, 'user.password_set', $user, [
            'sessions_revoked' => true,
            'app_lock_cleared' => true,
        ]);
    }

    /**
     * Email the customer a password-reset link.
     *
     * ── The one to reach for first ──────────────────────────────────────────
     *
     * Nobody learns the password, including the staff member who pressed the
     * button, so there is nothing to leak in a chat log and nothing to have to
     * read out over a phone line. It also proves the customer still controls
     * the address, which setting a password directly does not.
     *
     * Sessions are deliberately left alone: this is a request, not a change,
     * and signing somebody out over a link they may never click would be a
     * support action with a side effect the customer did not ask for.
     * `setPassword()` is the one that ends sessions, because that one is a
     * change.
     */
    public function sendResetLink(User $actor, User $user): void
    {
        $this->guardTarget($actor, $user, 'send a reset link for');

        Password::broker()->sendResetLink(['email' => $user->email]);

        $this->audit->record($actor, 'user.reset_link_sent', $user, [
            // The address, so the log answers "where did it go" — which is the
            // question when somebody says they never received it.
            'email' => $user->email,
        ]);
    }

    /**
     * Shared guards for acting on somebody's account.
     *
     * The same two rules as suspension, and for the same reasons — see
     * `setSuspended`. Kept in one place so a third staff-facing write cannot
     * quietly ship with only one of them.
     */
    private function guardTarget(User $actor, User $user, string $verb): void
    {
        if ((int) $actor->id === (int) $user->id) {
            throw new ConflictHttpException(
                "You cannot {$verb} your own account here. Use your own settings."
            );
        }

        if (
            $user->can(Permission::AdminAccess->value)
            && ! $actor->can(Permission::UsersManageStaff->value)
        ) {
            throw new AccessDeniedHttpException(
                'You do not have permission to act on staff accounts.'
            );
        }
    }

    /**
     * Suspend or restore an account.
     *
     * @return User the refreshed record
     */
    public function setSuspended(User $actor, User $user, bool $suspended, ?string $reason): User
    {
        /*
         * THREE guards, and each has a different failure in mind.
         *
         * 1. Not yourself. An admin who suspends their own account is locked
         *    out by `EnsureAdmin`, which checks `is_suspended` — and the only
         *    way back in is the one door they just closed.
         */
        if ((int) $actor->id === (int) $user->id) {
            throw new ConflictHttpException('You cannot suspend your own account.');
        }

        /*
         * 2. Acting on a COLLEAGUE needs its own permission.
         *
         * Otherwise anyone who can suspend a customer can disable every
         * colleague — a hostage situation, and the first thing a compromised
         * staff account would do.
         *
         * "Colleague" is `admin.access`, not a role name: a role created next
         * month is protected the moment it is given the front door, with
         * nobody having to remember this line exists.
         */
        if (
            $user->can(Permission::AdminAccess->value)
            && ! $actor->can(Permission::UsersManageStaff->value)
        ) {
            throw new AccessDeniedHttpException(
                'You do not have permission to act on staff accounts.'
            );
        }

        // 3. A reason is required to suspend. Not to restore — undoing a
        //    mistake should never be the harder of the two.
        if ($suspended && ($reason === null || trim($reason) === '')) {
            throw new ConflictHttpException('A reason is required to suspend an account.');
        }

        $user->forceFill([
            'is_suspended' => $suspended,
            'suspended_reason' => $suspended ? trim((string) $reason) : null,
        ])->save();

        /*
         * End every session on suspension.
         *
         * Without this the block only takes effect when their token expires —
         * up to six months, per `Passport::personalAccessTokensExpireIn`. An
         * account suspended for abuse that keeps working until spring is not
         * suspended.
         */
        if ($suspended) {
            $this->sessions->endAll($user, 'suspended');
        }

        $this->audit->record(
            $actor,
            $suspended ? 'user.suspended' : 'user.restored',
            $user,
            array_filter([
                'email' => $user->email,
                'reason' => $suspended ? trim((string) $reason) : null,
            ]),
        );

        return $user->refresh();
    }

    /**
     * Replace the roles held by one account.
     *
     * ── Why this had to exist ───────────────────────────────────────────────
     *
     * Roles could be created in the admin UI and assigned only by
     * `php artisan role:assign` — so the roles screen produced things nobody
     * could be given, and every staffing change needed a shell on the server.
     * A permission system nobody can hand out is a permission system that
     * everybody routes around by sharing the owner's login.
     *
     * @param  list<string>  $roleNames
     */
    public function setRoles(User $actor, User $user, array $roleNames): User
    {
        /*
         * 1. NEVER YOUR OWN ROLES.
         *
         * Both directions are bad. Upward is self-promotion: the check in (2)
         * stops you granting what you do not hold, but re-granting yourself a
         * role you are in the middle of editing is a loop worth closing
         * outright. Downward is a lockout with no way back — the only account
         * that could restore you is the one you just demoted.
         *
         * Somebody genuinely changing their own access has `role:assign` on
         * the server, which is a deliberate act rather than a misclick.
         */
        if ((int) $actor->id === (int) $user->id) {
            throw new ConflictHttpException(
                'You cannot change your own roles. Ask another admin, or use the console.'
            );
        }

        // 2. Acting on a colleague is its own permission — same rule as
        //    suspension, and "colleague" is `admin.access`, not a role name.
        if (
            $user->can(Permission::AdminAccess->value)
            && ! $actor->can(Permission::UsersManageStaff->value)
        ) {
            throw new AccessDeniedHttpException(
                'You do not have permission to act on staff accounts.'
            );
        }

        $roles = Role::query()
            ->where('guard_name', 'api')
            ->whereIn('name', $roleNames)
            ->with('permissions:id,name')
            ->get();

        if ($roles->count() !== count(array_unique($roleNames))) {
            throw new ConflictHttpException('One of those roles no longer exists.');
        }

        /*
         * 3. NOBODY GRANTS WHAT THEY DO NOT HOLD.
         *
         * The same check as `RoleService::resolve`, and for the same reason:
         * without it, anyone who can assign roles can assign themselves a
         * proxy. Handing somebody else a role carrying `roles.manage` when you
         * do not have it is escalation with one extra step — they can then
         * grant it straight back to you.
         */
        $exceeded = $roles
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->unique()
            ->reject(fn (string $permission) => $actor->can($permission))
            ->values();

        if ($exceeded->isNotEmpty()) {
            throw new ConflictHttpException(
                'That role grants permissions you do not hold yourself: '
                .$exceeded->implode(', ')
            );
        }

        $before = $user->roles->pluck('name')->sort()->values()->all();

        /*
         * `user` is preserved regardless of what was submitted.
         *
         * Registration assigns it by name and parts of the app read it. A
         * staffing change should never be able to strip somebody's customer
         * role as a side effect — they still have their own ledger.
         */
        $names = $roles->pluck('name')->all();

        if (in_array('user', $before, true) && ! in_array('user', $names, true)) {
            $names[] = 'user';
        }

        $user->syncRoles($names);

        $this->audit->record($actor, 'user.roles_changed', $user, [
            'email' => $user->email,
            'before' => $before,
            'after' => collect($names)->sort()->values()->all(),
        ]);

        return $user->refresh()->load('roles:id,name');
    }
}
