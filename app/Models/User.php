<?php

namespace App\Models;

use App\Enums\Permission as PermissionEnum;
use App\Enums\UserStatus;
use App\Observers\UserObserver;
use App\Traits\BaseModel;
use App\Traits\HasUuid;
use Plank\Mediable\Mediable;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Passport\Contracts\OAuthenticatable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Contracts\Translation\HasLocalePreference;

/**
 * @property UserStatus $status
 */
#[ObservedBy(UserObserver::class)]
class User extends Authenticatable implements HasLocalePreference, OAuthenticatable
{
    /**
     * HasUuid: the users table carries a NOT NULL unique `uuid`. Without this
     * trait every registration dies with "Field 'uuid' doesn't have a default
     * value" — a bug that cost an afternoon the first time round.
     *
     * HasFactory: absent from the boilerplate's User, and User::factory() is
     * used throughout the test suite.
     */
    use BaseModel, HasApiTokens, HasFactory, HasRoles, HasUuid, Mediable, Notifiable, SoftDeletes;

    /**
     * Route-model binding stays on the primary key.
     *
     * HasUuid would otherwise switch this to `uuid`, silently breaking the
     * existing admin route `users/{user}/change-status`. The public API never
     * routes to a user by key — it uses /me — so there is nothing to gain and a
     * broken admin panel to lose.
     */
    public function getRouteKeyName(): string
    {
        return 'id';
    }

    /**
     * Columns the resource serialises on top of `$fillable`.
     *
     * ── `uuid` was missing here, and it broke push on BOTH clients ──────────
     *
     * `BaseModel::getQueryFields()` is `$queryable + $fillable`, and
     * `$queryable` defaults to `['id']` when a model does not declare it. Every
     * other model in this app declares `['id', 'uuid', 'created_at']`; User did
     * not. `uuid` is a real column, NOT NULL and unique since the FinTrack
     * migration — it simply never reached a response body.
     *
     * So `/me` returned a user with no `uuid`, and both clients read
     * `user?.uuid` to key their per-user effects. The push-token sync is
     * written as:
     *
     *     if (!userUuid) return;
     *
     * which meant it returned immediately, forever, on web and mobile alike.
     * Permission could be granted, Firebase perfectly configured, and no token
     * was ever sent to the server — `fcm:test` reported "no device tokens on
     * record" for an account signed in on two devices.
     *
     * It also quietly disabled the per-user namespacing of every React Query
     * key: they all collapsed to `undefined`, so two accounts on one browser
     * shared a cache that was written to look isolated.
     *
     * `id` stays alongside it: this table's admin routes bind on the primary
     * key (see `getRouteKeyName` above), and the existing panel expects it.
     *
     * @var list<string>
     */
    public array $queryable = ['id', 'uuid', 'created_at'];

    protected $fillable = [
        'first_name',
        'last_name',
        'username',
        'email',
        'locale',
        'status',
        'password',
        'country_code',
        'mobile_no',
        'email_verified_at',
        'last_login_at',
        'created_at',
        // FinTrack
        'currency_code',
        'timezone',
        'phone',
        'phone_verified_at',
        'trial_ends_at',
        'current_session_id',
        'last_login_ip',
        'registration_source',
        'referred_by_user_id',
        'is_suspended',
        'suspended_reason',
        // Starts the 30-day erasure clock. `accounts:purge` reads it.
        'deletion_requested_at',
        // Billing identity. Snapshot onto the invoice at issue time, so editing
        // these never rewrites a document already filed.
        'billing_name',
        'billing_address',
        'billing_city',
        'billing_postal_code',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // Credential material. Must never appear in a response or a log.
        'app_pin_hash',
        'current_session_id',
    ];

    protected $guard_name = 'api';

    /** Accessors and Mutators */
    protected $appends = ['name', 'display_status', 'display_mobile_no'];

    protected $relationship = [
        'user_device' => [
            'model' => UserDevice::class,
        ],
    ];

    public function userDevice()
    {
        return $this->hasOne(UserDevice::class);
    }

    /** Created by UserObserver on registration, so nothing downstream null-checks. */
    public function settings(): HasOne
    {
        return $this->hasOne(UserSetting::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(UserSession::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** The one non-terminal subscription, if any. */
    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', ['trialing', 'active', 'past_due', 'paused'])
            ->latestOfMany();
    }

    public function sequence(): HasOne
    {
        return $this->hasOne(UserSequence::class);
    }

    /**
     * The language every notification to this person is sent in — emails,
     * push and in-app alike. Laravel's notification sender calls this and
     * switches locale around each send, queued or not.
     *
     * Only a language the operator still offers; someone whose language was
     * switched off gets English rather than a half-translated email.
     */
    public function preferredLocale(): string
    {
        return \App\Support\Language::resolve($this->locale) ?? \App\Support\Language::fallback();
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'immutable_datetime',
            'password' => 'hashed',
            'last_login_at' => 'immutable_datetime',
            /*
             * `immutable_datetime`, NOT `timestamp`.
             *
             * The `timestamp` cast returns an epoch INT on read. Reading
             * `trial_ends_at` off one model and writing it to another therefore
             * handed MySQL `1789491196` for a DATETIME column, which it rejects
             * outright — subscription checkout died on exactly this.
             *
             * `immutable_datetime` returns a CarbonImmutable, writes back as a
             * datetime string, and serialises to ISO-8601 in JSON, which is what
             * `02-API-SPEC.md` has always promised the client.
             */
            'phone_verified_at' => 'immutable_datetime',
            'trial_ends_at' => 'immutable_datetime',
            'current_session_id' => 'string',
            'pin_enabled' => 'boolean',
            'biometric_enabled' => 'boolean',
            'is_suspended' => 'boolean',
            'deletion_requested_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'status' => UserStatus::class,
        ];
    }

    /**
     * What this account may do in the admin area, as the CLIENT should see it.
     *
     * ── Why not just `getAllPermissions()` ──────────────────────────────────
     *
     * That reads `role_has_permissions`, and a super-admin's authority does not
     * live there — it is a `Gate::before` rule in `AppServiceProvider`, so a
     * permission added to the enum this morning is enforced as held but has no
     * row behind it. Returning the rows alone would hand the panel a list that
     * disagrees with the server: the nav item stays hidden while the endpoint
     * behind it answers 200.
     *
     * A rendering hint, and only that. Every admin route re-checks server-side,
     * so a client that forged this list would collect a 403 the moment it tried
     * to use it.
     *
     * Both callers — `AuthService::authPayload()` and `GET /me` — go through
     * here. They held two copies of the same expression once and drifted; that
     * cost a release.
     *
     * @return list<string>
     */
    public function staffPermissions(): array
    {
        if ($this->hasRole(PermissionEnum::SUPER_ADMIN_ROLE)) {
            return PermissionEnum::values();
        }

        return $this->getAllPermissions()->pluck('name')->values()->all();
    }

    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->first_name . ' ' . $this->last_name,
        );
    }

    protected function displayStatus(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->status->label(),
        );
    }

    /**
     * The phone number as stored in `users.phone`, the one phone column.
     *
     * This used to glue `country_code` in front of `mobile_no` — but
     * `country_code` is the ISO country ("IN"), not a dialling code, so it
     * produced "IN 9876543210". The number is shown exactly as the customer
     * typed it; an empty string when there is none.
     */
    protected function displayMobileNo(): Attribute
    {
        return Attribute::make(
            get: fn () => trim((string) ($this->phone ?? '')),
        );
    }
}
