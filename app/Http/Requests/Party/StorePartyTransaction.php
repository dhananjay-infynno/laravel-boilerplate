<?php

declare(strict_types = 1);

namespace App\Http\Requests\Party;

use App\Support\Money;
use Illuminate\Validation\Rule;
use App\Enums\PartyTransactionDirection;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A non-cash line on a party's ledger — goods on credit, either way.
 *
 * Cash payments are NOT recorded here; they are entries with a `party_uuid`,
 * so the cash box moves too.
 */
final class StorePartyTransaction extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'direction' => ['required', Rule::in(PartyTransactionDirection::values())],
            'amount' => ['required', 'decimal:0,4', 'gt:0', Money::AMOUNT_RULE],
            'txn_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:' . now()->addDay()->format('Y-m-d')],
            'remarks' => ['nullable', 'string', 'max:500'],
        ];
    }
}
