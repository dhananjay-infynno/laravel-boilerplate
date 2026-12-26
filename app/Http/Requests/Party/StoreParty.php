<?php

declare(strict_types = 1);

namespace App\Http\Requests\Party;

use App\Support\Money;
use App\Enums\PartyType;
use App\Rules\EnabledCurrency;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `opening_balance` is SIGNED: positive = they already owe you, negative = you
 * already owe them. `decimal:0,4`, never `numeric` — numeric accepts 1e5.
 */
final class StoreParty extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{5,20}$/'],
            'email' => ['nullable', 'email', 'max:120'],
            'type' => ['sometimes', Rule::in(PartyType::values())],
            'currency_code' => ['nullable', 'string', 'size:3', new EnabledCurrency],
            'opening_balance' => ['nullable', 'decimal:0,4', Money::AMOUNT_RULE],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
