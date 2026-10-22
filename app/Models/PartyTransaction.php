<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PartyTransactionDirection;
use App\Traits\HasUserActions;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One line of a party's ledger. See the `party_transactions` migration.
 *
 * Written ONLY by `PartyService`, which keeps `parties.current_balance` in step
 * under a row lock. Never create or delete these directly.
 *
 * @property PartyTransactionDirection $direction
 */
class PartyTransaction extends Model
{
    use HasUserActions, HasUuid, SoftDeletes;

    protected $fillable = [
        'user_id', 'party_id', 'entry_id', 'direction', 'amount', 'txn_date', 'remarks',
    ];

    protected function casts(): array
    {
        return [
            'direction' => PartyTransactionDirection::class,
            'amount' => 'decimal:4',
            'txn_date' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class)->withTrashed();
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }
}
