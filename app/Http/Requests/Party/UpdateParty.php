<?php

declare(strict_types=1);

namespace App\Http\Requests\Party;

use App\Enums\PartyType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Currency is absent on purpose: the party's ledger is already written in it,
 * and changing it would relabel every past line as a different amount.
 */
final class UpdateParty extends FormRequest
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
            'name' => ['sometimes', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{5,20}$/'],
            'email' => ['sometimes', 'nullable', 'email', 'max:120'],
            'type' => ['sometimes', Rule::in(PartyType::values())],
            'opening_balance' => ['sometimes', 'decimal:0,4', 'max_digits:18'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
