<?php

declare(strict_types=1);

namespace App\Http\Resources\Party;

use App\Models\PartyTransaction;
use App\Support\Dates;
use App\Support\Money;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of a party's ledger. `entry` is set when the line mirrors a cash
 * entry — the client links to it, and offers no delete (delete the entry).
 *
 * @property PartyTransaction $resource
 */
#[SchemaName('PartyTransaction')]
final class TransactionResource extends JsonResource
{
    /** Running balance after this line, when served as part of a statement. */
    public ?string $balanceAfter = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $txn = $this->resource;
        $entry = $txn->relationLoaded('entry') ? $txn->entry : null;

        return array_filter([
            'uuid' => (string) $txn->uuid,
            'direction' => $txn->direction->value,
            'amount' => Money::normalise((string) $txn->amount),
            'txn_date' => Dates::date($txn->txn_date),
            'remarks' => $txn->remarks,
            'is_cash' => $txn->entry_id !== null,
            'entry' => $entry === null ? null : [
                'uuid' => (string) $entry->uuid,
                'sr_no' => (int) $entry->sr_no,
                'type' => $entry->type?->value,
                'account_name' => $entry->fromAccount?->name ?? $entry->toAccount?->name,
                'is_deleted' => $entry->deleted_at !== null,
            ],
            'balance' => $this->balanceAfter,
            'created_at' => Dates::dateTime($txn->created_at),
        ], fn ($value, $key): bool => $value !== null || in_array($key, ['remarks', 'entry'], true), ARRAY_FILTER_USE_BOTH);
    }
}
