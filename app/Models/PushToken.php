<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PushPlatform;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One FCM registration token.
 *
 * `token` is the credential — anyone holding it can push a notification to that
 * device — so it is hidden from serialisation and must never reach a response
 * body. Settings shows `device_name` and `platform` instead.
 */
class PushToken extends Model
{
    protected $fillable = [
        'user_id', 'token', 'platform', 'device_name',
        'failed_at', 'failure_reason', 'last_used_at',
    ];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'platform' => PushPlatform::class,
            'failed_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Tokens FCM has not rejected. The only ones worth sending to. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('failed_at');
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }
}
