<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A receipt on an entry. Written and deleted only through AttachmentService,
 * which keeps the file on disk and `entries.attachment_count` in step.
 */
class EntryAttachment extends Model
{
    use HasUuid;

    protected $fillable = [
        'user_id', 'entry_id', 'disk', 'path', 'original_name', 'mime', 'size_bytes',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class)->withTrashed();
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }
}
