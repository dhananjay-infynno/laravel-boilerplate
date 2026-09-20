<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SessionPlatform;
use App\Traits\BaseModel;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit log of logins, and the record EnsureSingleSession authorises against.
 *
 * `token_id` holds the Passport access-token id (oauth_access_tokens.id) and
 * must never be exposed in an API response — it identifies a live credential.
 * `$hidden` covers that.
 *
 * ONE LIVE ROW PER PLATFORM per user: a phone session and a web session can be
 * active together, a second phone displaces the first. See SessionPlatform.
 */
class UserSession extends Model
{
    use BaseModel, HasFactory, HasUuid;

    protected $fillable = [
        'user_id', 'token_id', 'device_name', 'device_type', 'app_version',
        'ip_address', 'user_agent', 'location', 'last_activity_at',
        'revoked_at', 'revoked_reason',
    ];

    /** BaseModel reads this off OTHER instances, so it must be public. */
    public array $queryable = ['id', 'uuid', 'created_at'];

    protected $exactFilters = ['device_type', 'revoked_reason', 'token_id'];

    protected $defaultSort = '-created_at';

    protected $hidden = ['token_id'];

    protected function casts(): array
    {
        return [
            'last_activity_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function scopeRevoked(Builder $query): Builder
    {
        return $query->whereNotNull('revoked_at');
    }

    /**
     * Sessions belonging to one class of client.
     *
     * A login displaces only its OWN platform, so a browser and a phone can be
     * live at the same time — see SessionPlatform for why.
     *
     * NULL counts as Mobile, matching `SessionPlatform::fromDeviceType`. A
     * token issued before device headers existed must keep behaving exactly as
     * it always has rather than quietly gaining a session slot of its own.
     */
    public function scopeOnPlatform(Builder $query, SessionPlatform $platform): Builder
    {
        return $platform === SessionPlatform::Web
            ? $query->whereIn('device_type', SessionPlatform::WEB_DEVICE_TYPES)
            : $query->where(fn (Builder $q) => $q
                ->whereNull('device_type')
                ->orWhereNotIn('device_type', SessionPlatform::WEB_DEVICE_TYPES));
    }

    /** The class of client this session was opened from. */
    public function platform(): SessionPlatform
    {
        return SessionPlatform::fromDeviceType($this->device_type);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
