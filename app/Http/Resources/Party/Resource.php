<?php

declare(strict_types=1);

namespace App\Http\Resources\Party;

use App\Models\Party;
use App\Support\Dates;
use App\Support\Money;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A party. `current_balance` is signed: positive = they owe the user,
 * negative = the user owes them. Clients render the sign as "you will get" /
 * "you will give" rather than a minus sign — nobody reads "−₹500" as "I owe
 * Ramesh five hundred".
 *
 * @property Party $resource
 */
#[SchemaName('Party')]
final class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $party = $this->resource;

        return [
            'uuid' => (string) $party->uuid,
            'name' => (string) $party->name,
            'phone' => $party->phone,
            'email' => $party->email,
            'type' => $party->type?->value,
            'type_label' => $party->type?->label(),
            'currency_code' => (string) $party->currency_code,
            'opening_balance' => Money::normalise((string) $party->opening_balance),
            'current_balance' => Money::normalise((string) $party->current_balance),
            'notes' => $party->notes,
            'created_at' => Dates::dateTime($party->created_at),
            'updated_at' => Dates::dateTime($party->updated_at),
        ];
    }
}
